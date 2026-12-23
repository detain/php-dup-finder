<?php
declare(strict_types=1);

namespace Phpdup\Git;

/**
 * Item 4.2 — shell-free git transport for the history correlation leg.
 *
 * once-S16 (fixes once-037/138/231): this is THE single git-exec venue in
 * the codebase. The two bespoke copies (ScanningStage::runGit,
 * FileScanner::runGitProcess — themselves shell-S23 argv-proc_open
 * transplants, each inheriting the parent environment unscrubbed and
 * blocking stream_get_contents with no deadline) and BaselineStore's
 * shell-layer `command -v` + string exec all route through here, so every
 * git child gets the same scrubbed env, the same deadline posture and the
 * same portable stdin.
 *
 * Transport shape: the argv array goes straight to proc_open (execvp — no
 * /bin/sh quoting layer at all), stdin is a closed pipe (EOF — see the
 * descriptor comment), stderr lands in a scratch file so a huge stdout can
 * never deadlock against a full stderr pipe. On top of that transport this
 * class adds the bound item 4.2 needs: every invocation runs against a
 * wall-clock DEADLINE (history is a report-side enrichment; a wedged git —
 * lock contention, gigantic packed history, network-backed alternates —
 * must degrade to the honest 'unmeasurable' posture, never hang or abort
 * the report).
 *
 * The class is deliberately dumb: it reports what git said (stdout,
 * stderr, exit code) and lets callers decide their fail-open shape. The
 * only judgment it encodes is timeout bookkeeping: a killed process
 * returns code 124 (the conventional timeout exit) with whatever stdout
 * arrived before the deadline.
 *
 * roster-S26 (fixes roster-050): that 'whatever stdout arrived' clause is
 * the promise the pre-S66 pump broke — its deadline leg returned null and
 * run() mapped null to '', discarding the bytes this paragraph had always
 * promised. once-S66's [outcome, buffer] shape restored honest carriage;
 * this step WELDS code = doc = pin: a deterministic write-then-hang child
 * must get its arrived stdout back inside the 124 answer, and the timeout
 * arm's stderr scratch read-and-drop stays as documented — the scratch is
 * read, discarded and replaced by the canonical 'git timed out after Xs'
 * grammar (a timed-out answer never reclassifies: it is 124, partial
 * bytes and all). Pinned in tests/Unit/Git/GitCliDeadlineTest.php.
 *
 * once-S66 (fixes once-136): the deadline is evaluated on EVERY
 * iteration of the read pump — a child that streams without pausing is
 * cut at the deadline, not on stream end; the old posture only looked
 * at the clock when a read came back empty, so a saturating git could
 * outrun it while its output accumulated without bound. Alongside the
 * clock, streaming is capped at MAX_OUTPUT_BYTES total: a child that
 * streams past the cap is killed, and the truncated bytes are NOT
 * handed back (the answer is refused — CODE_OUTPUT_LIMIT — because a
 * stream we had to cut for size carries no trustworthy prefix).
 *
 * shell-S01 (fixes shell-004/006/043): the transport converges and grows
 * the repo-trust hardening layer. The last bespoke spawn venue — the
 * apply-path gate's Command::runGit pipe transport (which carried its own
 * deadline/capture leg but no env scrub and no output cap) — now routes
 * through here with its 20s deadline as a per-call timeout argument, so
 * every git child in the codebase (history sidecar, diff cohort, apply
 * gate) rides argv[0]='git' + HARDENING_ARGV + caller argv into the ONE
 * proc_open below: no shell, scrubbed GIT_*, GIT_CONFIG_NOSYSTEM=1, and
 * the HARDENING_ARGV posture on every run, with the caller's per-command
 * tokens (core.quotePath, --end-of-options, pathspecs) staying at their
 * call sites.
 */
final class GitCli
{
    /** Wall clock a single git command may spend before it is killed. */
    public const TIMEOUT_SECONDS = 15.0;

    /** Exit code this transport reports when it killed the child. */
    public const CODE_TIMEOUT = 124;

