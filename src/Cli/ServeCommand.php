<?php
declare(strict_types=1);

namespace Phpdup\Cli;

use Phpdup\Parallel\WorkerPool;
use Phpdup\Server\AnalysisWorker;
use Phpdup\Server\Application;
use Phpdup\Util\Json;
use SugarCraft\Core\Util\Proc\BoundedShutdown;
use Symfony\Component\Console\Command\Command as SymfonyCommand;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `phpdup serve` — minimal HTTP server fronting the analysis pipeline.
 *
 * Dependency-light: uses `stream_socket_server` and a hand-rolled
 * HTTP/1.1 request parser. No ReactPHP / Amp; this is meant for
 * dev / small-team use, not production. For realistic deployment
 * the Application class can be lifted into a more capable runtime
 * (Roadrunner, FrankenPHP, FPM behind nginx, etc.).
 *
 * Routes mirror docs/SERVER.md — exactly the seven method+path pairs of
 * {@see self::ROUTE_ALLOW_LIST}; anything else is 404 before the body
 * is read, and since once-160 (E-47) only after the trust verdicts have
 * run: a hostile Host on an unknown path reads the same 400-class
 * refusal as a known one — never a route-existence oracle — and behind
 * a bearer token the unknown path rides the single 401 door inside
 * {@see Application::handle()} (header-only, no body byte awaited)
 * before any 404 may answer:
 *
 *   GET  /healthz               → readiness verdict (once-S91): 200 plain
 *                                 "ok" while this deployment can admit
 *                                 jobs; 503 with a path-free reason line
 *                                 when the async worker is dead or a
 *                                 worker-less deployment 503s POST /jobs
 *   POST /analyze               → run phpdup synchronously on a posted
 *                                 paths[] payload, return JSON report
 *   POST /jobs                  → enqueue an analysis, return job id
 *                                 (async via the worker when it spawned;
 *                                 a deployment whose worker never came
 *                                 up — phar included — refuses 503
 *                                 'async unavailable' instead of running
 *                                 inline, once-S73; see the async-jobs
 *                                 section of docs/SERVER.md)
 *   GET  /jobs/{id}             → fetch job status / result
 *   GET  /api/jobs              → list all jobs
 *   GET  /api/jobs/{id}         → fetch job status (status-only)
 *   GET  /api/jobs/{id}/result  → fetch job result file
 *
 * Security notes
 * --------------
 * - Default bind is `127.0.0.1`; binding to a public address (`0.0.0.0`,
 *   `::`) requires the explicit `--bind-public` flag AND a `--token`.
 *   The server refuses to bind publicly without a bearer token.
 * - Inbound bodies are capped at {@see Application::MAX_BODY_BYTES} via
 *   the `Content-Length` header; oversize requests get a 413 response
 *   without ever entering the application. The gate reads ONLY anchored,
 *   exact-name `Content-Length` lines (shell-033): a decoy
 *   `X-Content-Length:` or `Content-Lengthings:` cannot hijack it, and two
 *   distinct values refuse the request with 400 before any byte-count
 *   decision (first-vs-last) is made at all. Shape is gated too
 *   (shell-024): every line-start occurrence must be a plain digit run,
 *   and one carrying an obs-fold continuation is ambiguous — either
 *   answers 400 `invalid Content-Length` instead of silently demoting the
 *   header to absent and letting the body read size itself blind.
 * - An announced `Content-Length` on a BODY-LESS method (shell-031:
 *   GET/HEAD/OPTIONS/DELETE) is DISCARDED — the body-read wait, and the
 *   413 size decision riding it, are armed for body-carrying methods
 *   only. Honouring the field on those verbs made `GET /healthz` with
 *   `Content-Length: 999999` sit in the read window until the deadline
 *   answered 408; the instant 200 is restored, while the shape/conflict
 *   refusals above still fire for every method.
 * - The mirror law (shell-030): a BODY-CARRYING method with NO framing
 *   at all — no `Content-Length` (none arrived) and no `Transfer-
 *   Encoding` (refused above) — answers 411 `Length Required` before the
 *   arriving tail is absorbed and before the application is consulted.
 *   Pre-step such a POST was answered from whatever body bytes happened
 *   to share the first read: a `POST /jobs` could be ACCEPTED on a body
 *   the transport never framed (202 + job id on pre-buffered tail), and
 *   a request whose tail had not arrived yet dispatched as an accidental
 *   empty body. An explicit `Content-Length: 0` stays a framed empty
 *   body and dispatches; the body-less verbs above keep their no-wait
 *   arm.
 * - Duplicate `Host` lines refuse as a pair (shell-032): an anchored
 *   scan — the same exact-name law the Content-Length collectors above
 *   follow, extended to count `Host:` spellings that arrive as obs-fold
 *   continuations, because that fold is the same last-wins overwrite
 *   wearing whitespace — answers 400 `conflicting Host headers` as soon
 *   as the block carries more than one DISTINCT authority value, before
 *   header extraction and before the once-046 trust verdict reads the
 *   field. A silent last-wins merge there is the DNS-rebinding bypass:
 *   `Host: evil.test` + `Host: 127.0.0.1` would be adjudicated on
 *   whichever value was written last while an upstream reader of the
 *   same wire voted on the other. Agreeing repeats act as one field
 *   (the shell-033 Content-Length posture) and a lone field — folds
 *   included — keeps its verdict untouched; the pair-refusal itself is
 *   unconditional: every bind answers it, enforced gate or not.
 * - The method+path pair is matched against an allow-list before the
 *   body is read, so unknown routes do not consume request bytes.
 * - Request framing is HTTP/1.1 without chunked bodies (shell-047): a
 *   `Transfer-Encoding` header is answered 400 with an explanatory body
 *   before any body byte is read, and the header section terminates on
 *   either the canonical CRLF CRLF or the RFC 7230 bare-LF `\n\n`, so a
 *   piped LF-only client (`printf 'GET /x HTTP/1.1\n\n' | nc …`) is
 *   served immediately instead of hanging until it closes.
 * - When a token is set, all requests require `Authorization: Bearer <token>`.
 *   A `--bind-public` riding a token shorter than
 *   {@see self::PUBLIC_TOKEN_MIN_LENGTH} characters prints a loud
 *   SECURITY notice at startup — the mandate was token presence, and a
 *   presence that brute-forces is not the authentication story the
 *   public bind believes it bought (once-161,
 *   {@see self::weakPublicTokenNotice()}).
 * - A loopback bind wires the Application with the bound Host authorities
 *   (once-046, re-grounded by once-162: the loopback/public verdict reads
 *   the address the listening socket ACTUALLY reports through
 *   {@see self::trustGateFor()}, fail-closed — a configured-loopback
 *   intent is never loosened by a surprise bound name, and a physically
 *   loopback socket arms the gate even behind a public spelling):
 *   {@see Application::requestTrustViolation()} refuses a Host
 *   outside them (400 — the DNS-rebinding defence), a cross-site `Origin`
 *   (403 — only same-origin fetch semantics exist, the daemon never sends
 *   CORS), and a POST whose Content-Type is not exactly `application/json`
 *   (415 — the `text/plain` simple-form CSRF defence), all from the header
 *   section alone, before a body byte is awaited; `Application::handle()`
 *   re-runs the same verdict as the authoritative second gate. A public
 *   bind mandates `--token` and keeps the gate unenforced: the bearer
 *   header is a custom shape no cross-site form can set, and behind a
 *   reverse proxy the visible Host is the proxy's, not the daemon's.
 *   The loopback gate's TLS-terminating-proxy workflow is the opt-in
 *   `--trusted-proxy` list (once-S164, NET-02): a request whose TCP peer
 *   matches a declared address may attest the front through
 *   `X-Forwarded-Host` (rightmost token, the named proxy's own write),
 *   joining the Host allow-list and unlocking the matching `https`
 *   Origin; from any other peer the header is never read. Addresses are
 *   parsed at the door ({@see self::parseTrustedProxies()} — malformed
 *   refuses startup), the armed/inert posture prints once at startup
 *   ({@see self::trustedProxyNotice()}), and the default-off list leaves
 *   every verdict above byte-identical.
 * - Scanned paths are confined to `--serve-root` via realpath canonicalization
 *   on BOTH `/analyze` and `/jobs`: absolute paths, `..` sequences and
 *   non-string elements are rejected with 400 before any job is minted. The
 *   spawned worker re-validates every dispatched job against the same root
 *   (handed over as an escapeshellarg'd third argv token) — defence in depth.
 * - Request handling is crash-proof: an unexpected throw inside the
 *   application fails the single request with 500 and the daemon keeps
 *   serving (verified: /healthz stays up after a poisoned /analyze body).
 * - Every connection carries a per-client read deadline
 *   ({@see self::CLIENT_READ_TIMEOUT_SECONDS}, shell-007): a client that
 *   opens the socket and sends bytes but never completes its request is
 *   answered 408 Request Timeout once a single read goes silent past the
 *   deadline — checked in BOTH raw-read loops (header and body), so the
 *   serial accept loop is never frozen by one stalled client. The shell
 *   only ever bounds reads that follow traffic; this class completes the
 *   posture (once-S43) with a first-byte grace
 *   ({@see self::CLIENT_FIRST_BYTE_TIMEOUT_MS}): an accepted client
 *   that sends NOTHING is answered 408 after the 500 ms window, so a
 *   half-open slow-loris socket costs the queue at most that window and
 *   `GET /healthz` keeps answering while it stalls. Both windows are
 *   additionally CLAMPED to a total per-request deadline anchored at
 *   accept ({@see self::CLIENT_REQUEST_DEADLINE_SECONDS}, E-30 once-065):
 *   a client that dribbles one byte every few seconds keeps every
 *   individual read "fresh" and would hold the serial worker forever
 *   under window-only bounds — the total budget makes the hard
 *   guarantee: no accepted connection's read phase outlives the
 *   deadline, and the loop serves the next client once it fires.
 * - The listener's accept queue is bounded explicitly
 *   ({@see self::LISTEN_BACKLOG}, once-S43) instead of inheriting PHP's
 *   default backlog, and the server is a documented KEEP-SERIAL design
 *   (one connection at a time, no worker-per-connection): see the
 *   concurrency section of `docs/SERVER.md` for the decision, the
 *   known-serial limitation and the sizing guidance.
 * - The results directory (`/tmp/phpdup-results-<pid>`) is created 0700 at
 *   startup and never adopted from a foreign owner: a pre-existing
 *   directory of that name owned by another user refuses the whole
 *   `serve` startup with exit 1 (runtime posture) instead of silently
 *   writing job results into an attacker-visible tree. The shutdown
 *   handler sweeps the directory so results never outlive the process.
 *   The sweep runs in reverse at STARTUP too (once-S71): results
 *   directories owned by this uid whose owning process is provably dead
 *   are removed before the bind, so crashed and `kill -9` runs cannot
 *   strand pid directories in `/tmp` forever. Live, foreign-owner,
 *   symlinked and unparseable directories are never touched; with no
 *   liveness oracle available at all the sweep does nothing — it may
 *   miss cleanup, never misfire a deletion.
 * - Every serve claims `{results-dir}/serve.pid` under a non-blocking
 *   `flock(LOCK_EX)` at startup and holds it for its lifetime
 *   (once-S44, php-dup-finder-once-048): the kernel releases the lock on
 *   EVERY death path — clean exit, signal, `kill -9`, OOM — which makes
 *   the flock the pid-reuse-proof liveness oracle the startup sweep
 *   consults first ({@see pidFileDeathProof()}, the reuse point
 *   once-S97's stale-socket leg rides), with the raw pid vote as the
 *   fallback exactly as before. A pre-existing results directory whose
 *   claim is still held refuses startup (a live serve owns that name —
 *   no adoption race, no shared tree); an unclaimed one is adopted and
 *   re-armed. The claim is what "no stale lock" means for `serve`.
 * - Security posture of the default bind (once-S71, consequence named
 *   by once-S50, docs/SERVER.md "Security"): a tokenless serve is
 *   reachable by EVERY user on this machine — loopback confines the
 *   network, not the uid — and reach is read: the tokenless
 *   `GET /api/jobs` enumerates every retained job id, and each id
 *   feeds `/api/jobs/{id}/result` with the server's own privileges.
 *   Such a run prints an explicit SECURITY warning line at startup
 *   naming that consequence, the serve-root confinement, and the
 *   `--token` remedy. The
 *   posture itself is unchanged (documented-local): tokenless loopback
 *   stays the default, and authentication stays mandatory for any public
 *   bind (`--bind-public` refuses to start without `--token`).
 * - SIGINT/SIGTERM terminate cleanly (shell-016): the installed handler
 *   runs the same `cleanupWorker()` the shutdown function uses — reaping
 *   the spawned worker, unlinking the worker socket and sweeping the
 *   results directory — and then exits with code 130 (the 128+SIGINT
 *   convention, kept for both signals; the 0/1/2/3 normal-completion
 *   contract in docs/CLI.md is untouched). Queued signals are also
 *   dispatched at the TOP of every accept-loop iteration, so the 30 s
 *   accept timeout can never run past one. When ext-pcntl is unavailable
 *   no handlers are installed — a graceful no-op, the same posture as
 *   WorkerPool's serial fallback without pcntl_fork (the pre-existing
 *   orphan-on-Ctrl-C behaviour is what a pcntl-less build keeps). The
 *   worker likewise self-exits once its parent dies (reparent poll,
 *   {@see \Phpdup\Server\AnalysisWorker}), so even `kill -9` on the
 *   daemon cannot leave an orphan worker loop behind.
 * - Worker death paths are classified, not trusted (once-S44,
 *   php-dup-finder-once-048). The socket name embeds this daemon's pid,
 *   so a pre-existing file at the exact spawn path is either a stale
 *   leftover of a dead predecessor (pid reuse — the readiness poll would
 *   false-ready, the worker's bind would EADDRINUSE-fail: both legs are
 *   handled — the daemon probes it, proves no live listener, and reclaims
 *   it before the spawn) or an actual live listener sharing the name, in
 *   which case nothing is unlinked: the daemon runs in sync mode naming
 *   the collision, and the worker's own bind refuses to steal a path a
 *   live worker answers. Either way a worker never ends up serving an
 *   unlinked socket forever, and `kill -9` then restart cannot wedge.
 * - IPv6 binds are bracketed (once-S97, php-dup-finder-once-122 / XP-08):
 *   `--host ::1` builds the RFC 2732 authority `tcp://[::1]:<port>` —
 *   the unbracketed `tcp://::1:8080` was unparseable and killed a valid
 *   loopback boot at the bind leg — and the `listening on` line, the
 *   trusted Host authorities and `docs/SERVER.md` all speak that one
 *   bracketed spelling (`curl -g 'http://[::1]:8080/healthz'`).
 * - pcntl-absent degradations are startup facts, not debug chatter
 *   (once-S97, php-dup-finder-once-122 / OBS-09): a build without signal
 *   handling, and a raised `--serve-workers` quietly running serial, each
 *   print ONE notice at default verbosity before the bind — never
 *   verbosity-gated, never silent.
 * - Error bodies never map the filesystem (once-S97,
 *   php-dup-finder-once-122 / NET-11): 500/400 wire payloads carry the
 *   exception's sentence with absolute paths reduced to relative labels
 *   via {@see Application::redactMessagePaths()}; the un-redacted detail
 *   (class, message, file:line) rides `error_log` for the operator, and
 *   client-submitted path echoes (the 400 scan-path refusals) are the
 *   client's own words, not a leak.
 * - Worker-socket reclaim is observed, not predicted (once-S97): after
 *   the S44 stale-socket `@unlink` the path must actually be gone, and
 *   readiness accepts only a socket-type inode owned by this uid whose
 *   spawned child is still alive — a dead child or an uncleared foreign
 *   path ends the spawn attempt honestly in sync mode.
 * - A worker-less deployment refuses async jobs loudly (once-S73,
 *   php-dup-finder-once-088): no startup path that ends without a live
 *   worker ever runs a posted job's full pipeline inline on the serial
 *   request loop. Every worker-less `Application` is built with
 *   `refuseJobsWithoutWorker`, so `POST /jobs` answers 503 with
 *   {@see \Phpdup\Server\Application::asyncUnavailableError()} before a
 *   row is minted, and {@see self::asyncJobsRefusedNotice()} says the
 *   same at startup, once, next to the per-cause sync-mode line. The
 *   worker-probe decision itself is startup-once (spawn + bounded
 *   readiness poll in {@see self::spawnWorker()}): no request re-probes
 *   the socket to pick a mode.
 */
final class ServeCommand extends SymfonyCommand
{
    /**
     * Base name prefix of the per-process results directory shared with
     * the worker: `/tmp/phpdup-results-<pid>`. Named (once-S71) so the
     * path builder and the startup stale sweep speak one token.
     */
    public const RESULTS_DIR_PREFIX = 'phpdup-results-';

    /** Matches a results-directory base name, capturing its owning pid. */
    private const RESULTS_DIR_PATTERN = '/^' . self::RESULTS_DIR_PREFIX . '([0-9]+)$/';

    /** Allow-list of `METHOD<space>PATH-PATTERN` routes (paths matched by regex). */
    private const ROUTE_ALLOW_LIST = [
        'GET /healthz',
        'POST /analyze',
        'POST /jobs',
        'GET /jobs/[0-9a-f]+',
        'GET /api/jobs',
        'GET /api/jobs/[0-9a-f]+',
        'GET /api/jobs/[0-9a-f]+/result',
    ];

    /**
     * Exit code `phpdup serve` terminates with when killed by SIGINT or
     * SIGTERM (shell-016): the 128+signal convention for SIGINT (128+2),
     * kept as one number for both signals so the documented signal
     * posture speaks exactly one code. This is a signal-death code, not a
     * normal-completion one — the docs-truth 0/1/2/3 contract stands
     * untouched.
     */
    public const SIGNAL_EXIT_CODE = 130;

    /**
     * Env token handing the worker the daemon's own pid (shell-016): the
     * spawn goes through an `sh -c` wrapper, so the worker's direct
     * parent is the shell — reparenting alone cannot prove the DAEMON
     * died. The pid is neither wire nor argv (the pinned spawn string is
     * untouched); an env value the worker treats as advisory: manual
     * spawns run without it and keep reparent-only detection.
     */
    public const WORKER_PID_ENV = 'PHPDUP_SERVE_PID';

    /**
     * Name of the daemon-liveness pid file inside the results directory
     * (once-S44, php-dup-finder-once-048): content is the owning serve
     * pid, the file is held under a non-blocking `flock(LOCK_EX)` for the
     * daemon's whole lifetime, and the KERNEL releases that lock on every
     * death path — clean exit, signal, `kill -9`, OOM. It is therefore
     * the one liveness oracle that survives pid reuse, the hole a
     * `posix_kill(pid, 0)` verdict cannot see: a dead serve's pid slots
     * back into the live-looking address space while its flock is
     * provably free. Consumers: {@see pidFileDeathProof()} (the startup
     * sweep's stronger dead-proof — S71's sweep "sees" this file, plan
     * shared-resources row) and once-S97's predict+@unlink socket window
     * (its queue row names the reuse). PHP ≥ 7.4 marks every fd it opens
     * FD_CLOEXEC, so the `sh -c` worker exec closes this descriptor —
     * the spawn child can never outlive-hold the daemon's lock.
     */
    public const SERVE_PID_FILE = 'serve.pid';

    /**
     * Per-client read deadline in seconds (shell-007). The daemon serves
     * requests serially, so any single read that blocks forever blocks
     * every later client; this bounds it. The window restarts on every
     * chunk that arrives, so a slow-but-live client is never cut off —
     * only a silent one, and never past the total per-request deadline
     * {@see self::CLIENT_REQUEST_DEADLINE_SECONDS} (E-30), to which
     * every window this arms is clamped. `docs/SERVER.md` documents the
     * constant in the shell-S09 pass.
     */
    public const CLIENT_READ_TIMEOUT_SECONDS = 5;

    /**
     * First-byte grace in milliseconds (once-S43): how long an ACCEPTED
     * client may stay completely silent — not one byte of a request —
     * before it is answered 408 and the connection is released. The
     * shell-S04 window only restarts once bytes start flowing, so a
     * half-open slow-loris socket (netcat connected, nothing sent)
     * would otherwise hold the serial accept loop for the full
     * {@see self::CLIENT_READ_TIMEOUT_SECONDS} per stalled connection.
     * 500 ms is the immune posture: a stalling client can keep a queued
     * `GET /healthz` from being served for at most this window, which
     * keeps the probe's worst-case latency under the one-second
     * acceptance bound, while remaining far above a real client's
     * post-connect first byte. It applies to the FIRST byte only: once
     * any request byte arrives the shell-S04 deadline takes over, so a
     * slow-but-live client is still never cut off mid-request — within
     * the total-request budget ({@see self::CLIENT_REQUEST_DEADLINE_SECONDS},
     * E-30) both windows ride. `docs/SERVER.md` documents the posture
     * and its sizing guidance.
     */
    public const CLIENT_FIRST_BYTE_TIMEOUT_MS = 500;

    /**
     * Total per-request deadline in seconds (E-30, php-dup-finder-once-065):
     * the hard budget for ONE accepted connection's read phase, anchored
     * at the accept point and carried through BOTH raw-read loops in
     * {@see self::handleClient()}. The window bounds above restart on
     * every chunk, so a 1-byte-per-4s dribble keeps each read "fresh"
     * and — pre-E-30 — held a serial worker forever. With the total
     * deadline, every read window is clamped to the remaining budget
     * ({@see self::readBudgetMs()}, the one clock seam) and both loops
     * check the budget before arming, so the dribble is answered 408 no
     * later than this ceiling and no read can be armed past it. 15 s
     * sits above three full per-read windows: a client that stalls
     * inside one window still rides the shell-S04 grace, and the
     * worst-case starvation one accepted connection can impose on the
     * serial queue is this ceiling. `docs/SERVER.md` "Slow-loris
     * immunity" states the law for operators.
     */
    public const CLIENT_REQUEST_DEADLINE_SECONDS = 15;

    /**
     * Explicit `listen()` backlog for the server socket (once-S43):
     * connections that arrive while the serial loop is busy with one
     * client complete their handshake and queue here instead of being
     * refused. PHP's no-context default on this box measured 32
     * (`ss -ltn` Send-Q); the explicit 64 doubles the small-team
     * headroom and — the point of the constant — makes the queue
     * depth a decision, not an accident. `docs/SERVER.md` carries the
     * sizing guidance row.
     */
    public const LISTEN_BACKLOG = 64;

    /**
     * Write-side arm slice for the response cursor loop (sh-04, covers
     * shell-004): every armed timeout and every stream_select gate before
     * a write attempt lasts AT MOST this many seconds, so a response leg
     * can overrun its deadline by one already-started slice, never an
     * unbounded park. Mirrors the dispatch slice of
     * Application::writeFrameUnderDeadline() — that helper is private to
     * another class and the sh-04 lock roster keeps sharing it out of
     * scope, so this command carries the local mirror of the idiom.
     */
    private const WRITE_ARM_SLICE_SECONDS = 0.5;

    /** SIGINT/SIGKILL as raw POSIX numbers: reaping must not depend on ext-pcntl constants. */
    private const SIGNAL_INT = 2;
    private const SIGNAL_KILL = 9;

    /**
     * Bounded reap windows (shell-016): cleanupWorker used to block on
     * proc_close forever when the wrapper shell waited for a child that
     * never died. Int grace → KILL grace → the reap is total, and a
     * wedged worker can never wedge the daemon's shutdown with it.
     */
    private const REAP_GRACE_SECONDS = 1.0;

    /** Process resource for the background worker. */
    /** @var resource|null */
    private $workerProcess = null;

    /** Path to the worker Unix socket. */
    private string $workerSocket = '';

    /**
     * The pid of the process that OWNS this instance's cleanup contract
     * (once-S01, php-dup-finder-once-003): stamped at shutdown-handler
     * registration — the latest point that is unconditionally the daemon,
     * before any fork or spawn — and consulted by the {@see cleanupWorker()}
     * chokepoint. null means "never registered" (a unit test invoking the
     * cleanup legs directly, a startup that refused before the handler
     * existed): the classic same-process posture, allowed through.
     */
    private ?int $daemonPid = null;

    /**
     * Open handle for this daemon's {@see SERVE_PID_FILE} claim, held for
     * the process lifetime so the flock stays armed (null = no claim —
     * either none taken or this instance inherited the path's authority
     * from an earlier instance in the same process and holds no lock).
     *
     * @var resource|null
     */
    private $pidFileHandle = null;

    /** Private results directory prepared at startup ('' = refused or already swept). */
    private string $resultDir = '';

    /**
     * Test seam supplying the OWNER uid of a pre-existing results directory
     * (unit tests cannot chown without root). Null uses the real
     * `fileowner()` stat; a probe returning a foreign uid exercises the real
     * comparison and its refusal, and `false`/`null` exercises the
     * fail-closed unstatable arm. The verdict itself is never seam-fed.
     *
     * @var (callable(string): int|false|null)|null
     */
    public $ownerProbe = null;

    /**
     * Test seam supplying the OWNER uid of the worker-socket path at
     * readiness time (once-S97; unit tests cannot chown without root).
     * Null uses the real `fileowner()` stat; a probe returning a foreign
     * uid exercises the real comparison and its reject, and `false`
     * exercises the fail-closed unstatable arm. The socket-type check and
     * the liveness verdict themselves are never seam-fed.
     *
     * @var (callable(string): int|false|null)|null
     */
    public $workerSocketOwnerProbe = null;

    /**
     * Test seam for how {@see terminateOnSignal()} ends the process (unit
     * tests must never exit the phpunit runner). Null uses the real
     * `exit(SIGNAL_EXIT_CODE)`; a probe captures the code instead while
     * every cleanup step above it runs unseamed.
     *
     * @var (callable(int): void)|null
     */
    public $signalTerminator = null;

    /**
     * Test seam for the per-client read deadline in seconds (shell-007):
     * null uses {@see self::CLIENT_READ_TIMEOUT_SECONDS}; a probe lowers
     * the window so the stalled-stream unit pins stay hermetic (no
     * wall-clock waits beyond 2 s). Only the number is seamed — the
     * timed_out detection and the 408 path run unseamed.
     */
    public ?int $readTimeoutSeconds = null;

    /**
     * Test seam for the first-byte grace in milliseconds (once-S43):
     * null uses {@see self::CLIENT_FIRST_BYTE_TIMEOUT_MS}; a probe
     * raises or lowers the window so units can pin the silent-client
     * 408 arm (and its interaction with the shell-S04 deadline) without
     * wall-clock waits. Only the number is seamed — the silent-408 and
     * flow-then-upgrade paths run unseamed, mirroring how
     * {@see $readTimeoutSeconds} treats the read deadline.
     */
    public ?int $firstByteTimeoutMs = null;

    /**
     * Test seam for the total per-request deadline in seconds (E-30,
     * once-065): null uses {@see self::CLIENT_REQUEST_DEADLINE_SECONDS};
     * a probe lowers the whole-connection budget so the dribble and
     * clamp units pin the arms without a wall-clock wait beyond a few
     * seconds. Only the number is seamed — the clamp math
     * ({@see self::readBudgetMs()}), the budget checks and the 408
     * paths run unseamed, mirroring how {@see $readTimeoutSeconds}
     * treats the read window.
     */
    public ?int $requestDeadlineSeconds = null;

    /**
     * Test seam for the phar-detection in {@see spawnWorker()} (shell-S35):
     * null uses the real `Phar::running(false)` — which is always '' inside
     * a phpunit process started from the checkout, making the phar posture
     * otherwise untestable here. A probe string is used verbatim as the
     * running-phar path. Only the detection is seamed; the warning line and
     * the sync-mode fallthrough run unseamed, like the read-deadline seams
     * above treat their numbers.
     */
    public ?string $pharRunningOverride = null;

    /**
     * E-47 (once-160): true when this run's Application was handed a bearer
     * token (execute() sets it from the same `$token ?: null` value the
     * constructor receives). The unknown-path 404 then rides the single
     * bearer door inside {@see Application::handle()} on a header-only
     * request — the verdicts ahead of dispatch never read a body — so an
     * unauthenticated path probe reads 401, never a route-revealing 404.
     * The token COMPARISON lives only in Application; this flag is a
     * routing decision, never a second verdict. Direct-driven HTTP-layer
     * tests (handleClient through a socketpair) pin either posture.
     */
    public bool $bearerAuthRequired = false;

    /**
     * E-47 (once-162) seam (the {@see $ownerProbe} pattern): reads the
     * LOCAL name of the bound listening socket — null runs the real
     * {@see stream_socket_get_name()}; a test injects a mock to pin the
     * bound-address verdict deterministically without ever binding a
     * public interface.
     *
     * @var (callable(resource): string|false)|null
     */
    public $boundAddressResolver = null;

    /** Why the last {@see prepareResultsDir()} refused startup ('' = none). */
    private string $resultsDirRefusal = '';

    /**
     * True only for a `--mcp` deployment — the single extra
     * `POST /mcp` pair the HTTP allow-list accepts then (see
     * {@see self::isAllowedRoute()}).
     */
    private bool $mcpRouteAllowed = false;

    /** HTTP/1.1 reason phrases by status code. */
    private const HTTP_REASON = [
        200 => 'OK',
        201 => 'Created',
        202 => 'Accepted',
        400 => 'Bad Request',
        401 => 'Unauthorized',
        403 => 'Forbidden',
        404 => 'Not Found',
        408 => 'Request Timeout',
        411 => 'Length Required',
        413 => 'Payload Too Large',
        415 => 'Unsupported Media Type',
        431 => 'Request Header Fields Too Large',
        500 => 'Internal Server Error',
        // once-S73 (php-dup-finder-once-088): the worker-less deployment's
        // loud 503 refusal needs its reason phrase here, or the wire
        // would say 'Unknown'.
        503 => 'Service Unavailable',
    ];

    /**
     * Configure the `serve` command and its CLI options.
     */
    #[\Override]
    protected function configure(): void
    {
        $this->setName('serve')
            ->setDescription('Run phpdup as a minimal HTTP analysis server.')
            ->addOption('host', null, InputOption::VALUE_REQUIRED, 'Host to bind', '127.0.0.1')
            ->addOption('port', null, InputOption::VALUE_REQUIRED, 'TCP port to bind', '8080')
            ->addOption(
                'bind-public',
                null,
                InputOption::VALUE_NONE,
                'Allow binding to a non-loopback address (requires --token).'
            )
            ->addOption(
                'serve-root',
                null,
                InputOption::VALUE_REQUIRED,
                'Root directory to which scanning is confined (default: CWD).',
                getcwd() ?: '.'
            )
            ->addOption(
                'token',
                null,
                InputOption::VALUE_REQUIRED,
                'Bearer token required for all requests when set. Required when --bind-public is used.'
            )
            ->addOption(
                'serve-cache',
                null,
                InputOption::VALUE_NONE,
                'Let the synchronous /analyze pipeline reuse AST/cluster caches '
                    . '(off by default: without the cache, serve re-parses fresh on every request).'
            )
            ->addOption(
                'serve-workers',
                null,
                InputOption::VALUE_REQUIRED,
                'Worker count for the synchronous /analyze pipeline. Default 1 (serial) '
                    . 'prevents a per-request fork storm on many-core boxes; raise to opt '
                    . 'into parallel analysis (still capped by the WorkerPool ceiling). '
                    . '0 restores automatic CPU-count workers.',
                '1'
            )
            ->addOption(
                'mcp',
                null,
                InputOption::VALUE_NONE,
                'Arm the POST /mcp JSON-RPC 2.0 agent tool surface: '
                    . 'analyze/job_status passthroughs plus find_clones, '
                    . 'twins_of_directory, census_idiom and '
                    . 'reimplementations_of_helper over a bounded retained-report '
                    . 'index. Off by default (historic route table unchanged); '
                    . 'see docs/adr/0004-agent-tool-surface.md.'
            )
            ->addOption(
                'trusted-proxy',
                null,
                InputOption::VALUE_REQUIRED,
                'Comma-separated IP addresses of a fronting reverse proxy '
                    . '(e.g. a TLS-terminating nginx). Requests arriving from a '
                    . 'declared address may present X-Forwarded-Host: the '
                    . 'attested front joins the Host allow-list and an https '
                    . 'Origin naming a listed authority is admitted. Off by '
                    . 'default: forwarded headers are never read and the '
                    . 'Host/Origin refusals stand byte-for-byte. '
                    . 'See docs/SERVER.md, "Request trust".'
            );
    }

    /**
     * Validate server configuration before starting the socket.
     *
     * Returns null if valid; returns an error message string if invalid.
     * This is the testable portion of execute() — the socket/accept loop
     * lives in execute() itself so tests that only need to verify the
     * validation logic can call this method directly.
     *
     * `$serveWorkers` is the RAW `--serve-workers` string (defaulting to the
     * option's own default so 3-arg callers keep working): it is admitted
     * before any `(int)` cast, so a word or a negative can never silently
     * mean "auto" at startup.
     *
     * `$trustedProxy` is the RAW `--trusted-proxy` string (default '' —
     * the off posture keeps every 4-arg caller byte-compatible): parsed
     * at the door, before the first bind, exactly like the two guards
     * above (once-S164).
     *
     * `$port` is the RAW `--port` string (defaulting to the option's own
     * '8080' so every existing caller keeps working): admitted as digits
     * in 1..65535 BEFORE any `(int)` cast, so a word, a negative, a plain
     * 0 or an out-of-range number can never silently become an ephemeral
     * bind (shell-035 — the blind cast turned all of them into port 0,
     * and the startup line dutifully printed whatever the kernel picked).
     */
    public function validateConfig(
        bool $bindPublic,
        ?string $token,
        string $host,
        string $serveWorkers = '1',
        string $trustedProxy = '',
        string $port = '8080'
    ): ?string {
        if ($bindPublic && ($token === null || $token === '')) {
            return '--bind-public requires --token to be set (no authentication is enforced by default).';
        }

        if (!$bindPublic && !$this->isLoopback($host)) {
            return "refusing to bind to non-loopback host '{$host}' without --bind-public.";
        }

        // shell-035: --port is admitted as the RAW string the operator
        // typed, mirroring the --serve-workers posture below. The old
        // blind `(int)` cast turned `--port banana`, `--port -1` and a
        // plain `--port 0` into 0 — a kernel-chosen ephemeral bind nobody
        // asked for, announced after the fact as if it were the plan —
        // while `--port 65536` died at the socket under a generic bind
        // error that never named the typo. Digits only, and inside TCP
        // range: 0 is refused (no bless-0/ephemeral posture at this door);
        // every refusal echoes the typed value. Leading zeros are digits
        // ('012' names 12) — the same leniency the workers gate allows.
        if (!ctype_digit($port) || (int)$port < 1 || (int)$port > 65535) {
            return "--port must be an integer in 1..65535 (got '{$port}'; 0 selects an ephemeral port and is refused).";
        }

        // shell-032 r1 LOW-2: --serve-workers is validated as the RAW string
        // the operator typed. A blind `(int)` cast turned `--serve-workers
        // banana` (and any negative) into 0 — the documented "auto" posture,
        // i.e. the per-request fork storm this flag's default exists to
        // prevent, chosen by a typo. Digits only (0 = auto is legitimate);
        // everything else refuses startup with the value echoed back.
        if (!ctype_digit($serveWorkers)) {
            return "--serve-workers must be a non-negative integer (got '{$serveWorkers}'; 0 restores automatic CPU-count workers).";
        }

        // once-S164 (NET-02): --trusted-proxy is parsed at the door, not
        // validated per request — a typo'd proxy address must refuse
        // STARTUP loudly (raw value echoed, shell-032 voice) rather than
        // silently arm trust for the wrong host or silently never arm it.
        // IP literals only (v4/v6, brackets tolerated); '' is the OFF
        // posture, never an error.
        if (self::parseTrustedProxies($trustedProxy) === null) {
            return "--trusted-proxy must be a comma-separated list of proxy IP addresses "
                . "(got '{$trustedProxy}'; e.g. 127.0.0.1 or 10.0.0.5,fd00::2).";
        }

        return null;
    }

    /**
     * Parse the raw `--trusted-proxy` string into a deduplicated list of
     * normalized IP literals (once-S164), sharing the socket-layer
     * spelling with {@see \Phpdup\Server\Application::normalizeAddress()}
     * so the startup parse, the stored list and the per-connection peer
     * comparison all speak one address form. The empty (default) string
     * is the documented OFF posture and yields the empty list; ANY
     * malformed element refuses the whole value (null) — a half-parsed
     * trust list is the exact "silently wrong security knob" the
     * shell-032 `--serve-workers` gate exists to forbid.
     *
     * @return list<string>|null null when malformed
     */
    public static function parseTrustedProxies(string $raw): ?array
    {
        if (trim($raw) === '') {
            return [];
        }

        $addresses = [];
        foreach (explode(',', $raw) as $entry) {
            $address = \Phpdup\Server\Application::normalizeAddress($entry);
            if ($address === '' || filter_var($address, FILTER_VALIDATE_IP) === false) {
                return null;
            }
            $addresses[$address] = true;
        }

        return array_keys($addresses);
    }

    /**
     * Run the accept loop until the server socket is closed.
     */
    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $host = (string)$input->getOption('host');
        // shell-035: the RAW --port string rides the pre-bind gate; the
        // cast below is only reached for validated in-range digits.
        $portRaw = (string)$input->getOption('port');
        $bindPublic = (bool)$input->getOption('bind-public');
        $serveRoot = (string)$input->getOption('serve-root');
        $token = $input->getOption('token');
        // shell-032: the sync-mode cache + worker posture becomes operator-
        // selectable instead of hard-coded. --serve-cache defaults OFF (the
        // historic no-cache serve behaviour); --serve-workers defaults to 1
        // (serial) so a many-core box no longer forks detectCpuCount()
        // children to answer one small /analyze. Both only ever affect the
        // synchronous /analyze (and worker-less /jobs) pipeline; the async
        // background worker keeps its own per-job parallelism.
        $useCache = (bool)$input->getOption('serve-cache');
        $serveWorkersRaw = (string)$input->getOption('serve-workers');
        // The agent tool surface is opt-in; off by default the
        // route table stays byte-identical to the historic server.
        $mcpTools = (bool)$input->getOption('mcp');
        $this->mcpRouteAllowed = $mcpTools;
        // once-S164 (NET-02): reverse-proxy trust is opt-in too; the raw
        // string rides validateConfig before anything else, and the
        // parsed list is finalised only once the value is known good.
        $trustedProxyRaw = (string)$input->getOption('trusted-proxy');

        $error = $this->validateConfig($bindPublic, $token, $host, $serveWorkersRaw, $trustedProxyRaw, $portRaw);
        if ($error !== null) {
            // shell-S09 (php-dup-finder-shell-038): the refusal sentences echo
            // the typed argv values back — escape at the sink (S35 keeps the
            // raw string for the logic; the display never mints markup).
            $output->writeln("<error>phpdup serve: " . OutputFormatter::escape($error) . "</error>");
            return 1;
        }
        // Only validated digits reach the cast: '0' means auto, '1'+ explicit;
        // a word or negative refused startup above (r1 LOW-2).
        $serveWorkers = (int)$serveWorkersRaw;
        // Only validated in-range digits reach this cast: 'banana', '-1',
        // '0', '12abc', '65536' and '70000' all refused startup above, each
        // echoing the typed value (shell-035).
        $port = (int)$portRaw;

        // E-47 (once-160): mirror the bearer posture handed to Application
        // below (`$token ?: null` — the empty string is "no token", the
        // same reading validateConfig and the exposure notices use) so
        // the HTTP-layer route decision can send unknown paths through
        // that one door before anything answers 404.
        $this->bearerAuthRequired = ($token ?: null) !== null;

        // Prepare the private results directory before the worker can spawn
        // or any bind happens: a foreign-owned path of the same name is a
        // hard startup refusal (exit 1, runtime posture) — never a silent
        // adoption that would expose job results to another user.
        $prepared = $this->prepareResultsDir();
        if ($prepared === null) {
            $output->writeln('<error>phpdup serve: ' . OutputFormatter::escape($this->resultsDirRefusal) . '</error>');
            return 1;
        }
        $this->resultDir = $prepared;

        // once-S71 (once-085): /tmp hygiene and exposure honesty, both
        // before anything can answer a request. Stale results directories
        // left by dead serve runs are swept here — without this step the
        // pid-named directories accumulated across restarts forever, a
        // silent on-disk growth the bounded-memory docs never spoke of.
        $staleSwept = $this->sweepStaleResultsDirs();
        if ($staleSwept > 0) {
            $word = $staleSwept === 1 ? 'directory' : 'directories';
            $output->writeln("<comment>phpdup serve:</comment> swept {$staleSwept} stale results {$word}");
        }

        // The loopback default carries the tokenless posture; "local" has
        // always meant every user on this machine, and silence about it
        // was the finding. Say so loudly once, then serve as documented.
        // once-S49 (once-116): an empty --serve-root is a second exposure
        // and gets named even behind --token — the notice keys on posture.
        $notice = self::tokenlessExposureNotice($token, $serveRoot);
        if ($notice !== '') {
            // shell-S09: the notice embeds the argv --serve-root path bytes.
            $output->writeln("<comment>phpdup serve:</comment> " . OutputFormatter::escape($notice));
        }

        // once-161 (E-47): the public bind's token mandate is a presence
        // rule, not a strength rule — a short bearer token on a
        // network-reachable socket is a guess-rate problem wearing an
        // authentication story. Name the weakness and the remedy loudly,
        // in the same pre-bind SECURITY family as the exposure notice
        // above (same voice, same default verbosity, once).
        $weakNotice = self::weakPublicTokenNotice($token, $bindPublic);
        if ($weakNotice !== '') {
            // shell-S09 doctrine: the notice embeds only the token LENGTH,
            // never the token bytes; escape still rides the sink.
            $output->writeln('<comment>phpdup serve:</comment> ' . OutputFormatter::escape($weakNotice));
        }

        // Register shutdown handler to clean up worker process, socket and
        // results directory. Registered before the spawn so every early
        // return path (bind failure, …) still sweeps what we created.
        //
        // once-S01 (php-dup-finder-once-003): the stamping line is part of
        // this registration, not decoration. fork() copies the registered
        // shutdown-handler list into the child exactly like it copies the
        // signal dispositions once-S45 sheds — and WorkerPool's child branch
        // ends on exit(0)/exit(1), which RUNS every inherited handler inside
        // the child. The daemon pid captured here (the last point that is
        // unconditionally this process) is what the cleanupWorker()
        // chokepoint compares against so a transient pool child's exit is
        // inert against daemon-owned state.
        $this->daemonPid = getmypid();
        register_shutdown_function(function (): void {
            $this->cleanupWorker();
        });

        // shell-016: signal handlers ride the same cleanup as the shutdown
        // function. Installed before the spawn so even a Ctrl-C during the
        // worker-socket wait reaps what exists and exits 130 — the old code
        // registered cleanup only as a shutdown function, which a
        // default-disposition signal death skips, orphaning the worker.
        // once-S97 (once-122 / OBS-09): the two pcntl-absent degradations
        // — no signal handling, and a raised --serve-workers quietly
        // running serial — are startup facts, printed at DEFAULT
        // verbosity, never verbosity-gated and never silent. The signal
        // verdict is the predicate the install guard turns on, spoken
        // from the other door.
        $this->installSignalHandlers();
        if (!self::signalHandlingAvailable()) {
            $output->writeln('<comment>phpdup serve:</comment> ' . self::signalHandlersAbsentNotice());
        }
        if ($serveWorkers !== 1 && !WorkerPool::isAvailable()) {
            $output->writeln('<comment>phpdup serve:</comment> ' . self::serialFallbackNotice($serveWorkers));
        }

        // E-47 (once-162): THE BIND MOVED AHEAD OF THE TRUST VERDICT AND
        // THE WORKER SPAWN. The loopback/public posture is now decided
        // from the address the listener actually owns ({@see
        // self::trustGateFor()} below), and that name exists only once
        // bind() has answered. A failed bind still dies at the same
        // exit-1 refusal — now before a worker could be spawned into a
        // startup that can never serve; the success-path startup lines
        // (spawn/MCP/proxy notices, then `listening on`) keep their
        // historic order byte-for-byte.
        $address = self::bindAddress($host, $port);

        $errno = 0;
        $errstr = '';
        // once-S43: explicit listen() backlog via the socket context — the
        // queue that absorbs fresh connections while the serial loop is
        // busy with one client. Passing it makes the depth a documented
        // decision (self::LISTEN_BACKLOG) instead of PHP's ambient default;
        // posture + sizing live in docs/SERVER.md.
        $serverContext = stream_context_create(['socket' => ['backlog' => self::LISTEN_BACKLOG]]);
        $server = @stream_socket_server(
            $address,
            $errno,
            $errstr,
            STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
            $serverContext
        );
        if ($server === false) {
            // shell-S09 (php-dup-finder-shell-038): $errstr echoes the
            // --host/--port argv bytes on getaddrinfo failure (proven:
            // 'php_network_getaddresses: getaddrinfo for <host> failed')
            // — untrusted markup escapes here, so it rides the escape.
            $output->writeln("<error>phpdup: bind failed: " . OutputFormatter::escape($errstr) . "</error>");
            return 1;
        }

        // once-046: a loopback bind carries the request-trust gate — the
        // daemon answers ONLY its own bound authorities, so a DNS-rebound
        // Host (evil.test resolving to 127.0.0.1) and cross-site Origin
        // never reach a route, and POSTs are application/json-only. A
        // public bind always mandates --token (validateConfig above): the
        // bearer header is exactly the custom shape browsers cannot forge,
        // so the gate stays unenforced there rather than guessing which
        // Host names a reverse proxy in front of it presents. once-162
        // grounds WHICH BIND THAT IS in the socket: the bound name below
        // decides alongside the configured string, never underneath it.
        $trusted = $this->boundTrustVerdict($server, $host, $port);

        // once-S164 (NET-02): --trusted-proxy extends the gate above to a
        // named TLS-terminating proxy on a LOOPBACK bind — the forwarded
        // attestation leg only ever runs while the gate is enforced, so
        // the parsed list joins the Application only here; a public bind
        // keeps the whole gate unenforced and the flag inert (the startup
        // notice says so rather than letting the operator believe it).
        // parseTrustedProxies already refused any malformed value at
        // validateConfig above, so this leg only ever sees '' (off) or a
        // clean IP list (parse-don't-validate).
        $trustedProxies = self::parseTrustedProxies($trustedProxyRaw) ?? [];

        // Spawn background worker for async job processing. The serve root is
        // handed to the worker as a spawn argument so it can independently
        // re-validate dispatched job paths (defence in depth). From a phar
        // build the spawn is refused up front (shell-S35): the worker cannot
        // be exec'd from inside a phar. Whichever leg ends the attempt, the
        // resulting Application refuses POST /jobs loudly (once-S73,
        // php-dup-finder-once-088) — the full pipeline is never run inline
        // on the serial request loop; POST /analyze stays synchronous by
        // design. The startup notice below says exactly that, once.
        $workerPid = $this->spawnWorker($output, $serveRoot);
        if ($workerPid === null) {
            $output->writeln('<info>phpdup serve</info> running in sync mode (no worker)');
            $output->writeln('<comment>phpdup serve:</comment> ' . self::asyncJobsRefusedNotice());
            $app = new Application(
                new \Phpdup\Server\JobQueue(),
                $serveRoot !== '' ? $serveRoot : null,
                $token ?: null,
                null,
                null,
                $useCache,
                $serveWorkers,
                $trusted,
                true,
                $mcpTools,
                $trustedProxies
            );
        } else {
            $output->writeln("<info>phpdup serve</info> worker spawned (pid {$workerPid})");
            $app = new Application(
                new \Phpdup\Server\JobQueue(),
                $serveRoot !== '' ? $serveRoot : null,
                $token ?: null,
                $this->workerSocket,
                $this->resultDir,
                $useCache,
                $serveWorkers,
                $trusted,
                false,
                $mcpTools,
                $trustedProxies
            );
        }

        if ($mcpTools) {
            $output->writeln('<comment>phpdup serve:</comment> MCP tool surface enabled — POST /mcp '
                . '(analyze, job_status, find_clones, twins_of_directory, census_idiom, '
                . 'reimplementations_of_helper); report projections are retained in-process '
                . '(bounded: ' . \Phpdup\Server\ReportIndex::MAX_INDEXED_JOBS . ' jobs, 1h TTL).');
        }

        if ($trustedProxies !== []) {
            $output->writeln('<comment>phpdup serve:</comment> '
                . self::trustedProxyNotice($trustedProxies, $trusted !== []));
        }

        // once-162: the listener already exists (the bind leg moved ahead
        // of the verdict above); this is the historic `listening on` line,
        // still the last startup sentence before the accept loop.
        $output->writeln("<info>phpdup serve</info> listening on " . OutputFormatter::escape($address));

        // Accept until the underlying socket goes away (the loop condition
        // really can become false during iteration, which also keeps
        // phpstan honest). Termination by SIGINT/SIGTERM does not run
        // through here at all: the installed handler cleans up and exits
        // 130 (shell-016).
        while (is_resource($server)) {
            // shell-016: dispatch queued signals at the TOP of every
            // iteration — the 30 s accept-timeout `continue` below cannot
            // run past a signal any more (the old code dispatched only at
            // the loop tail, after serving, which the timeout path skipped
            // outright). Async delivery via pcntl_async_signals() set by
            // installSignalHandlers() makes this the belt, not the only
            // path: even where async signals are unavailable, the next
            // wake-up actions the signal.
            if (function_exists('pcntl_signal_dispatch')) {
                pcntl_signal_dispatch();
            }
            $client = @stream_socket_accept($server, 30);
            if ($client === false) {
                continue;
            }
            try {
                $this->handleClient($client, $app);
            } catch (\Throwable) {
                // Belt-and-braces around the transport layer itself: even a
                // failure while reading/writing this connection is contained,
                // the socket is closed and the loop accepts the next client.
            } finally {
                @fclose($client);
            }
        }
        return 0;
    }

    /**
     * Read one HTTP request from the client, dispatch it to the
     * Application, and write the response.
     *
     * @param resource $client An open stream from {@see stream_socket_accept()}.
     */
    private function handleClient($client, Application $app): void
    {
        // once-S43 + shell-007, one two-tier read bound per connection:
        // while NO byte has arrived the socket rides the short first-byte
        // deadline — an accepted-but-silent slow-loris client (netcat with
        // the connection half-open) is released with 408 after the 500 ms
        // first-byte grace, so it can never hold the serial accept loop
        // past the /healthz probe budget. The first byte that does arrive
        // hands the connection to the shell-S04 read deadline below: it
        // restarts on every chunk, so a slow-but-live client is never cut
        // off mid-request WITHOUT cause.
        // E-30 (once-065) completes the lattice: the restart-on-chunk law
        // alone let a 1-byte-per-4s dribble hold a worker FOREVER (every
        // read was "fresh"), so the two windows above are now clamped to
        // a TOTAL per-request deadline anchored at accept. The deadline
        // is computed exactly once — the first line of the accepted
        // connection's service — and every read below arms through the
        // single readBudgetMs() clock seam, so no window can reach past
        // the deadline and the budget check answers the live-but-slow
        // client no single window ever catches.
        $deadline = microtime(true) + ($this->requestDeadlineSeconds ?? self::CLIENT_REQUEST_DEADLINE_SECONDS);
        $firstByteGraceMs = $this->firstByteTimeoutMs ?? self::CLIENT_FIRST_BYTE_TIMEOUT_MS;
        $readWindowMs = ($this->readTimeoutSeconds ?? self::CLIENT_READ_TIMEOUT_SECONDS) * 1000;

        $budgetMs = self::readBudgetMs($deadline, $firstByteGraceMs);
        if ($budgetMs === null) {
            // Only reachable under an absurdly small seamed budget: the
            // total expired before the first arm. Same 408 road as every
            // other deadline release.
            $this->writeStatus($client, 408, 'Request Timeout');
            return;
        }
        stream_set_timeout($client, intdiv($budgetMs, 1000), $budgetMs % 1000 * 1000);

        $raw = '';
        // Read until end of headers, but cap headers to keep a single
        // misbehaving client from exhausting memory.
        $headerCap = 64 * 1024;
        $windowMs = $firstByteGraceMs;
        while (!feof($client)) {
            // E-30: re-arm before EVERY read — the per-read window
            // clamped to the remaining total budget; null once the
            // whole-connection deadline is gone (the dribble arm).
            $budgetMs = self::readBudgetMs($deadline, $windowMs);
            if ($budgetMs === null) {
                $this->writeStatus($client, 408, 'Request Timeout');
                return;
            }
            stream_set_timeout($client, intdiv($budgetMs, 1000), $budgetMs % 1000 * 1000);
            $chunk = @fread($client, 4096);
            if ($chunk === false || $chunk === '') {
                if (self::readTimedOut($client)) {
                    $this->writeStatus($client, 408, 'Request Timeout');
                    return;
                }
                break;
            }
            if ($raw === '') {
                // shell-007: the connection is live — from here the full
                // per-client read window governs every later read
                // (including the body loop below), still clamped to the
                // E-30 total budget.
                $windowMs = $readWindowMs;
            }
            $raw .= $chunk;
            if (strlen($raw) > $headerCap) {
                $this->writeStatus($client, 431, 'Request Header Fields Too Large');
                return;
            }
            // shell-047: the separator is CRLF CRLF or the lenient bare-LF
            // pair — whichever arrives first ends the header section.
            if (self::headerEnd($raw) !== null) {
                break;
            }
        }

        // shell-047: parse against the CR-stripped header block, so the
        // request line and every anchored header match see clean LF-
        // separated lines regardless of the client's line-ending mix. CR
        // carries no header content — dropping it is loss-free — and the
        // body bytes stay untouched after the separator.
        $end = self::headerEnd($raw);
        $headerBlock = str_replace("\r", '', $end === null ? $raw : substr($raw, 0, $end[0]));

        if (preg_match('#^([A-Z]+) ([^ ]+) HTTP/1\.[01](?:\n|$)#', $headerBlock, $m) !== 1) {
            $this->writeStatus($client, 400, 'Bad Request');
            return;
        }
        $method = $m[1];
        $path   = $m[2];

        // once-160 (E-47): the route 404 that used to answer HERE — before
        // the Host gate and before the daemon's one bearer door — made the
        // socket a free path-probing oracle. The verdict now sits BELOW
        // the trust gate (after its block), and behind a bearer token it
        // rides that token's single door inside Application first.

        // shell-047: this parser never decodes chunked bodies. Presence of
        // the framing header (anchored exact name — an `X-Transfer-
        // Encoding:` decoy passes) refuses the request where it belongs,
        // before a single body byte is awaited.
        if (preg_match('/^Transfer-Encoding:/mi', $headerBlock) === 1) {
            $this->writeStatus(
                $client,
                400,
                'Bad Request',
                '{"error":"Transfer-Encoding is not supported; send Content-Length"}'
            );
            return;
        }

        // shell-033: the size gate is fed only by anchored, exact-name
        // Content-Length occurrences. Repeats that agree act as one field
        // (RFC 7230 3.3.3); conflicting values are a request the daemon
        // refuses rather than a race between two readers' duplicate policy.
        // shell-024 extends that refusal law to SHAPE: a negative, non-
        // numeric, or obs-folded occurrence answers 400 beside the
        // conflict, never the old silent demotion to "no Content-Length"
        // that let a lying header size the body read by guesswork.
        $lengths = self::contentLengths($headerBlock);
        if ($lengths === null) {
            $this->writeStatus(
                $client,
                400,
                'Bad Request',
                '{"error":"invalid Content-Length"}'
            );
            return;
        }
        if (count(array_unique($lengths)) > 1) {
            $this->writeStatus(
                $client,
                400,
                'Bad Request',
                '{"error":"conflicting Content-Length headers"}'
            );
            return;
        }
        $expected = $lengths === [] ? null : $lengths[0];

        // shell-030 (sh-28): no framing arrived at all for a method that
        // can carry a payload — no Transfer-Encoding (refused above), no
        // Content-Length (this guard). The daemon cannot bound a body it
        // was never told the size of, so the request is refused HERE:
        // before the pre-buffered tail below is handed anywhere, and
        // before the trust gate or the application see a byte of it.
        // Pre-step, a `POST /jobs` whose JSON rode the first read was
        // absorbed and ACCEPTED (202 + job id) on unframed bytes, and a
        // request whose tail had not arrived yet dispatched as an
        // accidental empty body. RFC 9110 15.5.12 reserves 411 for this
        // exact verdict. The method gate is shell-031's — fail-CLOSED, so
        // an unrecognised verb keeps the requirement — and body-less
        // GET/HEAD/OPTIONS/DELETE are still answered from the header
        // section alone, untouched.
        if ($expected === null && self::methodCarriesBody($method)) {
            $this->writeStatus(
                $client,
                411,
                self::HTTP_REASON[411],
                '{"error":"Content-Length is required"}'
            );
            return;
        }

        // shell-032 (sh-30): duplicate Host authorities refuse as a pair,
        // never adjudicated by last-wins. extractHeaders() overwrites
        // earlier occurrences, so `Host: evil.test` + `Host: 127.0.0.1`
        // used to hand the once-046 allow-list verdict whichever value
        // arrived LAST — the DNS-rebinding request sailing through on
        // the authority that happens to trail while any upstream reader
        // of the same wire saw the other. RFC 9110 7.3 lets a recipient
        // answer a message carrying a non-repeatable field more than
        // once with 400; for Host this daemon does, HERE — before
        // extraction, before the trust verdict, and before the bind
        // posture (enforced or public) can make the duplicate someone
        // else's problem. The anchored scan counts `Host:` lines that
        // arrive as obs-fold continuations: extractHeaders() trims the
        // field name before keying, so the folded pair IS a second
        // field under this daemon's own reader. Agreeing repeats act as
        // one field (the shell-033 Content-Length posture) and a lone
        // field — benign folds included — keeps today's verdict whole.
        $hosts = self::hostValues($headerBlock);
        if (count(array_unique($hosts)) > 1) {
            $this->writeStatus(
                $client,
                400,
                'Bad Request',
                '{"error":"conflicting Host headers"}'
            );
            return;
        }

        // Extract request headers into a lowercase-keyed array for
        // case-insensitive lookup (required for Authorization) — done on
        // the header section alone, before any body byte is awaited.
        $headers = $this->extractHeaders($headerBlock);

        // once-S164 (NET-02): the TCP peer name the proxy attestation is
        // matched against, read from the accepted socket itself — the one
        // identity a client cannot forge on the wire (headers are the
        // forgeable layer by definition). A peer the socket cannot name
        // stays null, and a null peer simply cannot match the list: the
        // gate then speaks its no-flag verdict for this request.
        $peerName = @stream_socket_get_name($client, true);
        $peerAddress = $peerName === false ? null : $peerName;

        // once-046: the request-trust verdict runs PRE-BODY here — a DNS-
        // rebound or cross-site POST is refused without buffering a byte
        // of its (potentially 16 MiB) payload — using the exact same
        // shared verdict Application::handle() re-runs, so an embedded
        // host that never passes through this HTTP layer keeps the gate.
        // extractHeaders keys every field by its exact lowercased name —
        // an `X-Host:`/`X-Origin:` decoy rides a different key and never
        // stands in for the real authority line (same anchoring law
        // contentLengths() enforces for Content-Length).
        $trust = Application::requestTrustViolation(
            $app->trustedAuthorities(),
            $method,
            $headers,
            $app->trustedProxies(),
            $peerAddress
        );
        if ($trust !== null) {
            $this->writeStatus(
                $client,
                $trust['status'],
                self::HTTP_REASON[$trust['status']] ?? 'Unknown',
                '{"error":"' . $trust['error'] . '"}'
            );
            return;
        }

        // once-160 (E-47): the route verdict, now BELOW the trust gate.
        // A hostile Host on an unknown path answered 404 here pre-step —
        // an unauthenticated route-existence oracle riding the one door
        // that is supposed to decide everything before any answer is.
        // Post-step: the trust verdict above has already refused (400
        // class) every request the bind does not own; a bearer-token
        // daemon routes the unknown path through $app->handle() with a
        // HEADER-ONLY request (the verdicts inside route() ahead of
        // dispatch never read the body, so this awaits zero body bytes —
        // the 411 framing law and the sh-29 no-wait posture stay whole),
        // and the single bearer door there answers 401 before any 404
        // may reveal the route. Tokenless, the gate verdict above IS the
        // trust story and the bare 404 keeps its historic shape for
        // callers already presenting a bound Host.
        if (!$this->isAllowedRoute($method, $path)) {
            if ($this->bearerAuthRequired) {
                $this->writeResponse($client, $this->respond(
                    fn(): array => $app->handle($method, $path, '', $headers, $peerAddress)
                ));
                return;
            }
            $this->writeStatus($client, 404, 'Not Found');
            return;
        }

        $body = $end === null ? '' : substr($raw, $end[0] + $end[1]);
        // Read the claimed body, still capped by MAX_BODY_BYTES at the
        // stream level so a lying header can never buffer unbounded.
        // shell-031 (sh-29): the wait arms ONLY for methods that can
        // carry a body. A body-less verb's announced Content-Length is
        // framing about bytes that are never coming — honouring it sat
        // `GET /healthz` with `Content-Length: 999999` in the read
        // window until the deadline answered 408. The field is
        // discarded for those methods: no read wait, no size gate (a
        // payload that cannot exist is never oversize), and the
        // request is answered from the header section alone, promptly.
        // Every refusal that precedes this point — invalid/conflicting
        // Content-Length shapes, the 411 missing-length verdict,
        // Transfer-Encoding, route 404, the trust verdict — is untouched:
        // they all fire BEFORE the arming.
        if ($expected !== null && self::methodCarriesBody($method)) {
            if ($expected < 0 || $expected > Application::MAX_BODY_BYTES) {
                $this->writeStatus($client, 413, 'Payload Too Large');
                return;
            }
            while (strlen($body) < $expected && !feof($client)) {
                // E-30: same clock seam as the header loop — a body
                // dribble that keeps every window fresh still ends at
                // the total deadline, never at "one more chunk".
                $budgetMs = self::readBudgetMs($deadline, $readWindowMs);
                if ($budgetMs === null) {
                    $this->writeStatus($client, 408, 'Request Timeout');
                    return;
                }
                stream_set_timeout($client, intdiv($budgetMs, 1000), $budgetMs % 1000 * 1000);
                $chunk = @fread($client, 4096);
                if ($chunk === false || $chunk === '') {
                    if (self::readTimedOut($client)) {
                        $this->writeStatus($client, 408, 'Request Timeout');
                        return;
                    }
                    break;
                }
                $body .= $chunk;
                if (strlen($body) > Application::MAX_BODY_BYTES) {
                    $this->writeStatus($client, 413, 'Payload Too Large');
                    return;
                }
            }
            // Trim any trailing bytes past Content-Length so we do not
            // hand the application a body longer than the client claimed.
            if (strlen($body) > $expected) {
                $body = substr($body, 0, $expected);
            }
        }

        // respond() is crash-proof by contract (see its docblock): a throw
        // inside the application fails this request with 500 only.
        $this->writeResponse($client, $this->respond(
            fn(): array => $app->handle($method, $path, $body, $headers, $peerAddress)
        ));
    }

    /**
     * Serialize one Application response onto the client socket — the
     * single wire shape (status line, response headers, Content-Length,
     * `Connection: close`, body). Shared by the dispatched-request road
     * and the once-160 header-only unknown-path ride through the bearer
     * door, so the two can never drift apart in framing.
     *
     * @param resource $client
     * @param array{status: int, headers: array<string, string>, body: string} $response
     */
    private function writeResponse($client, array $response): void
    {
        $reason = self::HTTP_REASON[$response['status']] ?? 'Unknown';
        $payload  = "HTTP/1.1 {$response['status']} {$reason}\r\n";
        foreach ($response['headers'] as $h => $v) {
            $payload .= "{$h}: {$v}\r\n";
        }
        $payload .= 'Content-Length: ' . strlen($response['body']) . "\r\n";
        $payload .= "Connection: close\r\n\r\n";
        $payload .= $response['body'];
        $this->writeUnderDeadline($client, $payload);
    }

    /**
     * Run one request handler crash-proof.
     *
     * Never throws: whatever the handler raises is converted into a 500
     * response so a single poisoned request can never take the daemon down.
     *
     * @param callable():array{status:int, headers: array<string,string>, body: string} $handler
     * @return array{status:int, headers: array<string,string>, body: string}
     */
    private function respond(callable $handler): array
    {
        try {
            return $handler();
        } catch (\Throwable $e) {
            return [
                'status'  => 500,
                'headers' => ['Content-Type' => 'application/json'],
                'body'    => $this->safeErrorBody($e),
            ];
        }
    }

    /**
     * Encode a Throwable into a JSON error body that can never fail to
     * encode (invalid UTF-8 in exception messages is substituted).
     *
     * once-S97 (php-dup-finder-once-122 / NET-11, the same seam docs/S39
     * draws elsewhere): the wire body keeps the exception's own sentence
     * with ABSOLUTE PATHS reduced to relative labels — a raw `/home/…`
     * or `/tmp/…` in a 500 body maps the server's filesystem to any
     * client. The un-redacted detail (class, message, file:line) rides
     * `error_log`, the operator channel: `serve` has no configured
     * debug-logger path, so that channel is exactly where the full
     * diagnostic belongs and the socket never carries it.
     */
    private function safeErrorBody(\Throwable $e): string
    {
        error_log('phpdup serve: request failure: ' . get_class($e) . ': ' . $e->getMessage()
            . ' in ' . $e->getFile() . ':' . $e->getLine());

        try {
            // sh-34 (routed from a raw native encode): the venue's RECORD voice
            // forces exactly this body's documented doctrine — the hand-roll's
            // INVALID_UTF8_SUBSTITUTE, plus the THROW flag it lacked. Clean
            // bodies serialize byte-for-byte as before; the daemon's never-
            // throws contract keeps its static fallback for the values no
            // substitution can save (unreachable for this scalar shape, kept
            // honest by contract, not by luck).
            return Json::encode(['error' => 'internal server error: ' . Application::redactMessagePaths($e->getMessage())]);
        } catch (\JsonException) {
            return '{"error":"internal server error"}';
        }
    }

    /**
     * Return true when `$host` is a loopback address (IPv4 or IPv6).
     */
    private function isLoopback(string $host): bool
    {
        if ($host === 'localhost' || $host === '127.0.0.1' || $host === '::1') {
            return true;
        }
        // Any 127.x.x.x is loopback for IPv4.
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return str_starts_with($host, '127.');
        }
        return false;
    }

    /**
     * The once-162 gate, composed fail-closed from BOTH bind readings: the
     * configured `--host` string and the name the bound socket actually
     * reports ({@see stream_socket_get_name()} in LOCAL posture, reduced
     * to a bare address by the shared {@see Application::normalizeAddress()}
     * venue). execute() runs this leg with the real listener; the sweep
     * test pins it by injecting the {@see $boundAddressResolver} mock over
     * a live socketpair — the configured-vs-bound mismatch then decides
     * deterministically without ever binding a public interface.
     *
     * The finding: the loopback/public verdict used to read the typed
     * `--host` string alone. `/etc/hosts`, DNS or a resolution surprise
     * can move WHAT a spelling binds, and the posture the gate enforces
     * must describe the socket that answers, not the token the operator
     * typed.
     *
     * The composition is deliberately one-directional (never a silent
     * loosening):
     * - configured loopback, bound loopback → gate enforced on the fixed
     *   loopback authorities — today's posture, byte-identical set;
     * - configured loopback, bound elsewhere → the gate STAYS enforced on
     *   the configured authorities — a daemon meant to be local keeps its
     *   DNS-rebinding defence after a surprise bind, fail-closed;
     * - configured public, bound loopback → the gate ARMS on the bound
     *   authorities — a physically-local socket stops trusting Host
     *   headers to strangers even behind a public spelling;
     * - configured public, bound public → unenforced (the bearer token is
     *   the whole story), today's posture;
     * - unreadable bound name (false/'') → the configured string decides
     *   alone — the historic verdict, never a widening from a failure to
     *   observe.
     *
     * @param resource $server         the live listening socket
     * @param string   $configuredHost the typed `--host` value
     * @param int      $port           the validated `--port`
     * @return list<string> trusted authorities; empty = gate unenforced
     */
    public function boundTrustVerdict($server, string $configuredHost, int $port): array
    {
        return $this->trustGateFor($configuredHost, $port, $this->resolveBoundAddress($server));
    }

    /**
     * E-47 (once-162) seam leg: read the local name of the listening
     * socket through {@see $boundAddressResolver} — null runs the real
     * {@see stream_socket_get_name()}; a test injects a mock to pin the
     * bound-address verdict without ever binding a public interface.
     *
     * @param resource $server
     */
    private function resolveBoundAddress($server): string|false
    {
        $resolver = $this->boundAddressResolver;

        return $resolver === null ? @stream_socket_get_name($server, false) : $resolver($server);
    }

    /**
     * The once-162 verdict split out of the socket leg so the composition
     * law is unit-pinnable on any (configured, bound) pair — the test seam
     * ({@see $boundAddressResolver}) feeds the mock through
     * {@see self::boundTrustVerdict()} instead of a live listener.
     *
     * @param string|false $boundName the LOCAL socket name as reported
     *                                (`127.0.0.1:8080`, `[::1]:8080`) or
     *                                false when the socket cannot name
     *                                itself
     * @return list<string> trusted authorities; empty = gate unenforced
     */
    public function trustGateFor(string $configuredHost, int $port, string|false $boundName): array
    {
        $boundHost = $boundName === false || $boundName === ''
            ? ''
            : Application::normalizeAddress($boundName);
        $boundIsLoopback = $boundHost !== '' && $this->isLoopback($boundHost);

        if (!$this->isLoopback($configuredHost) && !$boundIsLoopback) {
            return [];
        }

        return Application::loopbackAuthorities($boundIsLoopback ? $boundHost : $configuredHost, $port);
    }

    /**
     * The shortest `--token` a public bind rides without a startup shout
     * (once-161): a LABEL for the notice, not a startup validator — the
     * bind never refuses on length, it warns. 16 characters is the
     * customary floor for "not guessable by hand"; every shorter token
     * on a network-reachable bind gets {@see self::weakPublicTokenNotice()}.
     */
    public const PUBLIC_TOKEN_MIN_LENGTH = 16;

    /**
     * The startup notice for a `--bind-public` behind a short token
     * (once-161) — pure, so the exact sentences are unit-pinned and docs
     * can quote them verbatim (the {@see tokenlessExposureNotice()}
     * pattern). Silent UNLESS the bind is public AND a token is set (the
     * empty/null token is validateConfig's startup refusal, not this
     * notice's story) AND it is shorter than
     * {@see PUBLIC_TOKEN_MIN_LENGTH}. The token bytes never ride the
     * sentence — only its LENGTH.
     */
    public static function weakPublicTokenNotice(?string $token, bool $bindPublic): string
    {
        if (!$bindPublic || $token === null || $token === ''
            || strlen($token) >= self::PUBLIC_TOKEN_MIN_LENGTH) {
            return '';
        }

        return 'SECURITY: --bind-public with a bearer token only ' . strlen($token)
            . ' characters long — under ' . self::PUBLIC_TOKEN_MIN_LENGTH
            . ' it is a guess-rate problem, not an authentication story: the public bind is'
            . ' exactly where the guessers can reach. Restart with a long random token'
            . ' (for example `openssl rand -hex 32`), or bind loopback and front it with a'
            . ' proxy that authenticates. See docs/SERVER.md, "Security".';
    }

    /**
     * Build the `stream_socket_server` bind address for one `--host`
     * value (once-S97, php-dup-finder-once-122 / XP-08): an unbracketed
     * IPv6 literal is ambiguous against the trailing `:port`, and
     * `tcp://::1:8080` is exactly the unparseable spelling the finding
     * named — a valid `--host ::1` boot died at the bind leg while
     * `isLoopback()` had already admitted it. Bracketed authorities are
     * the RFC 2732 shape every client (and `docs/SERVER.md`) mirrors:
     * the `listening on` line reads `tcp://[::1]:8080` and the curl URL
     * is `http://[::1]:8080` (with `-g` for the bracket globbing).
     * IPv4 addresses and host names pass through untouched; an
     * operator who typed the brackets already is taken verbatim.
     */
    public static function bindAddress(string $host, int $port): string
    {
        $authority = $host;
        if (str_contains($host, ':') && !str_starts_with($host, '[')) {
            $authority = '[' . $host . ']';
        }

        return 'tcp://' . $authority . ':' . $port;
    }

    /**
     * The startup line for a build without signal handling (once-S97,
     * php-dup-finder-once-122 / OBS-09): the pcntl-absent fallback used
     * to be entirely silent in `serve`, and the sibling serial fallback
     * historically showed only at `-vvv`/`--stats` posture. Both are
     * runtime DEGRADATIONS the operator is entitled to see at DEFAULT
     * verbosity, once, before the first bind. Pure, so the exact
     * sentence is unit-pinnable and `docs/SERVER.md` can quote it
     * verbatim (the {@see tokenlessExposureNotice()} pattern).
     */
    public static function signalHandlersAbsentNotice(): string
    {
        return 'ext-pcntl unavailable — no SIGINT/SIGTERM handlers are installed; '
            . 'a signal kills this process by default disposition (no worker reap, no '
            . 'results sweep). The next startup sweep reclaims what the death strands; '
            . 'see docs/SERVER.md, "Results on disk: /tmp hygiene".';
    }

    /**
     * The startup line for a raised `--serve-workers` that cannot get
     * its forks (once-S97, php-dup-finder-once-122 / OBS-09): WorkerPool
     * falls back to serial in-process analysis whenever pcntl is absent,
     * and until now that substitution happened silently at exactly the
     * verbosity a defaulted-serial serve never prints. Naming happens at
     * DEFAULT verbosity; `1` is the requested serial posture, not a
     * fallback, so it never speaks.
     *
     * once-S51 (php-dup-finder-once-119): the string's one home moved to
     * {@see \Phpdup\Parallel\WorkerPool::serialFallbackNotice()} — the
     * `analyze` transport consumes the same builder now, so the parity the
     * finding asked for cannot drift back apart. This door keeps the serve
     * voice and stays byte-identical (docs/SERVER.md quotes it verbatim).
     */
    public static function serialFallbackNotice(int $serveWorkers): string
    {
        return \Phpdup\Parallel\WorkerPool::serialFallbackNotice($serveWorkers, '--serve-workers');
    }

    /**
     * The startup twin of {@see \Phpdup\Server\Application::asyncUnavailableError()}
     * (once-S73, php-dup-finder-once-088): a worker-less deployment must
     * say, at DEFAULT verbosity and once, what its `/jobs` route will now
     * do — refuse 503, never run the full pipeline inline on the serial
     * request loop. The per-cause sync-mode lines from
     * {@see self::spawnWorker()} name WHY there is no worker; this line
     * names the CONSEQUENCE on the wire and the still-synchronous door
     * (`POST /analyze`). Byte-stable and path-free; docs quote it verbatim.
     */
    public static function asyncJobsRefusedNotice(): string
    {
        return 'POST /jobs will answer 503 "async unavailable" instead of running '
            . 'the analysis inline on the request loop; POST /analyze still answers '
            . 'synchronously — see the async-jobs section of docs/SERVER.md for what it '
            . 'takes to bring the background worker up.';
    }

    /**
     * The startup twin of an armed `--trusted-proxy` (once-S164, NET-02):
     * widening who may attest the front `Host` is a security-posture
     * change, so the daemon says so at DEFAULT verbosity and once, naming
     * the addresses it will match peers against — a flag whose effect
     * lived only in per-request code paths is how operators end up
     * believing a knob they never actually armed. `$gateEnforced` is the
     * loopback truth: on a public bind the request-trust gate (and with
     * it the attestation leg) never runs, and the notice says the flag is
     * inert there instead of letting the startup line read like trust was
     * granted. Byte-stable and path-free; docs/SERVER.md quotes it.
     *
     * @param list<string> $trustedProxies Parsed, normalized proxy addresses
     */
    public static function trustedProxyNotice(array $trustedProxies, bool $gateEnforced): string
    {
        if (!$gateEnforced) {
            return '--trusted-proxy has no effect on this bind: the request-trust gate '
                . 'runs only on a loopback bind (a public bind defers host trust to the '
                . 'bearer token and the proxy layer) — see docs/SERVER.md, "Request trust".';
        }

        return 'trusting X-Forwarded-Host attestation from proxy peers: '
            . implode(', ', $trustedProxies)
            . ' — requests arriving from these addresses may carry the front host and an '
            . 'https Origin through the trust gate; every other peer keeps the Host/Origin '
            . 'refusals — see docs/SERVER.md, "Request trust".';
    }

    /**
     * Match `$method $path` against {@see ServeCommand::ROUTE_ALLOW_LIST}.
     * The constant stays the whole story while the tool surface is unarmed
     * (`--mcp` appends exactly one `POST /mcp` pair, so the
     * historic allow-list behavior is byte-identical by default).
     */
    private function isAllowedRoute(string $method, string $path): bool
    {
        $routes = self::ROUTE_ALLOW_LIST;
        if ($this->mcpRouteAllowed) {
            $routes[] = 'POST /mcp';
        }

        foreach ($routes as $route) {
            [$m, $p] = explode(' ', $route, 2);
            if ($m !== $method) {
                continue;
            }
            if (preg_match('#^' . $p . '$#', $path) === 1) {
                return true;
            }
        }
        return false;
    }

    /**
     * Does this request method admit a payload the daemon must read?
     *
     * shell-031 (sh-29): RFC 9110 9.3 lists GET, HEAD, OPTIONS and
     * DELETE as the methods with no defined request payload — a client
     * that ANNOUNCES a Content-Length beside one of them is describing
     * bytes that are never coming, and waiting for them turns an
     * instant verdict into a stall toward the deadline. handleClient
     * consults this gate before arming the body-read loop; the four
     * body-less verbs discard the announced field and are answered
     * from the header section alone. Everything else fail-CLOSES to
     * the wait: POST/PUT/PATCH keep honouring their length, and an
     * unrecognised verb (never routable today, but one allow-list row
     * away from being one) must not silently free its clients to
     * dribble unannounced.
     */
    private static function methodCarriesBody(string $method): bool
    {
        return !in_array($method, ['GET', 'HEAD', 'OPTIONS', 'DELETE'], true);
    }

    /**
     * Locate the header/body separator in a raw request, honouring both
     * the canonical CRLF CRLF and the RFC 7230 bare-LF leniency a piped
     * `printf 'GET /healthz HTTP/1.1\n\n' | nc …` client sends
     * (shell-047). The earliest separator wins; the two byte pairs never
     * shadow each other (`"\r\n\r\n"` contains no `"\n\n"` and vice
     * versa), so the searches are independent.
     *
     * @return array{0:int,1:int}|null [offset of separator, separator
     *                                  length], null while it has not
     *                                  fully arrived
     */
    private static function headerEnd(string $raw): ?array
    {
        $crlf = strpos($raw, "\r\n\r\n");
        $lf = strpos($raw, "\n\n");
        if ($lf === false) {
            return $crlf === false ? null : [$crlf, 4];
        }
        if ($crlf === false || $lf < $crlf) {
            return [$lf, 2];
        }

        return [$crlf, 4];
    }

    /**
     * Every genuine Content-Length value in the CR-stripped header block
     * (shell-033, shape law extended by shell-024). The scan is anchored
     * to line starts and pinned to the exact field name, so
     * `X-Content-Length:` and `Content-Lengthings:` never reach the size
     * gate. EVERY line-start occurrence is then inspected rather than
     * merely matched: a trimmed remainder that is not a single digit run
     * (`-5`, `12x`, empty, `10 20`) or a field carrying an obs-fold
     * continuation line is a shape the daemon refuses to interpret, and
     * the whole block is reported invalid (`null`) so handleClient
     * answers 400 `invalid Content-Length` beside the conflicting-values
     * refusal — never the old demotion to "absent" that sized the body
     * read by guesswork. A well-formed block returns its values: the
     * caller treats a lone distinct value as the body length (repeats
     * allowed per RFC 7230 3.3.3) and any conflict as a 400.
     *
     * @return list<int>|null  null = at least one malformed occurrence
     */
    private static function contentLengths(string $headerBlock): ?array
    {
        $lengths = [];
        $lines = explode("\n", $headerBlock);
        $last = count($lines) - 1;
        foreach ($lines as $index => $line) {
            if (preg_match('/^Content-Length:[ \t]*(.*)$/i', $line, $m) !== 1) {
                continue;
            }
            // RFC 7230 3.2.4: an obs-fold continuation transfers its bytes
            // onto the field line before it. Unfolding here would create a
            // value every other reader of this block denies (extractHeaders
            // skips colon-less lines outright) — that divergence IS the
            // ambiguity shell-024 names, so the pair refuses as one.
            if ($index < $last
                && (substr($lines[$index + 1], 0, 1) === ' ' || substr($lines[$index + 1], 0, 1) === "\t")) {
                return null;
            }
            $value = trim($m[1], " \t");
            if (preg_match('/^\d+$/', $value) !== 1) {
                return null;
            }
            $lengths[] = (int)$value;
        }

        return $lengths;
    }

    /**
     * Every Host field value the last-wins reader of this block would
     * see, in line order (shell-032). The scan is anchored and pinned
     * to the exact field name like {@see self::contentLengths()} —
     * `X-Host:` and `Hostings:` decoys never count — and the value is
     * captured trimmed the way extractHeaders() reads it.
     *
     * The name character class mirrors extractHeaders()'s own field-
     * name law rather than RFC 7230's grammar: that reader trims the
     * name with the default whitespace set before keying, so `Host :`,
     * ` host:`, a tab-folded ` Host:` — even one carrying an exotic
     * NUL/VTAB space — all overwrite the `host` key. Every spelling
     * that overwrites is an occurrence this census counts; the
     * divergence between census and consumer is exactly the seam a
     * smuggled authority slips through. A fold line that does NOT
     * spell a Host field stays the unrelated bytes today's verdicts
     * already ignore.
     *
     * @return list<string>
     */
    private static function hostValues(string $headerBlock): array
    {
        $values = [];
        foreach (explode("\n", $headerBlock) as $line) {
            if (preg_match('/^[ \t\x00\x0B]*host[ \t\x00\x0B]*:[ \t]*(.*)$/i', $line, $m) === 1) {
                $values[] = trim($m[1]);
            }
        }

        return $values;
    }

    /**
     * Extract HTTP headers from the CR-stripped, LF-separated header
     * block (shell-047 normalisation) and return them as a lowercase-
     * keyed array for case-insensitive lookup.
     *
     * Duplicate policy (shell-033): LAST-WINS is the documented posture
     * for every header, including `content-length` as it is handed to
     * the application. `Content-Length` conflicts never get here —
     * handleClient refuses them with 400 before the size gate and this
     * extraction both see a header block with at most one distinct
     * value. `Host` is refused for a reason of its own (shell-032):
     * the trust verdict consumes it and a last-wins overwrite there is
     * the rebinding bypass once-046 locks the door against, so
     * handleClient answers a distinct-valued pair (fold-spelled ones
     * included) 400 before this method is ever called — no consumer
     * below sees a merged authority it did not see alone.
     *
     * @return array<string,string>
     */
    private function extractHeaders(string $headerBlock): array
    {
        $headers = [];
        foreach (explode("\n", $headerBlock) as $line) {
            if (str_contains($line, ':')) {
                [$key, $value] = explode(':', $line, 2);
                $headers[strtolower(trim($key))] = trim($value);
            }
        }
        return $headers;
    }

    /**
     * Send a minimal HTTP/1.1 status response and close. The body is
     * optional: with none, the bytes are exactly the pre-shell-033
     * `Content-Length: 0` framing; refusal codes that owe the client a
     * reason pass an explanatory body and pick up its Content-Type.
     *
     * @param resource $client
     */
    private function writeStatus($client, int $code, string $reason, string $body = ''): void
    {
        $message = "HTTP/1.1 {$code} {$reason}\r\n";
        if ($body !== '') {
            $message .= "Content-Type: application/json\r\n";
        }
        $message .= 'Content-Length: ' . strlen($body) . "\r\nConnection: close\r\n\r\n";
        $this->writeUnderDeadline($client, $message . $body);
    }

    /**
     * Write one complete response frame under a deadline — the response-leg
     * cursor loop (sh-04, covers shell-004), the local mirror of
     * Application::writeFrameUnderDeadline()'s doctrine. The old direct
     * `@fwrite` discarded its return: a short write from a partially full
     * send buffer silently truncated the frame, and a client that never
     * reads at all parked the serial serve worker on a blocking send for
     * as long as its kernel buffer refused to drain. Every byte now rides a
     * cursor that resumes from the unwritten offset, and the socket is only
     * handed bytes the kernel has confirmed ready to take:
     *
     *  - the budget is this command's existing request knob
     *    (`$requestDeadlineSeconds ?? CLIENT_REQUEST_DEADLINE_SECONDS`)
     *    RE-ANCHORED at the start of the write — the read phase's budget
     *    may already be legitimately spent by a slow dispatch, and a
     *    response must not be dropped for a clock that started at accept.
     *    A zero seam still owns ONE delivery slice as a floor: a frame
     *    that announces a spent budget (the 408 before the first read)
     *    must be able to reach an honest client, so the "never START a
     *    write with no time left" law binds RESUMPTIONS, never the first
     *    armed attempt — the same one-already-started-slice overshoot
     *    every other leg of this clock contract pays,
     *  - before every attempt the window is armed in bounded slices
     *    ({@see self::armWriteWindow()}) and the socket passes the
     *    writability gate ({@see self::socketWritable()}) — a pure
     *    stream_select that provably cannot outlive its own slice bound,
     *  - every abandoned leg surfaces a log note
     *    ({@see self::logWriteRefusal()}) with a distinct reason and the
     *    `at=<written>/<total>` offset, so a wedged reader is told apart
     *    from a hung-up one where the old silence left nothing to read.
     *
     * A slow-but-live reader needs no special case: select reports the
     * socket writable the moment the buffer drains and the cursor moves on.
     * The frame is append-only on one connection after one dispatch, so a
     * resumed write can never duplicate bytes the client already holds.
     *
     * @param resource $client blocking client stream
     * @return bool true only when every byte is on the wire
     */
    private function writeUnderDeadline($client, string $payload): bool
    {
        $total    = strlen($payload);
        $written  = 0;
        $deadline = microtime(true) + max(
            (float) ($this->requestDeadlineSeconds ?? self::CLIENT_REQUEST_DEADLINE_SECONDS),
            self::WRITE_ARM_SLICE_SECONDS
        );
        while ($written < $total) {
            while (true) {
                if (!self::armWriteWindow($client, $deadline)) {
                    $this->logWriteRefusal('write-timeout', $written, $total);

                    return false;
                }

                // false (slice expired still unwritable) re-checks the
                // budget and gates again; null (select itself failed —
                // EINTR, transport anomaly) falls through to the armed
                // write exactly as the dispatch leg's gate chose: the
                // wall-clock deadline still owns the leg.
                $writable = self::socketWritable($client, $deadline);
                if ($writable !== false) {
                    break;
                }
            }

            $chunk = @fwrite($client, substr($payload, $written));
            if (is_int($chunk) && $chunk > 0) {
                $written += $chunk;
                continue;
            }

            $meta   = stream_get_meta_data($client);
            $reason = $meta['timed_out'] === true || microtime(true) >= $deadline
                ? 'write-timeout'
                : ($meta['eof'] === true ? 'peer-hangup' : 'write-error');
            $this->logWriteRefusal($reason, $written, $total);

            return false;
        }

        return true;
    }

    /**
     * Re-arm the client stream's timeout to the write leg's remaining
     * window, capped to one slice (WRITE_ARM_SLICE_SECONDS). False means
     * the budget is spent: a RESUMED write must not start with no time
     * left on it — the venue's first attempt carries the one-slice floor,
     * so a refusal frame still gets its delivery shot. A window that is
     * still open arms the fwrite itself, so a blocking
     * send on a draining-but-full buffer returns a short write at the
     * slice edge instead of parking on the promise of a reader.
     *
     * @param resource $client blocking client stream to arm
     */
    private static function armWriteWindow($client, float $deadline): bool
    {
        $remaining = $deadline - microtime(true);
        if ($remaining <= 0.0) {
            return false;
        }

        $window  = min($remaining, self::WRITE_ARM_SLICE_SECONDS);
        $seconds = (int) $window;
        $micros  = min(999999, (int) round(($window - $seconds) * 1000000));

        return stream_set_timeout($client, $seconds, $micros);
    }

    /**
     * Ask the kernel whether the client stream is writable within one
     * bounded slice of the deadline — the write direction of the read
     * gate's doctrine: the wait is a pure stream_select on the write set,
     * takes its own seconds + microseconds bound, and can never outlive
     * it. True = writable, the cursor's @fwrite proceeds; false = the
     * slice expired with the send buffer still full; null = select itself
     * failed, the caller falls through to the armed write fail-open.
     * A genuinely hung-up peer NEEDS no special arm: Linux reports the
     * dead socket writable (select ready=1 with its write set intact)
     * while its buffer merely refuses to drain forever, so the hang-up
     * rides to the very next @fwrite, which answers false at once — and
     * that is why this gate is gated ONLY on writability, never on an
     * exception set no kernel path here has ever populated.
     *
     * @param resource $client blocking client stream to gate
     */
    private static function socketWritable($client, float $deadline): ?bool
    {
        $remaining = $deadline - microtime(true);
        if ($remaining <= 0.0) {
            return false;
        }

        $window  = min($remaining, self::WRITE_ARM_SLICE_SECONDS);
        $seconds = (int) $window;
        $micros  = min(999999, (int) round(($window - $seconds) * 1000000));

        $read   = null;
        $write  = [$client];
        $except = null;

        $ready = @stream_select($read, $write, $except, $seconds, $micros);
        if ($ready === false) {
            return null;
        }

        return $ready > 0;
    }

    /**
     * The one log note of a response frame that could not complete inside
     * its window — operator `error_log`, never the socket, the same voice
     * as the request-failure and dispatch-refusal lines. The distinct
     * reason plus `at=<written>/<total>` tells an operator a wedged reader
     * (long partial frame) from a hung-up one (failure at the cursor edge)
     * from a broken transport.
     */
    private function logWriteRefusal(string $reason, int $written, int $total): void
    {
        error_log('phpdup serve: response-write-incomplete: ' . $reason
            . ' at=' . $written . '/' . $total);
    }

    /**
     * True when the last read on `$client` ended because the armed read
     * window expired (shell-007) — the per-client deadline itself or,
     * since E-30, its clamped remainder of the total per-request budget. The socket layer raises
     * `timed_out` in the stream metadata when a blocking read returns
     * empty on the deadline (an EOF close raises `eof` instead, which is
     * NOT a timeout — it keeps the pre-existing short-request path).
     * Consulted in BOTH raw-read loops, so a stall while sending headers
     * and a stall mid-body take the same 408 road.
     *
     * @param resource $client
     */
    private static function readTimedOut($client): bool
    {
        return stream_get_meta_data($client)['timed_out'] === true;
    }

    /**
     * E-30 (once-065): milliseconds left for the NEXT read — the
     * per-read window clamped to the remaining total-request budget, or
     * null once the whole-connection budget is gone. The ONE place the
     * serve read path reads the request clock: the deadline arrives as
     * a parameter (anchored at accept in {@see self::handleClient()})
     * and both raw-read loops arm their socket timeout through this
     * seam, so no read can ever be armed past the total deadline and
     * the dribble arithmetic has a single home for the serve chain and
     * its reviewers to read.
     */
    private static function readBudgetMs(float $deadline, int $windowMs): ?int
    {
        $remainingMs = (int) ceil(($deadline - microtime(true)) * 1000);
        if ($remainingMs <= 0) {
            return null;
        }
        return min($remainingMs, $windowMs);
    }

    /**
     * once-S98 (php-dup-finder-once-123, QA-L2): where a spawned
     * worker's stdout/stderr land. The log lives INSIDE the private
     * 0700 results dir — so it is born, grows, and dies with the dir
     * the S71 startup sweep and cleanupWorker already reclaim, adding
     * no litter surface while making a boot-crash readable after the
     * daemon is gone. Pure path math: no IO, no state.
     */
    private function workerLogPath(string $resultDir): string
    {
        return $resultDir . '/worker.log';
    }

    /**
     * Spawn the background worker process.
     *
     * Returns the worker PID on success, null on failure (worker
     * not available or failed to start). The worker socket path is
     * stored in {@see $this->workerSocket}.
     *
     * A phar run is not a failure to paper over: {@see self::pharRunning()}
     * detects the artifact and the method returns null with one explicit
     * warning line (shell-S35 packaging decision — the matching limitation
     * row lives in the async-jobs section of docs/SERVER.md).
     */
    private function spawnWorker(OutputInterface $output, string $serveRoot): ?int
    {
        // shell-S35: the phar carries no worker copy, and that is a
        // deliberate packaging decision rather than an oversight. A spawn
        // goes through `sh -c`, and neither side of it can execute a script
        // stored inside a phar: the shell sees `phar:///…/bin/phpdup-worker`
        // as a nonexistent program (rc 127), and `php` refuses to open a
        // phar:// URL as its main script ("Could not open input file").
        // Shaking a `phar://` path at either one would only mis-fire the
        // sync-mode notice, so the packaging posture is stated here in one
        // warning line and `docs/SERVER.md` carries the matching row.
        if ($this->pharRunning() !== '') {
            $output->writeln(
                '<comment>phpdup serve: running from the phar build — the async worker cannot be spawned (phar:// scripts are not executable); running in sync mode</comment>'
            );
            return null;
        }

        $workerBin = __DIR__ . '/../../bin/phpdup-worker';
        if (!is_file($workerBin) || !is_executable($workerBin)) {
            $output->writeln('<comment>phpdup serve: worker binary not found, running in sync mode</comment>');
            return null;
        }

        if ($this->resultDir === '') {
            // Invariant of execute(): the results dir is prepared (or startup
            // was refused) before any spawn attempt. A direct call without it
            // must not produce a worker with nowhere to write.
            $output->writeln('<comment>phpdup serve: result dir not prepared, running in sync mode</comment>');
            return null;
        }
        $resultDir = $this->resultDir;

        $this->workerSocket = sys_get_temp_dir() . '/phpdup-worker-' . getmypid() . '.sock';

        // once-S44 (php-dup-finder-once-048): a file already at the exact
        // socket path is a fact to classify, never to trust. The only
        // way one exists here is a dead predecessor whose pid the kernel
        // has just handed to this process (the name embeds getmypid()).
        // As litter it would make the readiness poll below false-ready
        // at t=0 — jobs dispatched toward a socket no live worker binds —
        // and it would make the worker's own bind answer EADDRINUSE. A
        // LIVE listener is a different animal: stealing that name would
        // strand an orphan worker serving an unlinked socket forever
        // while this daemon talked to its replacement (the finding's
        // split-brain). Probe first — zero-byte connect, the worker's
        // silent-probe posture: stale → reclaim now, before the spawn,
        // so readiness can only ever observe a file our own worker made;
        // live → fall to sync mode naming the collision, and forget the
        // path so no cleanup ever unlinks a socket that is not ours.
        if (file_exists($this->workerSocket)) {
            if (AnalysisWorker::socketHasLiveListener($this->workerSocket)) {
                $output->writeln(
                    '<comment>phpdup serve: a live worker is already listening on '
                        . $this->workerSocket . ' (a reused daemon pid with an unburied worker?); '
                        . 'running in sync mode</comment>'
                );
                $this->workerSocket = '';
                return null;
            }
            @unlink($this->workerSocket);
            // once-S97 (php-dup-finder-once-122, the predict-and-`@unlink`
            // window): the reclaim above is a prediction about a path, and
            // `@unlink` swallows the one outcome that matters — a foreign
            // (other-uid) inode that cannot be cleared would otherwise be
            // spawned ONTO: the worker's bind answers EADDRINUSE, dies,
            // and the readiness poll below would have to be the thing
            // that notices. Observe the reclaim instead. The S44 claim
            // order makes this the exhaustive remainder: the own-pid
            // `serve.pid` flock is taken in prepareResultsDir() BEFORE
            // any spawn attempt (its death-proof oracle is
            // {@see self::pidFileDeathProof()}), so no live peer daemon
            // can share this pid-named path — what survives an unlink is
            // a same-uid race or another uid squatting the name. Either
            // way the honest answer is sync mode, naming the path, with
            // the path forgotten so no cleanup ever unlinks a foreign
            // inode.
            if (file_exists($this->workerSocket)) {
                $output->writeln(
                    '<comment>phpdup serve: could not clear the stale worker socket '
                        . $this->workerSocket . ' (owned by another uid?); '
                        . 'running in sync mode</comment>'
                );
                $this->workerSocket = '';
                return null;
            }
        }

        $command = $this->workerCommand($workerBin, $this->workerSocket, $resultDir, $serveRoot);

        // once-S98 (php-dup-finder-once-123, QA-L2): the old all-pipe
        // trio was closed outright right after the proc_open below,
        // discarding exactly the stdout/stderr of a worker that died
        // during boot — the one crash the operator needs to read.
        // Routing 1/2 into worker.log INSIDE the results dir buys the
        // diagnostic at zero litter cost: the file is born and dies
        // with the 0700 dir the S71 startup sweep already reclaims.
        // If the log cannot be opened proc_open fails as a whole and
        // the existing sync-mode fallback below takes over — the same
        // fail-closed door every other spawn failure rides.
        $descriptors = [
            0 => ['pipe', 'r'],  // stdin
            1 => ['file', $this->workerLogPath($resultDir), 'a'],  // stdout
            2 => ['file', $this->workerLogPath($resultDir), 'a'],  // stderr
        ];

        // Explicit env (shell-016): PHP's proc_open replaces — never
        // merges — the environment when an array is given, so the parent
        // environment is carried in verbatim and only the serve-pid token
        // is added. That token is what lets the worker prove the DAEMON
        // died even though the `sh -c` wrapper is its direct parent.
        //
        // shell-S39 (php-dup-finder-shell-052(c)): spawn under a
        // temporary restrictive umask. The worker creates its Unix
        // socket with stream_socket_server(), whose inode mode is
        // 0777 &~ umask AT THE INSTANT OF BIND — the child's own
        // chmod(0600) runs only after (the race window the finding
        // names). A child inherits the parent's umask across
        // fork+exec, so tightening it around THIS proc_open makes the
        // socket private from its first moment (0600 under 0177) and
        // every file the child creates in its opening breath
        // owner-only; the worker's chmod(0600) stays as the belt it
        // always was. The window covers only the spawn itself — the
        // parent creates nothing else inside it — and the old mask is
        // restored on both the success and the failure path.
        $spawnUmask = umask(0o177);
        try {
            $this->workerProcess = proc_open(
                $command,
                $descriptors,
                $pipes,
                null,
                self::workerEnvironment()
            );
        } finally {
            umask($spawnUmask);
        }
        if (!is_resource($this->workerProcess)) {
            $output->writeln('<comment>phpdup serve: failed to spawn worker, running in sync mode</comment>');
            $this->workerSocket = '';
            return null;
        }

        // Close unused pipes
        foreach ($pipes as $pipe) {
            @fclose($pipe);
        }

        // Readiness (once-S97, php-dup-finder-once-122): `file_exists()`
        // alone accepted ANY inode at the path the instant it appeared —
        // the poll's second half of the predict-and-`@unlink` window.
        // Acceptance now means *our worker bound here*: the path must be
        // a socket (not a regular-file decoy), owned by our uid, and our
        // spawned child must still be alive to answer for it. The verdict
        // rides the connect-probe taxonomy nowhere new — liveness of the
        // child is `proc_get_status()['running']`, the same one fact the
        // S44/S46 worker terminal-state story speaks; dead-before-ready
        // is an immediate, explicit sync-mode fallback instead of five
        // seconds of polling a corpse, and a socket we do not own ends
        // the wait honestly rather than dispatching jobs into it.
        $timeout = 5;
        $start = microtime(true);
        while (microtime(true) - $start < $timeout) {
            if ($this->workerSocketIsOurs()) {
                return proc_get_status($this->workerProcess)['pid'];
            }
            if (!proc_get_status($this->workerProcess)['running']) {
                $this->cleanupWorker();
                $output->writeln('<comment>phpdup serve: worker died before binding its socket, running in sync mode</comment>');
                return null;
            }
            usleep(50000); // 50ms
        }

        // Socket didn't become ours, kill the worker
        $this->cleanupWorker();
        $output->writeln('<comment>phpdup serve: worker socket timeout, running in sync mode</comment>');
        return null;
    }

    /**
     * True when the worker-socket path currently is a Unix socket owned
     * by this uid (once-S97). Type + owner are the acceptance facts; the
     * child's own liveness is checked by the caller, never doubled here.
     * Fail-closed: an unstatable path or mode answers "not ours".
     */
    private function workerSocketIsOurs(): bool
    {
        if ($this->workerSocket === '' || !file_exists($this->workerSocket)) {
            return false;
        }

        $mode = @fileperms($this->workerSocket);
        if ($mode === false || ($mode & 0o170000) !== 0o140000) {
            return false;
        }

        $probe = $this->workerSocketOwnerProbe;
        $owner = $probe !== null ? $probe($this->workerSocket) : @fileowner($this->workerSocket);
        if ($owner === null) {
            $owner = @fileowner($this->workerSocket);
        }

        return $owner === getmyuid();
    }

    /**
     * Build the worker spawn command line.
     *
     * Protocol: `bin/phpdup-worker <socket> <result-dir> <serve-root>` (serve root
     * required — sh-31),
     * plus the {@see self::WORKER_PID_ENV} env token carrying the daemon
     * pid (shell-016 — the worker's daemon-liveness reference survives the
     * `sh -c` wrapper that proc_open puts in front of every string spawn).
     * Every token is escapeshellarg'd, and the serve root travels as the
     * third argv token — never as serialized state — so the worker can
     * independently re-run path confinement on dispatched jobs.
     */
    private function workerCommand(string $workerBin, string $socket, string $resultDir, string $serveRoot): string
    {
        $tokens = [$workerBin, $socket, $resultDir];
        if ($serveRoot !== '') {
            $tokens[] = $serveRoot;
        }
        return implode(' ', array_map('escapeshellarg', $tokens));
    }

    /**
     * Install the SIGINT/SIGTERM handlers that turn a kill into a clean
     * shutdown (shell-016).
     *
     * `pcntl_async_signals(true)` makes a blocked `stream_socket_accept()`
     * return into the handler immediately, so the daemon reacts in
     * milliseconds instead of after its 30 s accept timeout; the
     * in-loop `pcntl_signal_dispatch()` stays as the belt for builds
     * where the async call is disabled. When ext-pcntl is not loaded (or
     * `pcntl_signal` is disabled) this is a deliberate graceful no-op —
     * same posture as WorkerPool's serial fallback when pcntl_fork is
     * missing — and the pre-fix default dispositions apply. once-S97
     * (php-dup-finder-once-122 / OBS-09): the no-op verdict the guard
     * takes is the exact fact {@see self::signalHandlingAvailable()}
     * answers, so `execute()` can print the degradation at default
     * verbosity instead of letting it pass silently.
     */
    private function installSignalHandlers(): void
    {
        if (!function_exists('pcntl_signal') || !defined('SIGINT') || !defined('SIGTERM')) {
            return;
        }

        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
        }

        pcntl_signal(SIGINT, $this->terminateOnSignal(...));
        pcntl_signal(SIGTERM, $this->terminateOnSignal(...));
    }

    /**
     * The one predicate the {@see installSignalHandlers()} guard turns on
     * (once-S97): false means the graceful SIGINT/SIGTERM shutdown is a
     * no-op on this build — a fact `execute()` prints at DEFAULT
     * verbosity, never verbosity-gated. The install method keeps its
     * literal guard because its shape is structurally pinned; this
     * answers the same three questions from the other door.
     */
    public static function signalHandlingAvailable(): bool
    {
        return function_exists('pcntl_signal') && defined('SIGINT') && defined('SIGTERM');
    }

    /**
     * One signal = full shutdown: reap the worker, unlink the socket and
     * sweep the results directory (the unseamed {@see cleanupWorker()},
     * idempotent against the registered shutdown function), then end the
     * process with {@see self::SIGNAL_EXIT_CODE} — for both SIGINT and
     * SIGTERM, one documented number.
     */
    private function terminateOnSignal(int $signal): void
    {
        $this->cleanupWorker();

        $terminator = $this->signalTerminator;
        if ($terminator !== null) {
            $terminator(self::SIGNAL_EXIT_CODE);
            return;
        }

        exit(self::SIGNAL_EXIT_CODE);
    }

    /**
     * Build the worker environment: the daemon's full current env plus
     * {@see self::WORKER_PID_ENV} (proc_open replaces environments, it
     * does not merge — see the spawn call site).
     *
     * @return array<string,string>
     */
    public static function workerEnvironment(): array
    {
        $env = [];
        foreach (getenv() as $key => $value) {
            $env[(string)$key] = (string)$value;
        }
        $env[self::WORKER_PID_ENV] = (string)getmypid();
        return $env;
    }

    /**
     * The running phar's filesystem path, or '' when executing from a plain
     * checkout (shell-S35). One line over {@see \Phar::running(false)} so
     * {@see $pharRunningOverride} can pin the phar posture in unit tests.
     */
    private function pharRunning(): string
    {
        return $this->pharRunningOverride ?? \Phar::running(false);
    }

    /**
     * Clean up the worker process, socket and results directory.
     *
     * The spawn is `sh -c '<worker> ...'`, and a wrapper shell that
     * waits for its child survives SIGINT — the old bare
     * proc_terminate + proc_close therefore hung this method (and the
     * whole signal shutdown) forever whenever the child did not die
     * (shell-016 live probe). The reap is now total and bounded: both
     * rungs of the vendored sugar-core BoundedShutdown ladder reach the
     * shell's own children first (through /proc where readable, freshly
     * enumerated each rung — once-135's wrapper-only scope) and the
     * wrapper after; INT-grace, then SIGKILL-grace, never forever.
     *
     * The method is the ONE cleanup chokepoint and guards its own door
     * (once-S01, php-dup-finder-once-003): only the pid stamped at
     * shutdown registration — the daemon — executes the legs; any other
     * process returns untouched.
     */
    private function cleanupWorker(): void
    {
        // once-S01 (php-dup-finder-once-003): every leg below is DAEMON-
        // scoped destructive work — releasing the pid-file claim, killing
        // the async worker tree, unlinking the worker socket, sweeping the
        // results directory. A WorkerPool fork child inherits this whole
        // method through the daemon's registered shutdown function (fork
        // copies the handler list; the child's exit(0)/exit(1) runs it), so
        // before this guard the FIRST completed `--serve-workers>=2`
        // request had its transient children destroy a live daemon: socket
        // unlinked, worker reaped, results swept — while the accept loop
        // kept serving from memory over the dead paths. The stamped owner
        // pid answers the only question that matters here: am I the process
        // that registered this contract? Every foreign pid (pool children
        // today, any forked descendant tomorrow) returns having touched
        // nothing. null is the unstamped classic posture: the daemon's own
        // direct calls (startup fallbacks, the signal handler, unit pins)
        // always match, so all parent legs below run byte-identical.
        if ($this->daemonPid !== null && getmypid() !== $this->daemonPid) {
            return;
        }

        // once-S44: drop the liveness claim first — the sweep below
        // removes the directory the pid file lives in, and an inherited
        // (un-flock-able) handle would linger otherwise. On a signal
        // death this runs before the 130 exit; on any other death the
        // kernel closed the fd and released the flock anyway — the file
        // then simply rides the directory sweep.
        $this->releaseServePidFile();

        if (is_resource($this->workerProcess)) {
            $process = $this->workerProcess;
            $status = proc_get_status($process);
            $wrapperPid = (int) $status['pid'];
            // once-S106 (php-dup-finder-once-135): one vendored ladder for
            // the whole leg, and the wrapper-only escalation scope ENDS
            // here. The pre-fix shape killed only the sh wrapper — a
            // SIGSTOPped or INT-immune wrapper that took the 9-rung died
            // while its live child was reparented to init and ORPHANED.
            // Each rung now signals the freshly enumerated tree FIRST and
            // the wrapper after, so the shell can never die ahead of a
            // child the ladder has not reached; the wrapper pid is read
            // while the child is alive (the vendor groupId doctrine —
            // a dead pid answers nothing). The budgets stay product
            // decisions on this side (REAP_GRACE_SECONDS, twice, as
            // shell-016 defined them); only the sequence, the poll and the
            // literal-signal doctrine are shared. The terminate rung keeps
            // the file's documented raw SIGINT: a waiting non-interactive
            // wrapper survives it — that measured fact is exactly WHY the
            // ladder exists.
            if ($status['running']) {
                BoundedShutdown::escalate(
                    function (int $rungSignal) use ($process, $wrapperPid): void {
                        $signal = $rungSignal === 15 ? self::SIGNAL_INT : self::SIGNAL_KILL;
                        if (function_exists('posix_kill')) {
                            foreach (self::workerTreePids($wrapperPid) as $childPid) {
                                @posix_kill($childPid, $signal);
                            }
                        }
                        @proc_terminate($process, $signal);
                    },
                    static function () use ($process): bool {
                        return !proc_get_status($process)['running'];
                    },
                    self::REAP_GRACE_SECONDS,
                    self::REAP_GRACE_SECONDS,
                );
            }
            @proc_close($process);
            $this->workerProcess = null;
        }

        if ($this->workerSocket !== '' && file_exists($this->workerSocket)) {
            @unlink($this->workerSocket);
            $this->workerSocket = '';
        }

        $this->sweepResultDir();
    }

    /**
     * Direct children of `$ppid` — the php worker behind the `sh -c`
     * wrapper. Cheap path: the Linux task-children file. Fallback: one
     * /proc stat scan (shutdown-only work). No /proc (macOS): an empty
     * list, and the bounded SIGKILL escalation plus the worker's own
     * serve-pid poll carry the reap instead — graceful no-op posture.
     *
     * @return list<int>
     */
    private static function workerTreePids(int $ppid): array
    {
        $listed = @file_get_contents("/proc/{$ppid}/task/{$ppid}/children");
        if ($listed !== false) {
            $pids = [];
            foreach (preg_split('/\s+/', trim($listed)) ?: [] as $token) {
                if ($token !== '' && ctype_digit($token)) {
                    $pids[] = (int)$token;
                }
            }
            return $pids;
        }

        $pids = [];
        foreach (glob('/proc/[0-9]*/stat') ?: [] as $statFile) {
            $stat = @file_get_contents($statFile);
            if ($stat === false) {
                continue;
            }
            // comm is parenthesized and may contain spaces: fields after
            // the LAST ')' are unambiguous — [0]=state, [1]=ppid.
            $close = strrpos($stat, ')');
            if ($close === false) {
                continue;
            }
            $fields = preg_split('/\s+/', trim(substr($stat, $close + 1)));
            if ($fields !== false && ($fields[1] ?? '') === (string)$ppid) {
                $pids[] = (int)basename(dirname($statFile));
            }
        }
        return $pids;
    }

    /**
     * Remove the results directory and everything the worker wrote into it,
     * so job results never outlive the serve process. Bounded to the
     * pid-derived directory this process owns — a second belt behind the
     * startup ownership check; foreign or unexpected paths are left alone.
     */
    private function sweepResultDir(): void
    {
        $dir = $this->resultDir;
        $this->resultDir = '';

        if ($dir === '' || $dir !== self::resultDirPath() || is_link($dir) || !is_dir($dir)) {
            return;
        }

        $entries = @scandir($dir);
        if ($entries !== false) {
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $path = $dir . '/' . $entry;
                // The worker only ever writes plain `<jobid>.json` files
                // here (job ids are format-validated); a stray subdirectory
                // is never ours to delete — leaving it also fails the rmdir
                // below, which is the honest outcome.
                if (!is_dir($path) || is_link($path)) {
                    @unlink($path);
                }
            }
        }
        @rmdir($dir);
    }

    /**
     * The pid-derived results directory shared with the worker child.
     */
    public static function resultDirPath(): string
    {
        return sys_get_temp_dir() . '/' . self::RESULTS_DIR_PREFIX . getmypid();
    }

    /**
     * Resolve the per-process results directory, enforcing private mode.
     *
     * Posture (shell-021):
     * - missing            → created with mode 0700 (chmod defeats the umask);
     * - ours, pre-existing → adopted and tightened to 0700 (an old 0755
     *                        leftover from a crashed run never stays world-readable);
     * - foreign-owned      → startup refusal ({@see resultsDirRefusal()});
     * - not a directory / unfixable → refusal too (fail-closed).
     *
     * Returns the usable directory path, or null when startup must be refused.
     */
    public function prepareResultsDir(): ?string
    {
        $this->resultsDirRefusal = '';
        $dir = self::resultDirPath();

        if (is_link($dir)) {
            // Never write results through a symlink we did not create.
            $this->resultsDirRefusal = "results path {$dir} is a symlink; refusing to use it";
            return null;
        }

        if (is_dir($dir)) {
            $error = $this->defaultOwnershipCheck($dir);
            if ($error !== null && $error !== '') {
                $this->resultsDirRefusal = $error;
                return null;
            }
        } elseif (!@mkdir($dir, 0700) && !is_dir($dir)) {
            $this->resultsDirRefusal = "cannot create results directory {$dir}";
            return null;
        }

        // mkdir()'s mode argument is masked by the process umask; chmod makes
        // the 0700 intent absolute — then verify, refusing on any doubt.
        if (!@chmod($dir, 0700)) {
            $this->resultsDirRefusal = "cannot enforce mode 0700 on results directory {$dir}";
            return null;
        }
        clearstatcache(true, $dir);
        $mode = @fileperms($dir);
        if ($mode === false || ($mode & 0777) !== 0700) {
            $this->resultsDirRefusal = "results directory {$dir} is not private (mode 0700)";
            return null;
        }

        // once-S44 (php-dup-finder-once-048): the directory is private and
        // ours — arm the liveness claim inside it before anything else
        // can answer a request. Fail-closed like every other leg: a serve
        // that cannot prove its own death-path liveness refuses startup
        // instead of leaving the next serve (or S71's sweep) to guess.
        if (!$this->claimServePidFile($dir)) {
            return null;
        }

        return $dir;
    }

    /**
     * Write and flock the daemon-liveness pid file inside `$dir`
     * ({@see self::SERVE_PID_FILE}) — {@see prepareResultsDir()} calls
     * this as its last leg, so the directory is already proven private.
     *
     * Returns true when the claim governs (this process holds the lock,
     * or this same process already holds it from an earlier instance),
     * false with {@see $resultsDirRefusal} set when startup must refuse.
     *
     * The claim order is load-bearing: flock FIRST, content SECOND. A
     * sweep-side probe can therefore never see a written pid file whose
     * writer had not already locked it — "file present, lock free,
     * content is the dir's pid" is an exact dead-proof, while a live
     * daemon mid-claim either carries no content yet or already holds
     * the lock the probe is trying to take.
     *
     * No process-lifetime claim registry: one phpunit process runs many
     * ServeCommand instances over the same pid-derived results directory,
     * but the kernel makes the second instance's flock(LOCK_NB) fail with
     * the FIRST instance still truthfully the owner — the owner-is-this-pid
     * accept below resolves that in-process overlap without ever sharing a
     * stream between instances (a shared fd would let whichever release
     * lands first close the other's still-advertised lock).
     */
    private function claimServePidFile(string $dir): bool
    {
        $path = $dir . '/' . self::SERVE_PID_FILE;

        $handle = @fopen($path, 'c+');
        if ($handle === false) {
            $this->resultsDirRefusal = "cannot open the serve pid file {$path}";
            return false;
        }
        if (!@chmod($path, 0600)) {
            @fclose($handle);
            $this->resultsDirRefusal = "cannot enforce mode 0600 on the serve pid file {$path}";
            return false;
        }

        if (@flock($handle, LOCK_EX | LOCK_NB)) {
            $pid = (string)getmypid();
            @ftruncate($handle, 0);
            if (@fwrite($handle, $pid . "\n") !== strlen($pid) + 1 || !@fflush($handle)) {
                @flock($handle, LOCK_UN);
                @fclose($handle);
                $this->resultsDirRefusal = "cannot write the serve pid file {$path}";
                return false;
            }
            $this->pidFileHandle = $handle;
            return true;
        }

        // The lock is held by another open file description. The path
        // embeds getmypid(), so the holder can only be this same process
        // (an earlier ServeCommand instance still alive in the run — the
        // kernel gives no two live processes one pid, and PHP's
        // FD_CLOEXEC bars a spawn from inheriting the fd anyway). Read the
        // owner's pid and judge: ours, accept without taking a second
        // handle (the true owner's release governs); anything else, the
        // claim cannot be trusted, refuse.
        $owner = trim((string)@file_get_contents($path));
        @fclose($handle);
        if ($owner === (string)getmypid()) {
            $this->pidFileHandle = null; // the lock's real owner governs
            return true;
        }
        $this->resultsDirRefusal = "results directory {$dir} carries a pid file locked by pid "
            . $owner . " while this process is pid " . getmypid() . '; refusing to share it';
        return false;
    }

    /**
     * Release this instance's pid-file claim: unlock and close the stream
     * THIS instance opened (idempotent; an inherited accept carries no
     * handle and releases nothing, since the kernel drops the lock with
     * its owner anyway). cleanupWorker() runs this first so the shutdown
     * sweep's rmdir is never racing a file this process still has open.
     */
    private function releaseServePidFile(): void
    {
        $handle = $this->pidFileHandle;
        $this->pidFileHandle = null;
        if ($handle !== null) {
            @flock($handle, LOCK_UN);
            @fclose($handle);
        }
    }

    /**
     * The flock-based dead-proof over one results directory (once-S44) —
     * the oracle {@see sweepStaleResultsDirs()} runs in front of the
     * legacy pid vote, and the public reuse point for once-S97's
     * stale-socket window (pair it with the directory path derived from
     * {@see self::RESULTS_DIR_PREFIX} + the socket path's pid).
     *
     * Returns true when a pid file exists, its flock is FREE, and its
     * content names the directory's pid — the writer died (the kernel
     * released the lock on every death path, `kill -9` included) and pid
     * reuse cannot fake that verdict. Returns false when the flock is
     * HELD — a live serve owns this directory and no posix_kill answer
     * may outvote it. Returns null when the directory carries no usable
     * oracle (pre-S44 leftover, empty content mid-claim, unreadable
     * file): the caller falls back to {@see pidStillAlive()}, so the
     * sweep may miss cleanup, never misfire a deletion.
     *
     * Any lock this probe takes is released before returning — the sweep
     * deletes the file, it never claims it.
     */
    public static function pidFileDeathProof(string $dir, int $dirPid): ?bool
    {
        $path = $dir . '/' . self::SERVE_PID_FILE;
        if ($dirPid <= 0 || !is_file($path)) {
            return null;
        }
        $handle = @fopen($path, 'c+');
        if ($handle === false) {
            return null;
        }
        if (!@flock($handle, LOCK_EX | LOCK_NB)) {
            @fclose($handle);
            return false; // held: a live daemon owns this directory
        }
        clearstatcache(true, $path);
        $content = trim((string)@file_get_contents($path));
        @flock($handle, LOCK_UN);
        @fclose($handle);

        // A free lock only proves death once the claim ever COMPLETED:
        // empty or non-numeric content means the writer died between
        // opening and writing — no verdict is available, so answer null
        // and let the legacy pid vote decide. Completed content naming a
        // FOREIGN pid inside this pid-named directory is an anomaly no
        // sweep may delete into: that's the false ("do not touch") side.
        if ($content === '' || !ctype_digit($content)) {
            return null;
        }

        return (int)$content === $dirPid;
    }

    /**
     * Reason the last {@see prepareResultsDir()} returned null ('' if none).
     */
    public function resultsDirRefusal(): string
    {
        return $this->resultsDirRefusal;
    }

    /**
     * Real ownership check: an existing results directory must belong to
     * this process's own user or startup is refused. Fail-closed: an
     * unreadable owner counts as foreign. The only seam here supplies the
     * owner uid ({@see $ownerProbe}) — the comparison and both refusal
     * messages run unseamed, so tests pin the load-bearing arm itself.
     */
    private function defaultOwnershipCheck(string $dir): ?string
    {
        $probe = $this->ownerProbe;
        $owner = $probe !== null ? ($probe)($dir) : @fileowner($dir);
        if ($owner === false || $owner === null) {
            return "cannot stat the owner of results directory {$dir}";
        }
        if ($owner !== getmyuid()) {
            return "results directory {$dir} is owned by uid {$owner}, not this process (uid "
                . getmyuid() . '); refusing to adopt a foreign directory';
        }
        return null;
    }

    /**
     * The startup exposure notice (once-S71; widened by once-S49) — pure,
     * so the exact sentences are unit-pinned and docs/SERVER.md can quote
     * them verbatim. It keys on the server's POSTURE, not on token
     * presence: the text is silent ONLY when the bind is both authenticated
     * (a real `--token`) and confined (a non-empty `--serve-root`).
     *
     * The honesty the findings asked for comes in two arms:
     * - tokenless (once-S71; consequence added by once-S50, once-118):
     *   "keep it local" historically meant "reachable by every user on
     *   this machine" — unauthenticated reach is named, and the naming
     *   now states what reach buys: `GET /api/jobs` enumerates every
     *   retained job id, and each id feeds `GET /api/jobs/{id}/result`,
     *   so for a local caller reach into the daemon is read of every
     *   result this uid produced;
     * - tokened-but-unconfined (once-S49, once-116): an empty `--serve-root`
     *   disables path confinement for EVERY caller, so `--bind-public
     *   --token X --serve-root ''` lets any token holder scan any path this
     *   uid can read. A token authenticates; it does not confine — and the
     *   old early-exit on token presence booted exactly that posture in
     *   silence, which is the bug this step closes.
     *
     * The method name stays `tokenlessExposureNotice` because docs/SERVER.md
     * and the sweep/startup source-order pins reference it verbatim.
     */
    public static function tokenlessExposureNotice(?string $token, string $serveRoot): string
    {
        $tokened = $token !== null && $token !== '';
        if ($tokened && $serveRoot !== '') {
            return '';
        }

        $confine = $serveRoot === ''
            ? 'scans are NOT confined (--serve-root is empty: any path this uid can read is scannable)'
            : 'scans are confined to serve root ' . $serveRoot;

        if ($tokened) {
            return 'SECURITY: serving with --token but an empty --serve-root — the token '
                . 'authenticates callers, it does not limit what they scan: ' . $confine . '. '
                . 'Pass a non-empty --serve-root to keep scans inside one tree. See '
                . 'docs/SERVER.md, "Security".';
        }

        return 'SECURITY: serving without --token — every user on this machine can reach this '
            . 'server unauthenticated (loopback confines the network, not the other users), '
            . 'and reach is read: GET /api/jobs enumerates every retained job id, and each '
            . 'listed id opens GET /api/jobs/{id}/result — the full result bytes this uid '
            . 'produced; ' . $confine . '. Pass --token to require a bearer header on every '
            . 'route, or run behind a proxy that authenticates. See docs/SERVER.md, "Security".';
    }

    /**
     * Startup hygiene for the pid-derived results directories (once-S71):
     * the shutdown sweep only ever fires for processes that reach it, so
     * a crashed or `kill -9`'d serve strands `/tmp/phpdup-results-<pid>`
     * with its 0600 result files forever. Before binding, this method
     * removes the directories of this uid whose owning process is
     * provably dead — since once-S44 the serve.pid flock is the FIRST
     * dead-proof (exact under pid reuse, the one case the raw pid vote
     * can lie about), the legacy liveness vote its fallback — and
     * returns the number of directories fully removed.
     *
     * Containment law, deliberately as tight as the shutdown sweep's:
     * only `RESULTS_DIR_PREFIX<digits>` names are considered; this
     * process's own directory, symlinks, foreign-owned or unstatable
     * directories, and anything with a live pid are skipped untouched;
     * inside a dead directory only plain files are unlinked (a stray
     * subdirectory is never ours to delete — it makes the rmdir fail,
     * and a directory we could not fully remove is NOT counted). With no
     * pid-liveness oracle (no ext-posix and no /proc) nothing can be
     * proven dead, so nothing is removed: the sweep may miss cleanup,
     * never misfire a deletion.
     */
    public function sweepStaleResultsDirs(?string $tempDir = null): int
    {
        $tempDir ??= sys_get_temp_dir();
        $candidates = glob($tempDir . '/' . self::RESULTS_DIR_PREFIX . '*');
        if ($candidates === false) {
            return 0;
        }

        $ownPid = getmypid();
        $removed = 0;
        foreach ($candidates as $path) {
            if (preg_match(self::RESULTS_DIR_PATTERN, basename($path), $digits) !== 1) {
                continue; // not a results directory — a foreign name sharing the prefix
            }
            $pid = (int)$digits[1];
            if ($pid === $ownPid) {
                continue; // ours: prepareResultsDir adopted it, cleanupWorker owns its removal
            }
            if (is_link($path) || !is_dir($path)) {
                continue; // never traverse or delete through a symlink
            }
            if (!$this->staleDirOwnedByUs($path)) {
                continue; // another uid's tree (or unstatable): not ours to touch
            }
            // once-S44 (php-dup-finder-once-048): the flock dead-proof is
            // consulted BEFORE the legacy pid vote, because it is the
            // only oracle that survives pid reuse in either direction.
            // A HELD lock is the strongest alive-vote available — a live
            // serve owns the directory, full stop. An acquirable lock on
            // a file that names this directory's pid is exact death — the
            // kernel released it on the owner's last close, whatever a
            // reused pid number now claims. Only when the directory
            // carries no usable claim (a pre-S44 leftover, or a file
            // caught mid-claim with no content) does the sweep fall back
            // to pidStillAlive(), preserving the S71 posture verbatim:
            // may miss cleanup, never misfire a deletion.
            $deathProof = self::pidFileDeathProof($path, $pid);
            if ($deathProof === false) {
                continue; // the flock is held: a live serve owns this tree
            }
            if ($deathProof === null && self::pidStillAlive($pid)) {
                continue; // no claim here: the legacy live-pid vote governs
            }
            if (self::removeDeadResultsDir($path)) {
                $removed++;
            }
        }

        return $removed;
    }

    /**
     * Ownership gate for the startup sweep, riding the SAME seam as
     * {@see defaultOwnershipCheck()}: the probe supplies the owner uid,
     * the comparison is unseamed, and unstatable counts as foreign
     * (fail-closed — the sweep skips what it cannot prove is ours).
     */
    private function staleDirOwnedByUs(string $dir): bool
    {
        $probe = $this->ownerProbe;
        $owner = $probe !== null ? ($probe)($dir) : @fileowner($dir);

        return $owner !== false && $owner !== null && $owner === getmyuid();
    }

    /**
     * Is this pid in use? `posix_kill(0)` answers for any uid — a foreign
     * live process yields EPERM, which still means "alive" (the
     * conservative direction for a deletion gate). Falls back to Linux's
     * /proc; with neither oracle available, every pid is treated as alive
     * so the sweep becomes a no-op rather than an unverified deletion.
     */
    private static function pidStillAlive(int $pid): bool
    {
        if ($pid <= 0) {
            return true; // digits but no plausible pid: never risk the delete
        }
        if (function_exists('posix_kill')) {
            return @posix_kill($pid, 0) === true;
        }
        if (is_dir('/proc')) {
            return is_dir('/proc/' . $pid);
        }

        return true;
    }

    /**
     * Remove a proven-dead, proven-ours results directory. Same rule as
     * the shutdown sweep: unlink only plain files, never recurse, and let
     * a stray subdirectory defeat the rmdir — the honest false answer
     * that keeps it out of the removed count.
     */
    private static function removeDeadResultsDir(string $dir): bool
    {
        $entries = @scandir($dir);
        if ($entries === false) {
            return false;
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (!is_dir($path) || is_link($path)) {
                @unlink($path);
            }
        }

        return @rmdir($dir) === true;
    }
}
