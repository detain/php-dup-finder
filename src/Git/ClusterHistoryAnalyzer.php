<?php
declare(strict_types=1);

namespace Phpdup\Git;

use Phpdup\Architecture\Finding;
use Phpdup\Cli\Config;
use Phpdup\Clustering\Cluster;
use Phpdup\Util\ControlText;

/**
 * Item 4.2 — correlate clone clusters against git history.
 *
 * The doc's exact pattern: "One twin was fixed in March, the other was
 * last touched two years ago" is the shape behind all 14 phlix bugs.
 * Opt-in (`history: true` / `--history`), default OFF, and it fails OPEN
 * everywhere: no git binary, no repository, untracked files, corrupt
 * blame streams, timed-out commands — each degrades to an honest
 * 'unmeasurable' row plus one aggregated note, never a fatal, never an
 * exit-code change.
 *
 * roster-S38 (fixes roster-029): the per-member blame answer is held as
 * porcelain RUNS end to end — the `blameByFile` memo retains one compact
 * index per file envelope (roster-S41 fix1: the memo keys by file AND the
 * scope digest, the same identity the disk door polices — a capture
 * scoped for one cluster's arms never answers another's), and the
 * disk sidecar carries the same run map (HistoryCache, v2).
 *
 * roster-S44 (fixes roster-054): the per-member realpath walk is memoized
 * for the run, keyed by the RAW path — the repoByDir discipline (per
 * instance, cleared only with the instance, never a static) — and the
 * candidate pass builds each cluster's span map ONCE and hands it to
 * analyzeCluster as a parameter, so a member present in C clusters pays
 * one syscall walk per path component, not C.
 *
 * roster-S45 (fixes roster-030, owner ruling leg (a)): the blame leg
 * bills against an analyzer-owned AGGREGATE WALL BUDGET — each repository
 * root gets HISTORY_BUDGET_SECONDS of cold history work, starting at its
 * first gated spawn. Exhaustion, and the first blame that dies on the
 * deadline un-salvaged, CLOSE the root's budget; every remaining cold ask
 * for that root then short-circuits through the EXISTING git_timeout
 * latch (same bucket, same memo-null, same notes() census — never a
 * forked note path), while the other roots keep their own budgets. Warm
 * answers (in-process memo, disk cache) never bill and are never gated,
 * so a default run never moves a verdict. The leg also gained a PUMP
 * SEAM: correlate($clusters, $pump) calls $pump($ordinal) after every
 * PUMP_EVERY analyzed clusters — the house YIELD shape, nullable default
 * keeping every existing caller byte-identical (the stage-side wiring
 * onto ReportStage's repaint rides roster-S55's pump pattern: report
 * row). And resolveRepo's per-dir `rev-parse` became a path-prefix cache
 * (gap-proven against nested repositories), so a dir-keyed spawn storm
 * collapses to one spawn per root. No CLI knob: the ruling funds const
 * budgets and keeps the six-edit-sites surface unused.
 *
 * Per candidate cluster (>= 2 distinct member files) it answers the
 * doc's four questions:
 *  1. last-changed date per member        (one `blame --porcelain` per file, cached
 *                                          against the blamed bytes — roster-S35)
 *  2. members changed ALONE in the window (blame commits cross-checked against
 *     ONE `git log -M --name-only --since` per repo, the doc's design)
 *  3. whether a lone commit message matches the whole words fix/fixes/fixed,
 *     security, bug/bugs/bugfix (roster-020: word-boundaried, so substring
 *     hits inside debug/prefix/suffix cannot fabricate the verdict)
 *  4. how often members changed in the same commit (co-change counts)
 *
 * Rename awareness comes from two legs: `log -M` lists a rename commit
 * under its new path, and blame's `previous <sha> <path>` boundary
 * headers hand us the old names, so a touch recorded under an ancestor
 * name still counts for the file that inherited it.
 *
 * Verdicts: recent_lone_fix > recently_diverged > in_sync > long_drifted,
 * with unmeasurable whenever the history cannot honestly answer. The
 * word-boundaried fix/security/bug family pattern raises a WARNING finding
 * on the cluster (history-lone-fix); plain divergence raises a note — riding the
 * existing architecturalFindings path (the DeclaredTwin precedent). Where
 * the cluster already carries a DriftAnalyzer (item 4.1) finding, the
 * message says so: a lone fix corroborating structural drift is the
 * strongest single signal this tool can emit.
 */
final class ClusterHistoryAnalyzer
{
    public const VERDICT_RECENT_LONE_FIX   = 'recent_lone_fix';
    public const VERDICT_RECENTLY_DIVERGED = 'recently_diverged';
    public const VERDICT_IN_SYNC           = 'in_sync';
    public const VERDICT_LONG_DRIFTED      = 'long_drifted';
    public const VERDICT_UNMEASURABLE      = 'unmeasurable';

    /**
     * Machine-checkable lone-fix detector from the doc's design section:
     * the whole words fix/fixes/fixed, security, bug/bugs/bugfix, pinned by
     * ClusterHistoryClassifyTest::testFixPatternMatchesTheDocWordSet. Word
     * boundaries (roster-020) keep debug/prefix/suffix substrings from
     * fabricating the recent_lone_fix verdict.
     */
    public const FIX_PATTERN = '/\b(fix(es|ed)?|security|bug(s|fix)?)\b/i';

    /** Presentation caps — the table is rendered, history is unbounded. */
    public const MAX_ROWS     = 100;
    public const MAX_COCHANGE = 16;
    public const SHA_ABBREV   = 12;

    /**
     * roster-S45 (fixes roster-030): the aggregate wall clock ONE
     * repository root may spend on COLD history work per analyzer run,
     * timed from that root's first gated spawn (per-root posture: other
     * roots keep their own budgets).
     *
     * The number: 180 seconds — three minutes, honest arithmetic: at
     * GitCli's 15s per-command deadline a budget is ~12 hard-wedged
     * children per root. A healthy large repo finishes its whole blame/
     * log pass in seconds (sugarcraft-scale corpora measure single-digit
     * seconds), so three minutes sits orders of magnitude above any
     * legitimate cold pass — while the pre-S45 posture had NO ceiling at
     * all: one gigantic packed history or a wedged lock could freeze the
     * serial correlate() leg for as long as it liked. Deliberately a
     * const, not a knob (the 2026-12-03 ruling funds the budget, keeps
     * the six-edit-sites CLI surface unused; exposing it is a follow-up
     * report row).
     */
    private const HISTORY_BUDGET_SECONDS = 180.0;

    /**
     * roster-S45: analyzed clusters between two pump callbacks. The house
     * YIELD_EVERY shape at the per-cluster grain — RefactorStage pumps a
     * repaint every 4 clusters, and one history cluster costs at least
     * one git spawn, so between pumps the freeze bound is a handful of
     * children, never the whole candidate list.
     */
    private const PUMP_EVERY = 4;

    private readonly HistoryCache $cache;
    private readonly int $windowMonths;
    private readonly int $cutoffTime;

    /** @var array<string, array{root: string, head: string}|null> abs dir -> repo resolution */
    private array $repoByDir = [];

    /**
     * roster-S44 (fixes roster-054): RAW member path -> realpath answer,
     * memoized for the run. Same key-domain discipline as repoByDir three
     * lines away: raw strings, per instance, cleared only with the
     * instance — never a process-wide static (tests run several corpora
     * in one process). The keying is the plan's explicit choice: the same
     * RAW path resolves to the same realpath within a run, because the
     * analyzer treats the tree as static while correlate() works. False
     * is cached like any other answer — an unresolvable raw path has a
     * verdict, not just an absence (the repoByDir null-cache precedent).
     *
     * @var array<string, string|false>
     */
    private array $realpathByRaw = [];

    /** roster-S44 test witness: memo misses that paid a REAL realpath() walk (never read by a reporter). */
    private int $realpathWalks = 0;

    /** roster-S44 test witness: memo hits that skipped the walk (never read by a reporter). */
    private int $realpathMemoHits = 0;

    /**
     * roster-S45 (fixes roster-030): root -> that root's cold-history
     * wall deadline in monotone seconds (hrtime), minted on the root's
     * FIRST gated (cold) ask. 0.0 is the CLOSED sentinel — written by
     * budget exhaustion and by the first-timeout feed in blameFor's 124
     * arm — after which every remaining cold ask for that root
     * short-circuits through the git_timeout latch without re-reading
     * the clock. Instance-scoped like every other memo in this class
     * (the S14 law): tests run several corpora per process and a static
     * here would let one corpus freeze another's history.
     *
     * @var array<string, float>
     */
    private array $budgetDeadlineByRoot = [];

    /** roster-S45 test witness: resolveRepo lookups answered by their exact dir key. */
    private int $repoExactHits = 0;

    /** roster-S45 test witness: resolveRepo lookups answered by a gap-proven path prefix, spawn skipped (never read by a reporter). */
    private int $repoPrefixHits = 0;

    /** roster-S45 test witness: resolveRepo lookups that had to pay a rev-parse spawn (never read by a reporter). */
    private int $repoSpawns = 0;

    /** @var array<string, array<string, BlameIndex|null>> abs file -> scope digest -> parsed blame (null = that envelope unreadable; roster-S41 fix1 makes the memo's identity the same triple the disk door uses — C1) */
    private array $blameByFile = [];

    /** @var array<string, string> abs file -> unmeasurable bucket */
    private array $issueBuckets = [];

    /** @var bool|null git binary availability, probed once */
    private ?bool $gitAvailable = null;

    /** @var array<string, list<array{sha: string, time: int, subject: string, files: list<string>}>|null> root -> log window (null = leg unavailable) */
    private array $logByRepo = [];