    /** Exit code this transport reports when the child could not launch. */
    public const CODE_NO_LAUNCH = 127;

    /**
     * Total bytes a single git answer may accumulate in the parent before
     * the child is killed (once-S66). A git answer past 64 MiB is not a
     * report-side enrichment any consumer can use — the cap bounds both
     * the parent's memory and the parent's trust: past this much output
     * the stream is a runaway, not an answer. Sized with headroom over
     * the largest realistic blame/log/ls-files output at real repository
     * scales, so only pathological children ever touch it.
     */
    public const MAX_OUTPUT_BYTES = 67_108_864;

    /**
     * Exit code this transport reports when the child streamed past
     * MAX_OUTPUT_BYTES. Deliberately its OWN class (never collapsed
     * into CODE_TIMEOUT or CODE_NO_LAUNCH): 127 says 'git could not be
     * started here', 124 says 'git ran too long', 141 says 'git talked
     * too much' — three honest, distinguishable failure shapes.
     */
    public const CODE_OUTPUT_LIMIT = 141;

    /**
     * Global git options every child rides (shell-S01 repo-trust
     * hardening), inserted by run() between argv[0] and the caller's
     * tokens:
     *
     * - --no-optional-locks: read-only probes never create or wait on
     *   lock files, so a wedged index in a scanned repo cannot wedge
     *   the scan side.
     * - core.fsmonitor=false: a repository-configured fsmonitor daemon
     *   is never spawned or queried from under us.
     * - core.hooksPath=/dev/null: no repository hook runs as a child of
     *   a duplicate scan (untrusted repos ship hooks).
     * - core.pager=cat: an interactive core.pager can never capture
     *   the child's stdout waiting on a TTY we will not answer.
     *
     * core.quotePath deliberately stays a CALLER token: only the diff
     * cohort leg wants its dialect change, and folding it here would
     * silently move bytes for blame/log consumers (once-S68 law).
     *
     * @var list<string>
     */
    private const HARDENING_ARGV = [
        '--no-optional-locks',
        '-c', 'core.fsmonitor=false',
        '-c', 'core.hooksPath=/dev/null',
        '-c', 'core.pager=cat',
    ];

    /** readWithDeadline outcome: the stream reached EOF within both bounds. */
    private const READ_COMPLETED = 'completed';

    /** readWithDeadline outcome: the wall-clock deadline fired; child killed. */
    private const READ_TIMED_OUT = 'timed-out';

    /** readWithDeadline outcome: MAX_OUTPUT_BYTES breached; child killed. */
    private const READ_OVER_CAP = 'over-cap';

    /**
     * SIGKILL as a raw POSIX number: reaping must not depend on ext-pcntl
     * constants (the ServeCommand.php:313-315 convention — once-S109's
     * finding once-232, folded here while the transport legs were open).
     * A bare `SIGKILL` is undefined without pcntl and fatals exactly when
     * a child must be killed.
     *
     * roster-S24 (roster-006, completing the once-232 arc): the fatality is
     * load-bearing because the history sidecar is fail-open by CONTRACT, not
     * by try/catch — an `Error: Undefined constant` raised on this leg inside
     * ReportStage's armed correlate block sails through the consumer (which
     * only ever branches on the returned code) and aborts the whole report at
     * the exact moment it is supposed to degrade. Belted behaviorally on a
     * pcntl-functions-disabled emulated host in
     * tests/Unit/Git/GitCliPcntlFreeTimeoutTest.php.
     */
    private const SIGNAL_KILL = 9;

    /**
     * Run one git command by argv (no shell). argv[0] MUST be 'git'.
     *
     * roster-S25 (roster-048): the invariant this docblock always claimed
     * is now ENFORCED — any other argv[0] is refused with CODE_NO_LAUNCH
     * and the exact grammar 'GitCli only runs git' before a scratch file,
     * an environment scrub or a child process is touched. The guard is a
     * prepend: git-first argv behaves byte-identically to before (a
     * future configurable binary must become an explicit documented API,
     * not a widened guard).
     *
     * The child gets a SCRUBBED copy of the parent environment: every
     * `GIT_*` variable is stripped (r1-M1). An inherited GIT_DIR /
     * GIT_WORK_TREE / GIT_INDEX_FILE / GIT_OBJECT_DIRECTORY would silently
     * retarget blame and log at some other repository — the whole sidecar
     * would then answer with another repo's history while naming ours.
     * Nothing in a correct phpdup run needs a GIT_* in the environment
     * (we always pass -C explicitly); if the environment itself cannot be
     * enumerated, we fail open to plain inheritance — the legacy posture.
     * The scrub admits exactly one key back (shell-S01): GIT_CONFIG_NOSYSTEM=1,
     * never an inherited value of it — set after the strip, so a poisoned
     * GIT_CONFIG_NOSYSTEM from the parent is replaced by ours.
     *
     * Callers that need a different deadline pass $timeoutSeconds (the
     * apply-path gate rides its own 20s APPLY_GIT_TIMEOUT_S through this
     * seam, shell-S01); every other posture is identical for every run.
     *
     * @param list<string> $argv
     * @return array{0: string, 1: string, 2: int} [stdout, stderr, exit code]
     */
    public static function run(array $argv, float $timeoutSeconds = self::TIMEOUT_SECONDS): array
    {
        // roster-S25 (roster-048): entry guard — beats ALL other work.
        if (($argv[0] ?? '') !== 'git') {
            return ['', 'GitCli only runs git', self::CODE_NO_LAUNCH];
        }

        // shell-S01: the hardening layer rides EVERY run — global options
        // sit between argv[0] and the caller's tokens (git parses them
        // ahead of the subcommand; verified against the real client, so
        // even the 'git --version' probe takes the same shape).
        $spawnArgv = array_merge([$argv[0]], self::HARDENING_ARGV, array_slice($argv, 1));

        $errPath = tempnam(sys_get_temp_dir(), 'phpdup-git-stderr-');
        if ($errPath === false) {
            return ['', 'could not create a scratch file for git stderr', self::CODE_NO_LAUNCH];
        }

        $rawEnv = getenv();
        /** @var array<string,string>|null $env */
        $env    = is_array($rawEnv) ? $rawEnv : null;
        if ($env !== null) {
            foreach (array_keys($env) as $key) {
                if (is_string($key) && str_starts_with($key, 'GIT_')) {
                    unset($env[$key]);
                }
            }
            // shell-S01: after the scrub, one deliberate GIT_* admission —
            // the system gitconfig (often root-owned machine policy) never
            // silently retargets a scan. The scrub stays the law: this key
            // is set here and nowhere else; any inherited GIT_* is already
            // gone. When the environment cannot be enumerated the transport
            // keeps its legacy fail-open inheritance (no synthetic env).
            $env['GIT_CONFIG_NOSYSTEM'] = '1';
        }

        $pipes = [];
        $proc  = proc_open($spawnArgv, [
            // once-S16 (once-231): stdin rides a CLOSED PIPE, not a hard
            // -wired /dev/null path — Windows has no /dev/null to open,
            // so the old leg made every git child die as CODE_NO_LAUNCH
            // on a machine where git itself is perfectly launchable. The
            // write end is closed below before anything reads, so the
            // child sees EOF the instant it looks at stdin: the exact
            // semantics /dev/null meant, portably.
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['file', $errPath, 'w'],
        ], $pipes, null, $env);
        if (!is_resource($proc)) {
            $stderr = 'could not launch ' . $argv[0];
            @unlink($errPath);
            return ['', $stderr, self::CODE_NO_LAUNCH];
        }
        if (isset($pipes[0]) && is_resource($pipes[0])) {
            fclose($pipes[0]);
        }
        if (!isset($pipes[1]) || !is_resource($pipes[1])) {
            proc_terminate($proc);
            proc_close($proc);
            @unlink($errPath);
            return ['', 'git stdout pipe unavailable', self::CODE_NO_LAUNCH];
        }

        [$readOutcome, $stdout] = self::readWithDeadline($pipes[1], $proc, $timeoutSeconds);
        @fclose($pipes[1]);

        if ($readOutcome === self::READ_TIMED_OUT) {
            // The child is already killed inside readWithDeadline; reap it
            // without blocking on a close that would wait for a live proc.
            $status = proc_get_status($proc);
            if ($status['running']) {
                proc_terminate($proc, self::SIGNAL_KILL);
            }
            proc_close($proc);
            $stderr = (string) @file_get_contents($errPath);
            @unlink($errPath);
            return [$stdout, 'git timed out after ' . $timeoutSeconds . 's', self::CODE_TIMEOUT];
        }

        if ($readOutcome === self::READ_OVER_CAP) {
            // Same kill-and-reap shape; the truncated bytes are refused,
            // not returned (a cut-for-size stream has no trustworthy
            // prefix — see MAX_OUTPUT_BYTES).
            $status = proc_get_status($proc);
            if ($status['running']) {
                proc_terminate($proc, self::SIGNAL_KILL);
            }
            proc_close($proc);
            @unlink($errPath);
            return [
                '',
                'git output exceeded the ' . self::MAX_OUTPUT_BYTES . ' byte cap; the child was killed mid-stream',
                self::CODE_OUTPUT_LIMIT,
            ];
        }

        $code   = proc_close($proc);
        $stderr = (string) @file_get_contents($errPath);
        @unlink($errPath);

        return [$stdout, $stderr, $code];
    }