    /**
     * roster-S34 (fixes roster-009): root -> the derived indexes of THAT
     * ROOT'S log window, built once per analyzer alongside logByRepo and
     * consumed by every per-member leg (loneCommit/logActivity/coChange
     * via touches). Instance-scoped by law — tests run multiple corpora
     * in one process, so no static cache may survive an analyzer; a new
     * root keys a new entry, and the maps live and die with $this exactly
     * like the log memo they mirror (null = leg unavailable).
     *
     * @var array<string, array{bySha: array<string, int>, byPath: array<string, list<int>>}|null>
     */
    private array $mapByRoot = [];

    /** @var array<string, string> root -> HEAD sha */
    private array $headByRoot = [];

    /** @var array<string, array{verdict: string, reason: string|null, members: list<array{file: string, last: array{sha: string, time: int, msg: string}|null, lone: array{sha: string, time: int, subject: string, fix: bool}|null, author: string|null}>, coChange: list<array{a: string, b: string, times: int}>, activity: bool}> cluster id -> facts */
    private array $clusterFacts = [];

    /** r1-C1 latch: correlate() ran at all (even over zero candidates). */
    private bool $correlated = false;

    /**
     * roster-S41: does this git accept several `-L` windows in one blame?
     * null = not yet observed; the version floor pre-answers false for old
     * gits, and the first run whose multi-range argv is IMMEDIATELY refused
     * (empty stdout, real error code) latches false for the rest of the
     * instance. Set true only after a multi-window capture succeeds.
     */
    private ?bool $blameMultiRange = null;

    /**
     * roster-S41 fix1 (M1): does this git speak `-L` at all? The single
     * range has been blame's since git 1.6 (2008-era); below that floor —
     * or with an unparseable `git --version` — the lane falls back to the
     * PRE-S41 whole-file ask under the legacy '' scope, never a wrong
     * bucket. Latched like its multi sibling.
     */
    private ?bool $blameRangeSupported = null;

    /** roster-S41: `git --version` stdout, captured by probeGit(). */
    private string $gitVersionOut = '';

    public function __construct(Config $config)
    {
        $this->cache         = new HistoryCache($config->cacheDir);
        $this->windowMonths  = max(1, $config->historyWindowMonths);
        $this->cutoffTime    = self::resolveCutoffTime($this->windowMonths, \time());
    }

    /**
     * roster-S28 (fixes roster-025 + roster-028) — the window cutoff as a
     * UTC-pinned epoch second, false-proof against the silent-wide window.
     *
     * The historic expression snapped to midnight IN THE HOST TIMEZONE:
     * strtotime('midnight', …) resolves through date.timezone, so one run
     * carried cutoffs (and `--since` arguments, and logKey cache keys) a
     * full day apart on hosts either side of UTC — breaking the documented
     * "stable for the calendar day" promise and disagreeing with
     * formatDate()'s gmdate() display, which speaks UTC. The anchor is now
     * a DateTimeImmutable with an explicit UTC zone, snapped to UTC
     * midnight: cutoff and display share one epoch semantics.
     *
     * The false guard: 'midnight' over an out-of-range anchor answers
     * false, and (int)false lands the cutoff on epoch 0 — `--since=@0`,
     * logKey '<head8>-0', a silently full-history window (the SEC-04
     * shape). timelib does not even refuse absurd month counts — it WRAPS
     * to ±83-million-year dates either direction. Any result outside
     * [1, $now) is therefore refused and clamped to 1: an absurd window
     * honestly means "everything since epoch", never the 0 sentinel and
     * never a silently inverted (future) one.
     *
     * Bounds upstream: windowMonths reaches here >= 1 by construction
     * (ConfigLoader::NUMERIC_KEYS floor 1, Config's own >= 1 refusal, this
     * class's max(1, …) belt) — but it has NO ceiling, which is what makes
     * the wrap guard load-bearing.
     */
    private static function resolveCutoffTime(int $windowMonths, int $now): int
    {
        $anchor = (new \DateTimeImmutable('@' . $now, new \DateTimeZone('UTC')))
            ->modify('-' . $windowMonths . ' months');
        $midnight = $anchor instanceof \DateTimeImmutable ? $anchor->setTime(0, 0) : null;
        if ($midnight instanceof \DateTimeImmutable) {
            $cutoff = $midnight->getTimestamp();
        } else {
            // Explicit false leg: arithmetic 30-day months. The float is
            // deliberate — absurd windows overflow the integer domain and
            // PHP's int arithmetic promotes silently; that wrapped value is
            // exactly what the interval check below refuses, so nothing is
            // ever cast back trustingly.
            $cutoff = (float) $now - $windowMonths * 30 * 86400;
        }
        return \is_int($cutoff) && $cutoff >= 1 && $cutoff < $now ? $cutoff : 1;
    }

    /**
     * Correlate the given (post-baseline-split) clusters. Read-only over
     * the clusters; results land in rows plus per-cluster facts that
     * annotateClusters() consumes.
     *
     * roster-S45 (fixes roster-030): $pump, when given, is called after
     * every PUMP_EVERY analyzed clusters with the ordinal of the last
     * completed one — a monotone sequence (4, 8, 12, …) which IS the
     * call-order witness; the stage-side closure that turns these beats
     * into `yield` repaints rides roster-S55's pump pattern (ReportStage
     * is not this lock; report row). The null default keeps EVERY
     * existing caller byte-identical — one-argument calls run the exact
     * pre-S45 loop, no closure, no observable.
     *
     * @param list<Cluster> $clusters
     */
    public function correlate(array $clusters, ?callable $pump = null): ClusterHistory
    {
        $this->correlated = true;
        // roster-S44 (fixes roster-054): the candidate pass is now the
        // run's ONLY member walk. It keeps the two historic gates exactly
        // distinct — candidacy counts DISTINCT RESOLVED paths (realpath
        // only, the old distinctFiles law), while the map threaded into
        // analyzeCluster carries only is_file members (its old first
        // loop) — and spans append in member order, so every downstream
        // iteration is byte-identical to the re-walk it replaces.
        /** @var list<array{cluster: Cluster, spans: array<string, list<array{start: int, end: int}>>}> $candidates */
        $candidates = [];
        foreach ($clusters as $cluster) {
            /** @var array<string, bool> $resolved */
            $resolved    = [];
            /** @var array<string, list<array{start: int, end: int}>> $spansByFile */
            $spansByFile = [];
            foreach ($cluster->members as $member) {
                $abs = $this->realPathOf($member->file);
                if ($abs === false) {
                    continue;
                }
                $resolved[$abs] = true;
                if (is_file($abs)) {
                    $spansByFile[$abs][] = ['start' => $member->range->start, 'end' => $member->range->end];
                }
            }
            if (count($resolved) >= 2) {
                $candidates[] = ['cluster' => $cluster, 'spans' => $spansByFile];
            }
        }

        if ($candidates !== []) {
            $this->probeGit();
        }

        $rows     = [];
        $analyzed = 0;
        $sincePump = 0;
        foreach ($candidates as $candidate) {
            $cluster                          = $candidate['cluster'];
            $facts                            = $this->analyzeCluster($cluster, $candidate['spans']);
            $this->clusterFacts[$cluster->id] = $facts;
            $rows[]                           = $this->buildRow($cluster, $facts);
            // roster-S45 pump seam — the house YIELD shape (++ / compare
            // / reset). It beats per COMPLETED cluster, latched verdicts
            // included: a budget-closed root still walks its candidate
            // list, and the repaint cadence is exactly what the freeze
            // fix is for.
            $analyzed++;
            if (++$sincePump >= self::PUMP_EVERY) {
                $sincePump = 0;
                if ($pump !== null) {
                    $pump($analyzed);
                }
            }
        }

        $omitted = 0;
        if (count($rows) > self::MAX_ROWS) {
            $omitted = count($rows) - self::MAX_ROWS;
            $rows    = array_slice($rows, 0, self::MAX_ROWS);
        }

        // once-S190 (fork A): the ownership sidecar for human surfaces.
        // Built ONLY over the kept rows (same MAX_ROWS law as $rows) and
        // keyed by the cluster id the row already carries. Rows with no
        // member detail (unmeasurable buckets) contribute nothing — the
        // renderers answer by omitting the section, which is honest.
        $ownership = [];
        foreach ($rows as $row) {
            $facts = $this->clusterFacts[$row['cluster']] ?? null;
            if ($facts === null || $facts['members'] === []) {
                continue;
            }
            $perFile = [];
            foreach ($facts['members'] as $member) {
                $perFile[] = [
                    'file'   => $member['file'],
                    'author' => $member['author'],
                    'date'   => $member['last'] === null ? null : $this->formatDate($member['last']['time']),
                ];
            }
            $ownership[$row['cluster']] = $perFile;
        }

        return new ClusterHistory(
            rows:         $rows,
            windowMonths: $this->windowMonths,
            omitted:      $omitted,
            notes:        $this->notes(),
            ownership:    $ownership,
        );
    }