    /**
     * Read stdout to EOF under a deadline AND a total-bytes cap, pumping
     * the child's status between chunks. Both watchdogs are evaluated on
     * EVERY iteration (once-136): the deadline check sits at the top of
     * the loop, so a child that streams without ever emptying the pipe
     * is cut at the deadline instead of running the clock unobserved to
     * stream end, and the cap is judged on each append, so parent memory
     * is bounded at MAX_OUTPUT_BYTES + one chunk. The clock check is one
     * clock read per loop iteration (per up-to-64 KiB chunk, never per
     * byte); the pacing sleep remains the only wait.
     *
     * once-089: that wait used to be a suppressed stream_select slice —
     * and stream_select cannot poll proc_open pipes on every platform
     * (the documented Windows no-op returns at once, or false), so on
     * those hosts the whole deadline window degraded into a full-CPU
     * fread/feof spin per git child. The loop now rides the posture
     * already proven in-repo by ApplyExtractor::lintFile: a portable
     * usleep(20_000) sitting on the quiet path only. The spin is capped
     * at 50 polls per second on every host, the deadline stays the law
     * (it is re-checked at the head of every iteration, so the kill
     * lands within one poll of the bound), and a child that is actually
     * streaming never waits on the sleep — the chunk arm continues.
     * Pinned in tests/Unit/Git/GitCliTest.php.
     *
     * Both watchdog arms SIGKILL the child before returning. The
     * deadline arm reports 'timed-out' with whatever arrived; the cap
     * arm reports 'over-cap' with nothing (the refusal posture: see
     * MAX_OUTPUT_BYTES). Outcome tokens are the READ_* constants.
     *
     * @param resource $stdout
     * @param resource $proc
     * @return array{0: self::READ_COMPLETED|self::READ_TIMED_OUT|self::READ_OVER_CAP, 1: string}
     */
    private static function readWithDeadline($stdout, $proc, float $timeoutSeconds): array
    {
        stream_set_blocking($stdout, false);
        $deadline = microtime(true) + $timeoutSeconds;
        $buffer   = '';
        while (true) {
            // The deadline is the law, checked every iteration — a
            // steadily-streaming child can no longer outrun it.
            if (microtime(true) >= $deadline) {
                $status = proc_get_status($proc);
                if ($status['running']) {
                    proc_terminate($proc, self::SIGNAL_KILL);
                }
                return [self::READ_TIMED_OUT, $buffer];
            }
            $chunk = fread($stdout, 65536);
            if ($chunk !== false && $chunk !== '') {
                $buffer .= $chunk;
                if (strlen($buffer) > self::MAX_OUTPUT_BYTES) {
                    $status = proc_get_status($proc);
                    if ($status['running']) {
                        proc_terminate($proc, self::SIGNAL_KILL);
                    }
                    return [self::READ_OVER_CAP, ''];
                }
                continue;
            }
            if (feof($stdout)) {
                return [self::READ_COMPLETED, $buffer];
            }
            // Portable pacing (once-089, the ApplyExtractor::lintFile
            // posture): the loop's only wait is a 20 ms sleep on the
            // quiet path. The suppressed stream_select this replaces
            // cannot poll proc_open pipes everywhere (Windows: immediate
            // return or false), and under the @ the broken select turned
            // every quiet iteration into a busy-spin. The sleep bounds
            // the poll at 50 iterations per second on every host; the
            // deadline above stays the law, and a streaming child never
            // lands here (the chunk arm above continues).
            usleep(20_000);
        }
    }

    /**
     * Nearest repository root containing $dir, or null when $dir is not
     * inside a working tree git recognises (no repo, git missing, timeout).
     *
     * The `--show-toplevel` answer is the worktree root as git sees it;
     * callers key every further command through `-C <root>` so relative
     * paths stay in git's own dialect.
     *
     * roster-S27 (fixes roster-023): that dialect answer is normalised to
     * forward slashes ONCE, here — the single root-resolution source. Git
     * can print a toplevel in backslash spelling while PHP filesystem
     * paths reach ClusterHistoryAnalyzer::relOf() in the other dialect,
     * and the blind `substr($abs, strlen($root))` slice then manufactured
     * a garbage rel that rode into blame as if real. Canonicalising at
     * the source is what makes relOf()'s prefix guard decidable; a
     * per-callsite str_replace sprinkle would drift the moment a second
     * consumer appears. CALLER CENSUS (grep 'relOf|findRepositoryRoot'
     * src/): the only src consumer is ClusterHistoryAnalyzer::resolveRepo
     * — it feeds the root to `-C` (valid in forward-slash spelling on
     * every platform), to the head/log cache keys, and to relOf(); none
     * of them ever expected backslash bytes. The one behavior a Linux
     * root whose name LITERALLY contains a backslash now sees: the
     * normalised answer fails is_dir() and the method returns null
     * (honest no_repository) instead of flowing a dialect-mismatched
     * root downstream — that byte change IS the fix, the old bytes were
     * the garbage generator. Pinned in
     * tests/Unit/Git/GitCliRepositoryRootTest.php.
     */
    public static function findRepositoryRoot(string $dir): ?string
    {
        [$stdout, , $code] = self::run([
            'git', '-C', $dir, 'rev-parse', '--show-toplevel',
        ]);
        if ($code !== 0) {
            return null;
        }
        $root = str_replace('\\', '/', trim($stdout));
        return $root !== '' && is_dir($root) ? $root : null;
    }

    /** Current HEAD sha of $repoRoot, or null when history is unreadable. */
    public static function headSha(string $repoRoot): ?string
    {
        [$stdout, , $code] = self::run([
            'git', '-C', $repoRoot, 'rev-parse', 'HEAD',
        ]);
        if ($code !== 0) {
            return null;
        }
        // roster-S31: object-format is repo-global — a sha1 repo prints a
        // 40-hex HEAD, a sha256 repo prints 64. Git hex is fixed-width per
        // repository, so the single bounded quantifier {40,64} is the one
        // consistent form across the Git family's parse sites (an
        // alternation would encode two regex shapes per site to guard
        // widths git can never print). Refusing 64-hex here is what
        // bucketed sha256 users into 'no_repository'.
        $sha = trim($stdout);
        return preg_match('/^[0-9a-f]{40,64}$/', $sha) === 1 ? $sha : null;
    }
}