    /**
     * Raise the doc's findings on clusters whose verdict says a twin was
     * fixed alone or diverged. DeclaredTwin precedent: findings append to
     * the cluster's architectural list and flow through every renderer.
     *
     * r1-C1: a run with ZERO candidate clusters (no cross-file pair survived
     * clustering) is the routine posture — correlate() legitimately stores no
     * facts there, so the armed report still emits its 'rows: []' sidecar key
     * instead of dying. The guard therefore rides the correlated LATCH, not
     * emptiness: annotate before correlate remains a loud misuse.
     *
     * @param list<Cluster> $clusters
     */
    public function annotateClusters(array $clusters): void
    {
        if (!$this->correlated) {
            throw new \LogicException('annotateClusters() called before correlate() — no verdicts exist yet');
        }
        foreach ($clusters as $cluster) {
            $facts = $this->clusterFacts[$cluster->id] ?? null;
            if ($facts === null) {
                continue;
            }
            if ($facts['verdict'] === self::VERDICT_RECENT_LONE_FIX) {
                $lone = $this->fixLoneOf($facts);
                if ($lone === null) {
                    continue;
                }
                $others = [];
                foreach ($facts['members'] as $member) {
                    if ($member['file'] === $lone['file']) {
                        continue;
                    }
                    $others[] = $member['file'] . ' ' . $this->describeLast($member['last']);
                }
                $message = sprintf(
                    '%s was changed alone in %s (%s, "%s") while %s — the fix-one-twin pattern behind classic clone drift',
                    $lone['file'],
                    substr($lone['lone']['sha'], 0, self::SHA_ABBREV),
                    $this->formatDate($lone['lone']['time']),
                    $lone['lone']['subject'],
                    $others === [] ? 'its twins have no dated history' : implode(', while ', array_slice($others, 0, 3)),
                );
                if ($this->hasDriftFinding($cluster)) {
                    $message .= '; corroborated by structural drift analysis (item 4.1)';
                }
                $cluster->architecturalFindings[] = new Finding(
                    analyzer: 'ClusterHistoryAnalyzer',
                    code: 'history-lone-fix',
                    message: $message,
                    severity: Finding::SEVERITY_WARNING,
                    suggestion: 'Port the lone fix to the remaining clone members, or extract the shared logic so the drift cannot recur.',
                );
            } elseif ($facts['verdict'] === self::VERDICT_RECENTLY_DIVERGED) {
                $lone = $this->anyLoneOf($facts);
                if ($lone === null) {
                    continue;
                }
                $cluster->architecturalFindings[] = new Finding(
                    analyzer: 'ClusterHistoryAnalyzer',
                    code: 'history-divergence',
                    message: sprintf(
                        '%s diverged in the last %d months (alone in %s, "%s") while its clone twins moved separately',
                        $lone['file'],
                        $this->windowMonths,
                        substr($lone['lone']['sha'], 0, self::SHA_ABBREV),
                        $lone['lone']['subject'],
                    ),
                    severity: Finding::SEVERITY_NOTE,
                    suggestion: 'Review whether the lone change should apply to the whole cluster.',
                );
            }
        }
    }

    /**
     * roster-S44 test witness (the HistoryCache::replayNotes() precedent):
     * how many REAL realpath() walks the run paid and how many member
     * paths answered from the memo. Pinned by
     * ClusterHistoryMemberWalkTest; never wired into a reporter or a
     * payload — an attribution surface, not product data.
     *
     * @return array{walks: int, hits: int}
     */
    public function realpathMemoStats(): array
    {
        return ['walks' => $this->realpathWalks, 'hits' => $this->realpathMemoHits];
    }

    /**
     * roster-S45 test witness (the realpathMemoStats precedent): how the
     * path-prefix repo cache answered — exact-key hits, prefix hits that
     * skipped a rev-parse spawn, and the spawns actually paid. Pinned by
     * ClusterHistoryBudgetPumpTest; never wired into a reporter or a
     * payload — an attribution surface, not product data.
     *
     * @return array{exact: int, prefix: int, spawn: int}
     */
    public function repoResolveStats(): array
    {
        return ['exact' => $this->repoExactHits, 'prefix' => $this->repoPrefixHits, 'spawn' => $this->repoSpawns];
    }

    /**
     * Aggregated posture notes — the skip-with-note family (scanNotes).
     *
     * @return list<string>
     */
    public function notes(): array
    {
        $notes = [];
        if ($this->gitAvailable === false) {
            $notes[] = 'history: the git binary is unavailable — every cluster reports unmeasurable';
            return $notes;
        }
        $counts = [
            'no_repository'        => 0,
            'untracked_files'      => 0,
            'uncommitted_member'   => 0,
            'git_timeout'          => 0,
            'history_unparseable'  => 0,
            'cross_repository_cluster' => 0,
            'unresolvable_files'   => 0,
        ];
        // Cluster-scoped honesty: count what the verdicts actually answer.
        // (issueBuckets stays a per-file diagnostic, never a note count.)
        foreach ($this->clusterFacts as $facts) {
            if ($facts['verdict'] !== self::VERDICT_UNMEASURABLE || !is_string($facts['reason'])) {
                continue;
            }
            if (isset($counts[$facts['reason']])) {
                $counts[$facts['reason']]++;
            }
        }
        if ($counts['no_repository'] > 0) {
            $notes[] = sprintf('history: %d clusters have members outside any git repository — those clusters report unmeasurable', $counts['no_repository']);
        }
        if ($counts['untracked_files'] > 0) {
            $notes[] = sprintf('history: %d clusters have untracked members — those clusters report unmeasurable', $counts['untracked_files']);
        }
        if ($counts['uncommitted_member'] > 0) {
            $notes[] = sprintf('history: %d clusters have members with uncommitted changes — those clusters report unmeasurable', $counts['uncommitted_member']);
        }
        if ($counts['git_timeout'] > 0) {
            $notes[] = sprintf('history: %d clusters hit a git deadline (%ss) — those clusters report unmeasurable', $counts['git_timeout'], number_format(GitCli::TIMEOUT_SECONDS));
        }
        if ($counts['history_unparseable'] > 0) {
            $notes[] = sprintf('history: %d clusters returned unreadable blame — those clusters report unmeasurable', $counts['history_unparseable']);
        }
        if ($counts['cross_repository_cluster'] > 0) {
            $notes[] = sprintf('history: %d clusters mix members from different repositories — those clusters report unmeasurable', $counts['cross_repository_cluster']);
        }
        if ($counts['unresolvable_files'] > 0) {
            $notes[] = sprintf('history: %d clusters could not resolve two distinct member files — those clusters report unmeasurable', $counts['unresolvable_files']);
        }
        return $notes;
    }

    // ------------------------------------------------------------------
    // fact collection
    // ------------------------------------------------------------------

    /**
     * @param array<string, list<array{start: int, end: int}>> $spansByFile the member spans the candidate pass resolved for $cluster (roster-S44 threading: a PARAMETER, not a transient property — the map's life is exactly one call, nothing re-walks members here, and the single call-site keeps the data flow honest)
     * @return array{verdict: string, reason: string|null, members: list<array{file: string, last: array{sha: string, time: int, msg: string}|null, lone: array{sha: string, time: int, subject: string, fix: bool}|null, author: string|null}>, coChange: list<array{a: string, b: string, times: int}>, activity: bool}
     */
    private function analyzeCluster(Cluster $cluster, array $spansByFile): array
    {
        if (count($spansByFile) < 2) {
            return $this->unmeasurable('unresolvable_files');
        }
        // roster-S41: the blame scope is the merged envelope of a file's
        // member spans (overlaps AND adjacent spans fuse into one arm);
        // every consulted line answer — lastTouch, commitsInRange, the
        // loneCommit shas — rides inside these arms, never outside them.
        /** @var array<string, list<array{start: int, end: int}>> $armsByFile */
        $armsByFile = [];
        foreach ($spansByFile as $abs => $spans) {
            $armsByFile[$abs] = self::mergeSpans($spans);
        }

        /** @var array<string, string> $relByFile */
        $relByFile   = [];
        /** @var array<string, list<string>> $aliasByRel */
        $aliasByRel  = [];
        $root        = null;
        foreach (array_keys($spansByFile) as $abs) {
            $repo = $this->resolveRepo($abs);
            if ($repo === null) {
                return $this->unmeasurable($this->issueBuckets[$abs] ?? 'no_repository');
            }
            if ($root !== null && $repo['root'] !== $root) {
                return $this->unmeasurable('cross_repository_cluster');
            }
            $root = $repo['root'];
            $blame = $this->blameFor($abs, $armsByFile[$abs]);
            if ($blame === null) {
                return $this->unmeasurable($this->issueBuckets[$abs] ?? 'history_unparseable');
            }
            $rel = $this->relOf($repo['root'], $abs);
            if ($rel === null) {
                // roster-S27 belt for blameFor's guard (which sees the same
                // inputs first): a mismatched member can never seed the
                // collectAliases map or a buildRow members[].file with
                // slice garbage — it answers the honest bucket.
                return $this->unmeasurable('cross_repository_cluster');
            }
            $relByFile[$abs] = $rel;
            $aliasByRel[$rel] = $this->collectAliases($rel, $blame);
        }

        $log     = $this->logFor((string)$root);
        // roster-S34: the derived indexes ride the SAME fetched stream —
        // built once per root here, consumed by every member leg below.
        $maps    = $log === null ? null : $this->mapsFor((string)$root);
        $members = [];
        /** @var list<int|null> $memberTimes */
        $memberTimes = [];
        foreach ($spansByFile as $abs => $spans) {
            $blame = $this->blameFor($abs, $armsByFile[$abs]);
            $rel   = $relByFile[$abs];
            $last  = null;
            $shas  = [];
            if ($blame !== null) {
                foreach ($spans as $span) {
                    $touch = $blame->lastTouch($span['start'], $span['end']);
                    if ($touch !== null && ($last === null || $touch['time'] > $last['time'])) {
                        $last = $touch;
                    }
                    foreach ($blame->commitsInRange($span['start'], $span['end']) as $sha) {
                        $shas[$sha] = true;
                    }
                }
            }
            // once-S190: capture the last-commit author from metadata the
            // BlameIndex already parsed (the commit() accessor existed
            // with zero consumers — this is the leg that made the fetched
            // bytes visible). Facts-internal only: buildRow keeps it OUT
            // of the payload rows; correlate() hands it to the human
            // surfaces via the ClusterHistory->ownership sidecar.
            $author = null;
            if ($blame !== null && $last !== null) {
                $author = $blame->commit($last['sha'])['author'] ?? null;
            }
            $members[] = [
                'file'   => $rel,
                'last'   => $last,
                'lone'   => $this->loneCommit($log, $rel, $aliasByRel, $shas, $maps),
                'author' => $author,
            ];
            $memberTimes[] = $last['time'] ?? null;
        }

        $activity = $log === null ? $this->blameActivity($memberTimes) : $this->logActivity($maps['byPath'], $aliasByRel);

        $facts = [
            'members'  => $members,
            'activity' => $activity,
        ];
        $classified = self::classify($facts, $log !== null, $memberTimes, $this->cutoffTime);
        return array_merge($facts, $classified, [
            'coChange' => $log === null ? [] : $this->coChange($log, $aliasByRel, $maps),
        ]);
    }

    /**
     * Pure verdict law (unit-testable without git): given collected
     * facts, which verdict does the doc's taxonomy choose?
     *
     * Degraded mode (log leg unavailable) loses the lone-ness proof but
     * keeps the dates: twins whose LAST committed change straddles the
     * window edge still diverge honestly, and "recent without a lone
     * claim" is reported as in_sync — absence of divergence evidence,
     * never a fabricated divergence. recent_lone_fix is unreachable
     * without the log leg, which is exactly right: the fix word lives in
     * commit subjects, lone-ness in file sets.
     *
     * @param array{members: list<array{file: string, last: array{sha: string, time: int, msg: string}|null, lone: mixed, author: string|null}>, activity: bool} $facts
     * @param list<int|null> $memberTimes
     * @return array{verdict: string, reason: string|null}
     */
    public static function classify(array $facts, bool $logAvailable, array $memberTimes, int $cutoffTime): array
    {
        foreach ($facts['members'] as $member) {
            if ($member['last'] === null) {
                return ['verdict' => self::VERDICT_UNMEASURABLE, 'reason' => 'uncommitted_member'];
            }
        }
        if (!$facts['activity']) {
            return ['verdict' => self::VERDICT_LONG_DRIFTED, 'reason' => null];
        }
        $anyLone = false;
        foreach ($facts['members'] as $member) {
            $lone = $member['lone'];
            if (!is_array($lone)) {
                continue;
            }
            $anyLone = true;
            if ($lone['fix'] === true) {
                return ['verdict' => self::VERDICT_RECENT_LONE_FIX, 'reason' => null];
            }
        }
        if ($anyLone) {
            return ['verdict' => self::VERDICT_RECENTLY_DIVERGED, 'reason' => null];
        }
        if (!$logAvailable) {
            $recent = 0;
            foreach ($memberTimes as $time) {
                if ($time !== null && $time >= $cutoffTime) {
                    $recent++;
                }
            }
            if ($recent > 0 && $recent < count($memberTimes)) {
                // Dates alone straddle the window edge: twins moved apart.
                return ['verdict' => self::VERDICT_RECENTLY_DIVERGED, 'reason' => 'dates_only_divergence'];
            }
            return ['verdict' => self::VERDICT_IN_SYNC, 'reason' => null];
        }
        return ['verdict' => self::VERDICT_IN_SYNC, 'reason' => null];
    }

    /**
     * @return array{verdict: string, reason: string|null, members: list<array{file: string, last: array{sha: string, time: int, msg: string}|null, lone: array{sha: string, time: int, subject: string, fix: bool}|null, author: string|null}>, coChange: list<array{a: string, b: string, times: int}>, activity: bool}
     */
    private function unmeasurable(string $reason): array
    {
        return [
            'verdict'   => self::VERDICT_UNMEASURABLE,
            'reason'    => $reason,
            'members'   => [],
            'coChange'  => [],
            'activity'  => false,
        ];
    }

    // ------------------------------------------------------------------
    // git legs (each cached, each fail-open)
    // ------------------------------------------------------------------

    private function probeGit(): void
    {
        if ($this->gitAvailable !== null) {
            return;
        }
        [$this->gitVersionOut, , $code] = GitCli::run(['git', '--version']);
        $this->gitAvailable = $code === 0;
    }

    /**
     * The member's path RESOLVED for the run — realpath() memoized on the
     * RAW path (roster-S44, fixes roster-054; the repoByDir pattern its
     * docblock names). A member present in C clusters used to pay C full
     * path-component walks (one in the candidate screen, one per
     * analyzeCluster); the memo answers every repeat from the table.
     * Mirrors resolveRepo's discipline: array_key_exists (so a cached
     * FALSE is an answer, not a miss), per-instance storage, no static.
     */
    private function realPathOf(string $raw): string|false
    {
        if (array_key_exists($raw, $this->realpathByRaw)) {
            ++$this->realpathMemoHits;
            return $this->realpathByRaw[$raw];
        }
        ++$this->realpathWalks;
        $abs = realpath($raw);
        $this->realpathByRaw[$raw] = $abs;
        return $abs;
    }

    /**
     * @return array{root: string, head: string}|null
     */
    private function resolveRepo(string $absFile): ?array
    {
        $dir = dirname($absFile);
        if (array_key_exists($dir, $this->repoByDir)) {
            // roster-S45: the exact-key law is unchanged — hits just
            // count it (the S44 witness-counter precedent).
            ++$this->repoExactHits;
            return $this->repoByDir[$dir];
        }
        $this->probeGit();
        $resolved = null;
        if ($this->gitAvailable === true) {
            // roster-S45 (fixes roster-030): the dir-keyed spawn storm
            // consults the PATH-PREFIX cache first — the deepest cached
            // ancestor's answer holds for $dir exactly while no git
            // boundary (.git directory or worktree gitfile) stands
            // inside the gap. A NULL cached answer is never consulted
            // downward (a repository may start BELOW a repo-less
            // directory), and a boundary in the gap hands the question
            // to git itself — the nested-repo dialect the S27 relOf
            // guard exists for can never be laundered by the cache.
            $prefix = $this->repoByPrefix($dir);
            if ($prefix !== null) {
                $this->repoByDir[$dir] = $prefix; // repeats ride the exact door
                return $prefix;
            }
            ++$this->repoSpawns;
            $root = GitCli::findRepositoryRoot($dir);
            if ($root === null) {
                $this->issueBuckets[$absFile] = 'no_repository';
            } else {
                $head = $this->headByRoot[$root] ?? GitCli::headSha($root);
                if ($head === null) {
                    $this->issueBuckets[$absFile] = 'no_repository';
                } else {
                    $this->headByRoot[$root] = $head;
                    $answer                  = ['root' => $root, 'head' => $head];
                    $this->repoByDir[$dir]   = $answer;
                    // git's own law, no second spawn: a proven toplevel
                    // answers for itself, so seeding the ROOT key gives
                    // every other subtree of this repository a cached
                    // ancestor to hit.
                    $this->repoByDir[$root] ??= $answer;
                    return $answer;
                }
            }
        } else {
            $this->issueBuckets[$absFile] = 'git_unavailable';
        }
        $this->repoByDir[$dir] = null;
        return $resolved;
    }

    /**
     * roster-S45: the deepest CACHED ancestor answer for $dir, gap-proven
     * — null when no cached entry may answer (nothing cached on the
     * ancestor chain, or a git boundary inside the gap of the deepest
     * positive entry, in which case no shallower positive entry can
     * answer either: it covers the same boundary).
     *
     * @return array{root: string, head: string}|null
     */
    private function repoByPrefix(string $dir): ?array
    {
        $probe = $dir;
        while (($parent = dirname($probe)) !== $probe) {
            $probe  = $parent;
            $answer = $this->repoByDir[$probe] ?? null;
            if ($answer === null) {
                continue; // uncached, or the null-cache precedent — neither answers downward
            }
            if ($this->gapHasGitBoundary($probe, $dir)) {
                return null; // a nested repository stands in the gap: git must price $dir itself
            }
            ++$this->repoPrefixHits;
            return $answer;
        }
        return null;
    }

    /**
     * roster-S45: any git boundary (.git directory OR worktree gitfile)
     * on the chain from $dir UP TO — but EXCLUDING — $ancestor? Stat-only
     * (no spawn, no realpath: the raw '/'-keyed discipline this cache has
     * always used); a boundary means resolveRepo must spawn and let git
     * adjudicate the nested repo. The tree is treated as static while
     * correlate() works — the exact roster-S44 memo law this rides. The
     * stats follow symlinks, and staying honest through that is the
     * scanner's shell-S31 symlink-candidate refusal gating members
     * upstream — the outer guard this probe may never re-implement.
     */
    private function gapHasGitBoundary(string $ancestor, string $dir): bool
    {
        $cur = $dir;
        while ($cur !== $ancestor && $cur !== '/' && $cur !== '.') {
            if (is_dir($cur . '/.git') || is_file($cur . '/.git')) {
                return true;
            }
            $parent = dirname($cur);
            if ($parent === $cur) {
                break;
            }
            $cur = $parent;
        }
        return false;
    }

    /**
     * roster-S45 (fixes roster-030): does $root still have cold-history
     * budget? The FIRST gated ask mints the root's deadline (the clock
     * never runs on warm-only work); expiry LATCHES the root closed
     * (0.0) so later asks short-circuit without clock arithmetic.
     * Callers gate only COLD legs — an in-process memo or disk-cache hit
     * never bills time, which is what keeps warm replays and default runs
     * byte-identical against the pre-S45 posture.
     */
    private function historyBudgetAllows(string $root): bool
    {
        if (array_key_exists($root, $this->budgetDeadlineByRoot)) {
            if ($this->budgetDeadlineByRoot[$root] <= 0.0) {
                return false; // closed: exhaustion latch or first-timeout feed
            }
            if (\hrtime(true) / 1e9 >= $this->budgetDeadlineByRoot[$root]) {
                $this->budgetDeadlineByRoot[$root] = 0.0; // exhaustion, latched once
                return false;
            }
            return true;
        }
        $this->budgetDeadlineByRoot[$root] = \hrtime(true) / 1e9 + self::HISTORY_BUDGET_SECONDS;
        return true;
    }

    /**
     * roster-S45: the FIRST-TIMEOUT feed of the shared latch — a blame
     * that died on GitCli's deadline un-salvaged closes the root's
     * budget, so "give up fast" prices the ROOT, not just the file that
     * happened to time out first.
     */
    private function exhaustHistoryBudget(string $root): void
    {
        $this->budgetDeadlineByRoot[$root] = 0.0;
    }

    /**
     * Parsed blame for one absolute file, cache-backed; null = unreadable.
     *
     * roster-S35 (fixes roster-005): `git blame` with no rev reads the
     * WORKING TREE, so the answer belongs to (HEAD, path, content) — the
     * disk entry is bound to the sha1 of the bytes blamed and loadBlame
     * refuses anything else. When the bytes cannot be hashed (a read
     * failure this method must not launder into a cacheable verdict) the
     * cache is bypassed in BOTH directions: git answers fresh and nothing
     * unverifiable is ever stored.
     *
     * roster-S41 (fixes roster-010): the capture is SCOPED to the file's
     * member arms — one `-L` per arm when this git accepts several, else
     * the single envelope window — and the cache key grows the sha256 of
     * that window spelling as its third leg, so a run map only ever
     * replays for the exact envelope it was captured under. Rename
     * aliases stay answerable under scoping: porcelain prints a commit's
     * metadata block at its FIRST occurrence, and the consulted shas'
     * first occurrences ride inside their own windows (the
     * `previous`/`filename` header-riding law, pinned by
     * ClusterHistoryScopedBlameTest against a real git mv).
     *
     * @param list<array{start: int, end: int}> $arms merged member spans
     */
    private function blameFor(string $absFile, array $arms): ?BlameIndex
    {
        $result = null;
        $repo   = $this->resolveRepo($absFile);
        if ($repo !== null) {
            $rel = $this->relOf($repo['root'], $absFile);
            if ($rel === null) {
                // roster-S27: the member does not live under the resolved
                // root (dialect mismatch or a symlink-resolved escape) —
                // blame on the slice artifact could only ever mis-accuse
                // it (historic false untracked_files cascade, roster-023).
                // Answer the honest bucket and cache the unreadability.
                $this->issueBuckets[$absFile] = 'cross_repository_cluster';
                $this->blameByFile[$absFile]  = ['' => null];
                return null;
            }
            $content = self::worktreeHash($absFile);
            // roster-S41 fix1 (C1 + M1): rungs descend multi-arms →
            // envelope → FULL FILE, each rung consulting the memo and the
            // disk under ITS OWN scope digest — the memo's identity is now
            // the same triple the disk door polices, so a capture scoped
            // for one cluster's arms can never answer another's, and an
            // envelope-shaped failure (a window past EOF, a 124 cut that
            // coveredWindows refused) poisons only its own digest. The
            // full rung mints the legacy '' scope: the exact pre-S41 argv
            // and the exact pre-S41 64-hex-pair cache door, so a host
            // without blame ranges degrades to yesterday's answer, never
            // to an 'untracked_files' mislabel.
            foreach ($this->blameLadder($arms) as $windows) {
                $digest = $windows === null ? '' : self::scopeDigest($windows);
                if (array_key_exists($digest, $this->blameByFile[$absFile] ?? [])) {
                    return $this->blameByFile[$absFile][$digest];
                }
                $key = $this->cache->blameKey($repo['head'], $absFile, $digest);
                if ($content !== null) {
                    $cached = $this->cache->loadBlame($key, $repo['head'], $rel, $content);
                    if ($cached !== null) {
                        // Warm leg, roster-S41's whole point: the scoped
                        // run map replays and the O(file) blame walk is
                        // never re-paid — no spawn at all on this path.
                        $this->blameByFile[$absFile][$digest] = $cached;
                        return $cached;
                    }
                }
                if (!$this->historyBudgetAllows($repo['root'])) {
                    // roster-S45 (fixes roster-030): budget exhaustion
                    // feeds the EXISTING git_timeout latch verbatim —
                    // same bucket, same null memo, same notes() census
                    // as the 124 arm below, never a forked note path.
                    // No stream was ever started, so there is nothing
                    // to salvage: an exhausted root answers the honest
                    // deadline bucket. The memo/disk doors ABOVE this
                    // gate stay un-gated — a verified capture is not
                    // the unbounded spend this budget prices.
                    $this->issueBuckets[$absFile]               = 'git_timeout';
                    $this->blameByFile[$absFile][$digest]       = null;
                    return null;
                }
                [$stdout, $code] = $this->runScopedBlame($repo['root'], $rel, $windows ?? []);
                if ($this->isImmediateRejection($stdout, $code)) {
                    if ($windows !== null && count($windows) > 1) {
                        // m2, stated: a 128 fatal for CONTENT reasons (a
                        // pathspec the window overshoots) shares the
                        // rejection signature and latches multi off for
                        // the instance. Correctness-safe: the envelope and
                        // full rungs both answer completely — only the
                        // multi-arm economy is lost.
                        $this->blameMultiRange = false;
                    }
                    if ($windows !== null) {
                        continue; // step the ladder down
                    }
                    $this->issueBuckets[$absFile] = 'untracked_files';
                    $this->blameByFile[$absFile][$digest] = null;
                    return null;
                }
                if ($code === 0) {
                    $parsed = BlameIndex::parse($stdout);
                    if ($parsed !== null) {
                        $result = $parsed;
                        if ($windows !== null && count($windows) > 1) {
                            $this->blameMultiRange = true;
                        }
                        if ($content !== null) {
                            // roster-S38: the run map is stored compactly;
                            // the in-process memo above holds the same
                            // compact index. roster-S41: stored under the
                            // rung's own key — the payload's runs answer
                            // for exactly these windows (or, at the full
                            // rung, for the whole file, ''-scope).
                            $this->cache->storeBlame($key, $repo['head'], $rel, $content, $parsed->runs, $parsed->commits, $parsed->previousPaths);
                        }
                        $this->blameByFile[$absFile][$digest] = $result;
                        return $result;
                    }
                    $this->issueBuckets[$absFile] = 'history_unparseable';
                    $this->blameByFile[$absFile][$digest] = null;
                    return null;
                }
                if ($code === GitCli::CODE_TIMEOUT) {
                    // roster-S41 salvage, the LOUD decision: the scoped ask
                    // covers 20-150x less walk than the whole file, so a 124
                    // here mostly means a stream cut AFTER its windows were
                    // fully narrated. roster-S26 (6682664) welded GitCli to
                    // hand back that partial stdout and never reclassify;
                    // coversWindows() decides whether the slice is the whole
                    // answer. A salvaged index is memoed but NEVER stored:
                    // the disk door's job is certifying complete captures,
                    // and an entry that rode a timeout would assert a
                    // lineage it does not have. At the FULL rung there is no
                    // smaller truth to fall to — the historic git_timeout
                    // bucket answers, exactly as pre-S41.
                    $salvaged = $windows === null ? null : self::salvageScopedBlame($stdout, $windows);
                    if ($salvaged !== null) {
                        $this->blameByFile[$absFile][$digest] = $salvaged;
                        return $salvaged;
                    }
                    $this->issueBuckets[$absFile] = 'git_timeout';
                    $this->blameByFile[$absFile][$digest] = null;
                    // roster-S45: the first-timeout feed of the shared
                    // latch — an un-salvaged deadline death CLOSES the
                    // root's budget, so "give up fast" prices the ROOT,
                    // not just the one file that happened to die first
                    // (pre-S45 every later cold ask re-paid the 124).
                    $this->exhaustHistoryBudget($repo['root']);
                    return null;
                }
                $this->issueBuckets[$absFile] = 'untracked_files';
                $this->blameByFile[$absFile][$digest] = null;
                return null;
            }
        }
        return $result;
    }

    /**
     * The rung ladder for one file's arms (roster-S41 fix1, M1): each
     * entry is a blame ask — a window list, or null for the WHOLE FILE.
     * Scoped rungs exist only while the probe says blame speaks -L (and
     * -L,-L for the multi rung); below either floor, the ladder is the
     * pre-S41 single whole-file ask. Rejections step down; the bottom's
     * rejection is the honest 'untracked_files'.
     *
     * @param list<array{start: int, end: int}> $arms
     *
     * @return list<list<array{start: int, end: int}>|null>
     */
    private function blameLadder(array $arms): array
    {
        if (!$this->blameRangeAllowed()) {
            return [null];
        }
        if (count($arms) > 1 && $this->blameMultiAllowed()) {
            return [$arms, [self::envelope($arms)], null];
        }
        return [[self::envelope($arms)], null];
    }

    /**
     * Does this git speak `-L` at all? Folklore floor 1.6 (blame ranges
     * shipped 2008) — below it, or on an unparseable version string, the
     * answer is the FULL-FILE fallback rung (roster-S41 fix1: the probe's
     * 'unsupported' leg lands on yesterday's whole-file blame under the
     * legacy '' scope, never on a mislabelled bucket). Latched; m1's
     * unparseable leg latches false too (the regex never re-runs).
     */
    private function blameRangeAllowed(): bool
    {
        if ($this->blameRangeSupported === null) {
            $this->blameRangeSupported = $this->gitVersionFloorMet(106);
        }
        return $this->blameRangeSupported;
    }

    /**
     * Merge member spans into blame arms: overlapping AND adjacent spans
     * (end + 1 == next start) fuse, so the window list is ascending,
     * disjoint, and stable — the same member set always spells the same
     * envelope digest.
     *
     * @param list<array{start: int, end: int}> $spans
     *
     * @return list<array{start: int, end: int}>
     */
    private static function mergeSpans(array $spans): array
    {
        usort($spans, static function (array $a, array $b): int {
            if ($a['start'] !== $b['start']) {
                return $a['start'] < $b['start'] ? -1 : 1;
            }
            if ($a['end'] !== $b['end']) {
                return $a['end'] < $b['end'] ? -1 : 1;
            }
            return 0;
        });
        /** @var list<array{start: int, end: int}> $arms */
        $arms = [];
        foreach ($spans as $span) {
            $last = count($arms) - 1;
            if ($last >= 0 && $span['start'] <= $arms[$last]['end'] + 1) {
                if ($span['end'] > $arms[$last]['end']) {
                    $arms[$last]['end'] = $span['end'];
                }
                continue;
            }
            $arms[] = ['start' => $span['start'], 'end' => $span['end']];
        }
        return $arms;
    }

    /**
     * The one range covering every arm (roster-S41): arms are merged
     * ascending, so the envelope is first.start..max end — computed by
     * walk, never by a negative-capable count offset.
     *
     * @param list<array{start: int, end: int}> $arms
     *
     * @return array{start: int, end: int}
     */
    private static function envelope(array $arms): array
    {
        $envelope = $arms[0];
        foreach ($arms as $arm) {
            if ($arm['end'] > $envelope['end']) {
                $envelope = ['start' => $envelope['start'], 'end' => $arm['end']];
            }
        }
        return $envelope;
    }

    /**
     * Does this git accept multiple -L ranges? The floor is an ECONOMIC
     * choice only: multi-range blame landed in git 1.8.4 (the Sunshine
     * series of 2013), so 2.0.0 is pre-answer-yes on anything modern and
     * pre-answer-envelope on anything older — never a wrong answer, just
     * the cheap leg skipped. An unparseable version string means envelope.
     * The load-bearing decider stays the empirical immediate-rejection arm
     * in blameFor(), which latches false on the first refused argv.
     */
    private function blameMultiAllowed(): bool
    {
        if ($this->blameMultiRange === null) {
            $this->blameMultiRange = $this->gitVersionFloorMet(200);
        }
        return $this->blameMultiRange;
    }

    /**
     * maj*100 + min against a floor; an unparseable version string never
     * meets one (m1: both doors latch on their first look — the regex
     * runs at most once per door per instance).
     */
    private function gitVersionFloorMet(int $floor): bool
    {
        if (preg_match('/version (\d+)\.(\d+)/', $this->gitVersionOut, $m) !== 1) {
            return false;
        }
        return (int) $m[1] * 100 + (int) $m[2] >= $floor;
    }

    /**
     * The blame argv, one -L per window, absolute line numbers throughout
     * (multi-range porcelain prints each window with its real end-of-file
     * positions, ascending — probed on git 2.43.0, and the parse domain
     * was already {1,int32} per roster-S38).
     *
     * @param list<array{start: int, end: int}> $windows
     *
     * @return array{0: string, 1: int}
     */
    private function runScopedBlame(string $root, string $rel, array $windows): array
    {
        $argv = ['git', '-C', $root, 'blame', '--porcelain'];
        foreach ($windows as $window) {
            $argv[] = '-L';
            $argv[] = $window['start'] . ',' . $window['end'];
        }
        $argv[] = '--';
        $argv[] = $rel;
        [$stdout, , $code] = GitCli::run($argv);
        return [$stdout, $code];
    }

    /**
     * A command the binary refused BEFORE printing: zero stdout and a
     * real error code. Timeout (124), the output-cap refusal (141) and
     * the no-launch sentinel (127) are transport verdicts GitCli already
     * owns — none of them is "this argv shape is unsupported".
     */
    private static function isImmediateRejection(string $stdout, int $code): bool
    {
        return $stdout === '' && $code !== 0
            && !in_array($code, [GitCli::CODE_TIMEOUT, GitCli::CODE_OUTPUT_LIMIT, GitCli::CODE_NO_LAUNCH], true);
    }

    /**
     * The key's third leg (roster-S41): sha256 over the exact window
     * spelling, so the envelope digest moves whenever any member span
     * moves the scope — the invalidation pin for contract item 3.
     *
     * @param list<array{start: int, end: int}> $windows
     */
    private static function scopeDigest(array $windows): string
    {
        $parts = [];
        foreach ($windows as $window) {
            $parts[] = $window['start'] . ',' . $window['end'];
        }
        return hash('sha256', implode('|', $parts));
    }

    /**
     * The 124 salvage gate (roster-S41): parse what arrived and hand back
     * an index ONLY if it completely answers the windows. The proven-length
     * seal in parse() is what makes this decidable — a stream cut mid-run
     * narrates fewer lines than the run declared, so the coverage walk
     * finds the gap and refuses. Static and side-effect free so the test
     * can drive the exact strings through the reflection door.
     *
     * @param list<array{start: int, end: int}> $windows
     */
    private static function salvageScopedBlame(string $stdout, array $windows): ?BlameIndex
    {
        if ($stdout === '') {
            return null;
        }
        $parsed = BlameIndex::parse($stdout);
        if ($parsed === null) {
            return null;
        }
        return $parsed->coversWindows($windows) ? $parsed : null;
    }

    /**
     * sha1 of the file's current working-tree bytes, diagnostic contained
     * — the IndexStore::readSourceHash posture (once-S92): a bare
     * sha1_file() E_WARNING under a displaying SAPI is a corrupt
     * machine-parsed document on our stdout streams. null names no
     * bytes, so no cache entry may bind to them (roster-S35).
     */
    private static function worktreeHash(string $absFile): ?string
    {
        set_error_handler(static fn (): bool => true);
        try {
            $hash = sha1_file($absFile);
        } finally {
            restore_error_handler();
        }
        return is_string($hash) ? $hash : null;
    }

    /**
     * The ONE `git log -M --name-only --since` per repo, cache-backed.
     * null = log leg unavailable; callers degrade to dates-only law.
     *
     * roster-S29 (fixes roster-021) — third site of the quotePath family,
     * mirroring the FileScanner::resolveDiffCohort leg (once-S68) and the
     * ScanningStage leg that shares it (once-139), never a fourth dialect:
     *  • `-c core.quotePath=false` keeps non-ASCII paths as the raw bytes
     *    that exist on disk, never octal-escaped quotes that could not
     *    match — parseLog stores these lines verbatim and touches()
     *    `in_array`s them against the real-path alias lists, so a quoted
     *    `"s\303\274mmary.php"` never registers a twin: touchedOther
     *    stayed false and the analyzer FABRICATED a lone verdict (plus
     *    recent_lone_fix under a fix-shaped subject) on a commit that
     *    really moved with its twin, while coChange undercounted.
     *  • the honest boundary of the flag: git still quotes CONTROL bytes
     *    (tab, `"`, `\`) under quotePath=false — this is an emission-side
     *    cure for the non-ASCII family the finding raised, not a general
     *    unquote parser (a decode leg would fight git's own quoting law
     *    and the family's other homes have none).
     *
     * roster-S30 (fixes roster-027) — the record delimiter switched from
     * RS (%x1e) to NUL (%x00): a commit object cannot carry a NUL byte,
     * so no subject can forge a record boundary any more (RS was
     * subject-legal and did exactly that — see parseLog's law). A stream
     * whose framing is inconsistent degrades the WHOLE leg to the
     * dates-only law through the null contract below; it is never
     * half-parsed, because selective record loss is precisely the shape
     * the forge rode (a twin-touching commit whose file-list evidence
     * vanished reads as a lone fix). The refusal never enters the cache:
     * framing kills the source; roster-S37's replay fences close the
     * other door.
     *
     * @return list<array{sha: string, time: int, subject: string, files: list<string>}>|null
     */
    private function logFor(string $root): ?array
    {
        if (array_key_exists($root, $this->logByRepo)) {
            return $this->logByRepo[$root];
        }
        $records = null;
        $head    = $this->headByRoot[$root] ?? GitCli::headSha($root);
        if ($head !== null) {
            $this->headByRoot[$root] = $head;
            $key                     = $this->cache->logKey($head, $this->cutoffTime);
            $cached                  = $this->cache->loadLog($key, $head, $this->cutoffTime);
            if ($cached !== null) {
                $records = $cached;
            } elseif ($this->historyBudgetAllows($root)) {
                // roster-S45: an un-budgeted root answers EXACTLY like
                // the historic 124 leg below — logByRepo latches null
                // (leg unavailable, dates-only law, never retried). No
                // new verdict shape: the budget shares the timeout's
                // own degradation posture on this leg.
                [$stdout, , $code] = GitCli::run([
                    'git', '-C', $root,
                    '-c', 'core.quotePath=false',
                    'log', '-M', '--name-only',
                    '--since=@' . $this->cutoffTime,
                    '--format=%x00%H %ct %s',
                    '--',
                ]);
                if ($code === 0) {
                    $parsed = $this->parseLog($stdout);
                    if ($parsed !== null) {
                        $records = $parsed;
                        $this->cache->storeLog($key, $head, $this->cutoffTime, $records);
                    }
                    // roster-S30: null = FRAMING REFUSAL, not an empty log.
                    // The leg degrades whole to the dates-only law and the
                    // half-understood stream never reaches the cache (a
                    // poisoned payload would re-ride every future run —
                    // roster-S37 fences the replay door, this arm fences
                    // the write).
                } elseif ($code !== GitCli::CODE_TIMEOUT) {
                    // e.g. a repository without commits: a real zero answer.
                    $records = [];
                }
            }
        }
        $this->logByRepo[$root] = $records;
        return $records;
    }

    /**
     * roster-S34 (fixes roster-009) — ONE set of derived indexes per root,
     * built beside logFor from the stream logFor already fetched. The two
     * maps replace the per-member re-derivation the consumers each used to
     * run: loneCommit rebuilt sha->record over the whole log for every
     * member, and logActivity/coChange/touches walked every record's file
     * list linearly per alias. Same answers, no re-scan: bySha mirrors the
     * historic loop's LAST-WINS law (later records shadow earlier same-sha
     * entries — only reachable through a legacy cache payload; the stream
     * itself cannot repeat a sha) and byPath keys the records' file strings
     * VERBATIM, exactly the form the historic in_array compared against
     * (quotePath=false raw bytes; C-quoted spellings stay honest misses —
     * the roster-S29 boundary, preserved key-for-key). The maps carry
     * positions into the $log LIST, so a lookup yields the identical record
     * the historic map stored.
     *
     * @return array{bySha: array<string, int>, byPath: array<string, list<int>>}|null
     */
    private function mapsFor(string $root): ?array
    {
        if (array_key_exists($root, $this->mapByRoot)) {
            return $this->mapByRoot[$root];
        }
        $log = $this->logFor($root);
        $this->mapByRoot[$root] = $log === null ? null : self::deriveMaps($log);
        return $this->mapByRoot[$root];
    }

    /**
     * The two map laws, in one home. Pure over the fetched stream — no
     * probe, no clock, no cache.
     *
     * @param list<array{sha: string, time: int, subject: string, files: list<string>}> $log
     * @return array{bySha: array<string, int>, byPath: array<string, list<int>>}
     */
    private static function deriveMaps(array $log): array
    {
        $bySha  = [];
        $byPath = [];
        foreach ($log as $index => $record) {
            $bySha[$record['sha']] = $index; // last-wins, the historic loneCommit law
            foreach ($record['files'] as $file) {
                $byPath[$file][] = $index;   // ascending postings per raw path spelling
            }
        }
        return ['bySha' => $bySha, 'byPath' => $byPath];
    }

    /**
     * Parse the ONE log stream into records. null = the framing is
     * inconsistent and the WHOLE stream is refused (logFor's contract
     * then degrades the leg to the dates-only law); a chunk that is not
     * a record is never dropped as one selective loss.
     *
     * roster-S30 (fixes roster-027) — framing switched from RS to NUL.
     * A commit subject may carry any byte but newline, and RS (\x1e)
     * was such a byte: the crafted subject `fix\x1e` forged a record
     * boundary in the %x1e stream — the header fragment survived without
     * its file list, the orphan remainder failed the header regex and
     * was silently skipped, and a carrier can even embed a whole fake
     * header that re-mints an ALREADY-PARSED sha (bySha is last-wins, so
     * an older carrier commit rewrote the newer victim's record): the
     * flagship recent_lone_fix verdict became forgeable from subject
     * bytes alone. NUL admits no such trick — git's loose-object format
     * terminates the object header at NUL and its commit parser rejects
     * NUL bytes in messages outright (`git commit -F -` refuses them;
     * argv cannot even carry one) — so every byte between two separators
     * belongs to exactly one record, and delimiter-shaped bytes (RS, US,
     * any control but \n) ride the header regex's byte-wise `(.*)$`
     * capture (no /u modifier: `.` is any-but-newline) into the subject
     * as inert DATA. roster-S32 narrowed that DATA claim to the NON-forge
     * controls: the same byte-wise capture also admitted ESC and CR (real
     * git transports both in a subject), so the forge pair is substituted
     * to ControlText's visible marker at capture — RS/US-shaped bytes
     * still ride byte-exact as data, and verdict strings, cache payloads
     * and the JSON sidecar never see a raw ESC or CR from this leg again.
     *
     * Line-safety adjudication for the \n splitters downstream of the
     * record explode: %s is git's SUBJECT — the message's first line —
     * so no \n byte can enter it; multi-line BODIES are never emitted at
     * all (the format carries no %b), so a body's newlines cannot
     * interact with %x00 records; --name-only C-quotes \n (and every
     * control byte) inside path names, so file lines carry no raw \n
     * either. NUL adds no re-split hazard downstream: parsed fields
     * cannot contain \0 at all (the commit-object law above), which
     * keeps the coChange pair-key separator (`$a . "\0" . $b`, rels are
     * filesystem paths — NUL-free by syscall), the explicit
     * `trim($chunk, "\n")` charlist, and the default-charset `trim($file)`
     * (its list names \0, but no field can carry it) all inert.
     *
     * @return list<array{sha: string, time: int, subject: string, files: list<string>}>|null
     */
    private function parseLog(string $stdout): ?array
    {
        if ($stdout === '') {
            return []; // zero commits in the window: a real zero answer, not a refusal
        }
        if (!str_starts_with($stdout, "\0")) {
            // Foreign framing (e.g. the legacy %x1e stream another emitter
            // produced) or a truncated head: nothing after here is
            // trustworthy, so refuse it ALL — the dates-only answer is
            // honest, a partial parse is the forge's new shape.
            return null;
        }
        $chunks = explode("\0", $stdout);
        array_shift($chunks); // the empty head before the FIRST separator
        $records = [];
        foreach ($chunks as $chunk) {
            $chunk = trim($chunk, "\n");
            if ($chunk === '') {
                return null; // two separators, no record between — git never emits this gap
            }
            $lines  = explode("\n", $chunk);
            $header = array_shift($lines);
            // roster-S31 widens only the hex field ({40,64}) — sha256-object
            // repos print 64-hex %H; object-format is repo-global so a
            // stream never mixes widths. Everything else is the untouched
            // roster-S30 law: one bad header condemns the whole stream.
            if (!is_string($header) || preg_match('/^([0-9a-f]{40,64}) (\d+) (.*)$/', $header, $m) !== 1) {
                return null; // selective loss was the roster-027 failure mode: one bad header condemns the stream, never the neighbours
            }
            $files = [];
            foreach ($lines as $file) {
                $file = trim($file);
                if ($file !== '') {
                    $files[] = $file;
                }
            }
            $records[] = [
                'sha'     => $m[1],
                'time'    => (int)$m[2],
                // roster-S32 (fixes roster-008): the byte-wise `(.*)$`
                // capture admits ESC and CR (real git transports both in a
                // subject), and trim($chunk, "\n") above never strips a CR.
                // Substitute the forge bytes at capture — the one
                // parse-don't-validate point feeding verdict text, rows,
                // the JSON sidecar and storeLog alike. Non-forge
                // delimiter-shaped bytes (RS, US, SOH, VT, DEL…) stay inert
                // subject DATA exactly as the roster-S30 law adjudicated;
                // NUL cannot reach here at all (the framing above).
                'subject' => ControlText::substitute($m[3]),
                'files'   => $files,
            ];
        }
        return $records;
    }

    // ------------------------------------------------------------------
    // cluster-level computations
    // ------------------------------------------------------------------

    /**
     * The lone commit for one member file: the latest blame commit of
     * its lines that sits inside the window AND touched no other cluster
     * file (rename-aliased). null when no commit answers that description.
     *
     * @param list<array{sha: string, time: int, subject: string, files: list<string>}>|null $log
     * @param array<string, list<string>> $aliasByRel
     * @param array<string, true> $blameShas
     * @param array{bySha: array<string, int>, byPath: array<string, list<int>>}|null $maps pre-derived indexes for $log (roster-S34); null falls back to a one-shot derivation over the stream — the hermetic seams' shape
     * @return array{sha: string, time: int, subject: string, fix: bool}|null
     */
    private function loneCommit(?array $log, string $rel, array $aliasByRel, array $blameShas, ?array $maps = null): ?array
    {
        if ($log === null || $blameShas === []) {
            return null;
        }
        // roster-S34 (fixes roster-009): the sha->record map is the root's,
        // derived ONCE beside logFor — no per-member rebuild. The fallback
        // exists for single-stream seam calls only; production (analyze-
        // Cluster) always passes the shared maps.
        $maps ??= self::deriveMaps($log);
        $byPath = $maps['byPath'];
        $best   = null;
        foreach (array_keys($blameShas) as $sha) {
            $index = $maps['bySha'][$sha] ?? null;
            if ($index === null) {
                continue; // beyond the log's reach: no lone claim
            }
            $record = $log[$index];
            if ($record['time'] < $this->cutoffTime) {
                continue; // outside the window: no lone claim
            }
            if (!$this->touches($byPath, $aliasByRel[$rel] ?? [$rel], $index)) {
                continue; // the record does not list this file
            }
            $touchedOther = false;
            foreach ($aliasByRel as $otherRel => $aliases) {
                if ($otherRel === $rel) {
                    continue;
                }
                if ($this->touches($byPath, $aliases, $index)) {
                    $touchedOther = true;
                    break;
                }
            }
            if ($touchedOther) {
                continue; // moved with a twin — not lone
            }
            if ($best === null || $record['time'] > $best['time']) {
                $best = [
                    'sha'     => $record['sha'],
                    'time'    => $record['time'],
                    'subject' => $record['subject'],
                    'fix'     => preg_match(self::FIX_PATTERN, $record['subject']) === 1,
                ];
            }
        }
        return $best;
    }

    /**
     * Map-leg membership (roster-S34): does record $index list ANY of the
     * aliases? The historic walk compared the record's verbatim file
     * strings against the alias list with a strict in_array; the postings
     * map carries those same verbatim strings as keys, so membership is
     * the alias key existing with the index among its postings — raw-key
     * law preserved (C-quoted spellings stay honest misses, roster-S29).
     *
     * @param array<string, list<int>> $byPath
     * @param list<string>             $aliases
     */
    private function touches(array $byPath, array $aliases, int $index): bool
    {
        foreach ($aliases as $alias) {
            if (in_array($index, $byPath[$alias] ?? [], true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Any record of the window touching any member alias at all? Consumes
     * the postings map (roster-S34): an alias with a non-empty posting
     * list IS an existing record touching it — the historic double walk
     * over records asked exactly this question.
     *
     * @param array<string, list<int>>      $byPath
     * @param array<string, list<string>>   $aliasByRel
     */
    private function logActivity(array $byPath, array $aliasByRel): bool
    {
        foreach ($aliasByRel as $aliases) {
            foreach ($aliases as $alias) {
                if (($byPath[$alias] ?? []) !== []) {
                    return true;
                }
            }
        }
        return false;
    }

    /** @param list<int|null> $memberTimes */
    private function blameActivity(array $memberTimes): bool
    {
        foreach ($memberTimes as $time) {
            if ($time !== null && $time >= $this->cutoffTime) {
                return true;
            }
        }
        return false;
    }

    /**
     * How often each file pair moved in the SAME commit (doc question 4),
     * within the window, rename-aliased, capped for presentation.
     *
     * @param list<array{sha: string, time: int, subject: string, files: list<string>}> $log
     * @param array<string, list<string>> $aliasByRel
     * @param array{bySha: array<string, int>, byPath: array<string, list<int>>}|null $maps pre-derived indexes (roster-S34); null falls back to a one-shot derivation
     * @return list<array{a: string, b: string, times: int}>
     */
    private function coChange(array $log, array $aliasByRel, ?array $maps = null): array
    {
        $maps ??= self::deriveMaps($log);
        $byPath = $maps['byPath'];
        $rels   = array_keys($aliasByRel);
        sort($rels);
        // roster-S34: postings instead of a per-record linear walk. A
        // record joins rel's touched-set exactly when its index is in one
        // of the rel's alias postings — the same relation the historic
        // touches() asked per record. Per-record hit ordering is dead
        // weight here: the counts key is the sorted rel pair (i<j over the
        // sorted $rels), and the usort comparator below is a TOTAL order
        // over the distinct pair keys, so the insertion order it ever saw
        // cannot show in the output.
        $touched = [];
        foreach ($rels as $rel) {
            $set = [];
            foreach ($aliasByRel[$rel] as $alias) {
                foreach ($byPath[$alias] ?? [] as $index) {
                    $set[$index] = true;
                }
            }
            $touched[$rel] = $set;
        }
        $counts = [];
        $n      = count($rels);
        for ($i = 0; $i < $n; $i++) {
            for ($j = $i + 1; $j < $n; $j++) {
                $shared = count(array_intersect_key($touched[$rels[$i]], $touched[$rels[$j]]));
                if ($shared > 0) {
                    $counts[$rels[$i] . "\0" . $rels[$j]] = $shared;
                }
            }
        }
        $rows = [];
        foreach ($counts as $key => $times) {
            [$a, $b] = explode("\0", (string)$key, 2);
            $rows[] = ['a' => $a, 'b' => $b, 'times' => $times];
        }
        usort($rows, static function (array $x, array $y): int {
            $byTimes = $y['times'] <=> $x['times'];
            return $byTimes !== 0 ? $byTimes : strcmp($x['a'] . "\0" . $x['b'], $y['a'] . "\0" . $y['b']);
        });
        return array_slice($rows, 0, self::MAX_COCHANGE);
    }

    /**
     * @param array{verdict: string, reason: string|null, members: list<array{file: string, last: array{sha: string, time: int, msg: string}|null, lone: array{sha: string, time: int, subject: string, fix: bool}|null, author: string|null}>, coChange: list<array{a: string, b: string, times: int}>, activity: bool} $facts
     * @return array{cluster: string, verdict: string, reason: string|null, members: list<array{file: string, last_sha: string|null, last_date: string|null, lone: array{sha: string, date: string, subject: string, fix: bool}|null}>, co_change: list<array{a: string, b: string, times: int}>}
     */
    private function buildRow(Cluster $cluster, array $facts): array
    {
        $members = [];
        foreach ($facts['members'] as $member) {
            $lone = is_array($member['lone']) ? $member['lone'] : null;
            $last = is_array($member['last']) ? $member['last'] : null;
            // NOTE (once-S190): $member['author'] is deliberately NOT
            // picked here — the emitted member shape is the frozen
            // JsonSchemaSpec::historyRowTypeName contract (author in rows
            // would widen what is EMITTED = schema version event). The
            // authorship rides the ClusterHistory->ownership sidecar
            // instead, for human-facing renderers only.
            $members[] = [
                'file'      => $member['file'],
                'last_sha'  => $last === null ? null : substr($last['sha'], 0, self::SHA_ABBREV),
                'last_date' => $last === null ? null : $this->formatDate($last['time']),
                'lone'      => $lone === null ? null : [
                    'sha'     => substr($lone['sha'], 0, self::SHA_ABBREV),
                    'date'    => $this->formatDate($lone['time']),
                    'subject' => $lone['subject'],
                    'fix'     => $lone['fix'],
                ],
            ];
        }
        return [
            'cluster'   => $cluster->id,
            'verdict'   => $facts['verdict'],
            'reason'    => $facts['reason'],
            'members'   => $members,
            'co_change' => $facts['coChange'],
        ];
    }

    // ------------------------------------------------------------------
    // helpers
    // ------------------------------------------------------------------

    // distinctFiles() retired by roster-S44: its realpath-per-member walk
    // was the run's second bill for the same paths. The candidate pass in
    // correlate() now resolves each member once (realPathOf memo) and
    // threads the span map straight into analyzeCluster.

    /**
     * The member's path RELATIVE to its repository root — the single
     * rel pathspec every blame/log leg speaks — or null when the slice
     * has no honest answer.
     *
     * roster-S27 (fixes roster-023): the slice is GUARDED. The old body
     * blindly trusted that $abs carries the $root prefix; when it did
     * not — a Windows-dialect root meeting a forward-slashed abs, or a
     * symlink-resolved path that escaped the root — the substr result
     * was a byte-artifact dressed as a path ('itory/x.php', '.php'),
     * which then rode into `git blame -- <rel>` and mis-accused TRACKED
     * members through the untracked_files bucket, poisoned the
     * collectAliases seed and published slice garbage as
     * buildRow members[].file. A prefix mismatch now answers null and
     * callers route the member to the honest cross_repository_cluster
     * bucket — the file's existing notes() vocabulary, no new label
     * dialect. On a matching prefix the expression is byte-identical to
     * the historic ltrim/substr answer (normal paths emit nothing new;
     * the Golden surfaces do not move).
     */
    private function relOf(string $root, string $abs): ?string
    {
        if (!str_starts_with($abs, $root . '/')) {
            return null;
        }
        return ltrim(substr($abs, strlen($root)), '/');
    }

    /**
     * Alias set for a file: its current path plus every previous name
     * blame saw crossing rename boundaries into it.
     *
     * @return list<string>
     */
    private function collectAliases(string $rel, BlameIndex $blame): array
    {
        $set = [$rel];
        foreach ($blame->previousPaths as $prev) {
            $set[] = $prev;
        }
        $unique = array_values(array_unique($set));
        sort($unique);
        return $unique;
    }

    private function formatDate(int $time): string
    {
        return gmdate('Y-m-d', $time);
    }

    /** @param array{sha: string, time: int, msg: string}|null $last */
    private function describeLast(?array $last): string
    {
        if ($last === null) {
            return 'has no committed history';
        }
        return 'last changed ' . $this->formatDate($last['time']);
    }

    /**
     * @param array{verdict: string, reason: string|null, members: list<array{file: string, last: array{sha: string, time: int, msg: string}|null, lone: array{sha: string, time: int, subject: string, fix: bool}|null, author: string|null}>, coChange: list<array{a: string, b: string, times: int}>, activity: bool} $facts
     * @return array{file: string, lone: array{sha: string, time: int, subject: string, fix: bool}}|null
     */
    private function fixLoneOf(array $facts): ?array
    {
        $best = null;
        foreach ($facts['members'] as $member) {
            $lone = $member['lone'];
            if (!is_array($lone) || $lone['fix'] !== true) {
                continue;
            }
            if ($best === null || $lone['time'] > $best['lone']['time']) {
                $best = ['file' => $member['file'], 'lone' => $lone];
            }
        }
        return $best;
    }

    /**
     * @param array{verdict: string, reason: string|null, members: list<array{file: string, last: array{sha: string, time: int, msg: string}|null, lone: array{sha: string, time: int, subject: string, fix: bool}|null, author: string|null}>, coChange: list<array{a: string, b: string, times: int}>, activity: bool} $facts
     * @return array{file: string, lone: array{sha: string, time: int, subject: string, fix: bool}}|null
     */
    private function anyLoneOf(array $facts): ?array
    {
        $best = null;
        foreach ($facts['members'] as $member) {
            $lone = $member['lone'];
            if (!is_array($lone)) {
                continue;
            }
            if ($best === null || $lone['time'] > $best['lone']['time']) {
                $best = ['file' => $member['file'], 'lone' => $lone];
            }
        }
        return $best;
    }

    private function hasDriftFinding(Cluster $cluster): bool
    {
        foreach ($cluster->architecturalFindings as $finding) {
            if (str_starts_with($finding->code, 'drift-')) {
                return true;
            }
        }
        return false;
    }
}
