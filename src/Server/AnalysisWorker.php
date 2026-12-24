<?php
declare(strict_types=1);

namespace Phpdup\Server;

use JsonException;
use Phpdup\Cli\Config;
use Phpdup\Cli\ConfigLoader;
use Phpdup\Pipeline\CacheTrustGate;
use Phpdup\Pipeline\DebugLogger;
use Phpdup\Pipeline\PipelineFactory;
use Phpdup\Pipeline\PipelineState;
use Phpdup\Reporting\JsonReporter;
use Phpdup\Util\Framing;
use Phpdup\Util\Json;
use Symfony\Component\Console\Output\NullOutput;

/**
 * Background worker subprocess that processes analysis jobs from a Unix socket.
 *
 * Wire protocol (all messages newline-terminated):
 *   - Received: RUN <jobId> <configJson>\n
 *   - Sent the moment the frame is admitted (BEFORE the job runs):
 *     OK <jobId>\n — the ACCEPT-ack (shell-032). It reports admission,
 *     not completion; the job is still about to run.
 *   - Sent when the frame cannot be admitted at all (bad id, oversize,
 *     malformed/invalid JSON, refused keys, path escape, mistyped
 *     `exact_only`):
 *     FAIL <jobId|0> <error>\n — no accept-ack, nothing written or run.
 *   - Sent when a job is admitted and accepted but then fails during the
 *     pipeline or while publishing its result:
 *     ERR <jobId> <error>\n — advisory; the dispatcher that already read
 *     the accept-ack closes the socket, so a real server learns of this
 *     failure from the result file's absence past its deadline, not from
 *     this frame (the socketpair unit harness reads it because it drives
 *     the handler inline).
 *
 * Completion is signalled by the result file `<result-dir>/<jobId>.json`
 * ATOMICALLY appearing (temp write + size-verified rename), never by a
 * post-work socket line — the historic bug this leg fixes was the server
 * blocking on an after-the-fact `OK` and false-failing any job slower than
 * its ack timeout while the worker silently produced the result anyway.
 * Since once-S46 the appearance itself is trustworthy: the temp must have
 * received every byte (write count AND on-disk size) before the rename, so
 * a partial stream can never publish a partial result as truth, and the
 * incoming RUN frame is only complete once its newline sentinel was
 * consumed — a buffer ending at the peer's EOF is refused loudly with its
 * byte count, never silently run or silently dropped (php-dup-finder-once-050).
 *
 * The received line is size-bounded by {@see AnalysisWorker::MAX_REQUEST_BYTES};
 * a frame past the cap answers {@see AnalysisWorker::REQUEST_TOO_LONG_ACK}
 * without the worker ever buffering the endless line whole.
 *
 * The worker is spawned by ServeCommand as
 * `bin/phpdup-worker <socket> <result-dir> <serve-root>` — the serve root is a
 * REQUIRED third argument (sh-31) — and runs the full
 * analysis pipeline using the same stages as the CLI command.
 *
 * RUN-frame admission (enumerated — the frame accepts exactly these fields):
 *   - `<jobId>` (frame token): must match {@see AnalysisWorker::JOB_ID_PATTERN},
 *     the queue's own mint shape (`JobQueue::enqueue()` produces
 *     `bin2hex(random_bytes(8))` — 16 lowercase hex chars). The id names the
 *     result file inside the results directory, so a non-conforming id
 *     (`../..` traversal, NULs, slashes) is refused with an error ack before
 *     anything is written or run — a hand-fed frame can never escape the
 *     results directory. The raw id is never echoed back into the ack either;
 *     refusals answer `FAIL 0 invalid job id` so a crafted id can never split
 *     the line-based wire protocol.
 *   - `paths` (required): non-empty list of relative paths, re-validated by
 *     the worker against its spawn-time serve root via
 *     {@see Application::scanPathsError()} — defence in depth: even a frame
 *     that bypassed HTTP admission cannot scan outside the root.
 *   - `ml_pair_url` (refused): explicit {@see Application::REFUSED_PAYLOAD_KEYS}
 *     gate — the shared list HTTP admission mirrors on `POST /jobs`, so the
 *     field is refused at both layers from one source of truth.
 *     An ML pair-scoring endpoint must never be pointed at a remote by a job
 *     payload; ML-URL admission stays on the CLI/config path behind
 *     MlClient::isAllowedUrl()'s fail-closed validation gate.
 *   - `exact_only` (optional bool, once-065): the clustering posture key
 *     `POST /analyze`/`POST /jobs` admit at the HTTP layer — shape-gated by
 *     the shared {@see Application::exactOnlyViolation()} (a present
 *     non-boolean refuses the frame with FAIL, never a silent coercion) and
 *     consumed via {@see Application::exactOnlyPosture()}: absent or false
 *     runs the full near-duplicate analysis (the report every transport
 *     promises), true short-circuits to exact hash matches like the CLI's
 *     `--exact-only`. Both transports read it from the same payload bytes,
 *     so sync and async results never differ by route.
 *   - All other keys are ignored: the worker builds its run solely from
 *     `paths` plus the optional `exact_only` posture and never consumes the
 *     raw frame array any further.
 *
 * Before any of that, the read itself is bounded (shell-049): the raw
 * socket line may not exceed {@see AnalysisWorker::MAX_REQUEST_BYTES}
 * bytes — the {@see Application::MAX_BODY_BYTES} HTTP ceiling every
 * admitted frame already respects, plus generous headroom for the
 * `RUN <jobId> ` prefix — so a peer wired straight to the socket can
 * not make the worker buffer a single endless line.
 *
 * A poisoned frame never kills the worker: every per-client handler is
 * wrapped so the loop keeps serving the next dispatch.
 *
 * A STALLED client cannot pin that serial loop either (once-S30,
 * php-dup-finder-once-054 — the worker-side counterpart of the serve
 * layer's f40/shell-S04 deadline math): every accepted socket is armed
 * with a per-read deadline ({@see self::CLIENT_READ_TIMEOUT_MS}), set at
 * the accept site AND re-armed by the frame reader itself so even the
 * inline-driven handler carries the budget. The deadline restarts on
 * every arriving chunk, so a slow-but-live dispatcher is never cut off
 * mid-frame while a silent one is released within the budget the Framing
 * contract promises ("serve always answers within budget" restored on
 * this channel). Since shell-S04 (php-dup-finder-shell-002) the worker
 * mirrors the serve tier's full TWO-BOUND posture: while no byte at all
 * has arrived the connection rides a short first-byte grace
 * ({@see self::CLIENT_FIRST_BYTE_TIMEOUT_MS}, the mirror of the serve
 * layer's constant), so a silent slow-loris hold costs the serial loop
 * 500 ms, not one read budget; the first arriving byte hands over to the
 * per-read window, which still restarts on every later chunk. A read
 * ending on the deadline rather than on the peer's
 * EOF is a STALL: the connection closes and the streak counts it. Once
 * {@see self::CONSECUTIVE_TIMEOUT_LIMIT} stalls land back to back with no
 * completed dispatch between them, the reaper ends the loop through the
 * same single exit funnel as every other death path (socket file
 * released; the daemon's next dispatch then meets a LOUD rejection at a
 * dead name — dispatch refused, never a silent pin) instead of queueing
 * onto a worker that answers nobody. The reaper is the LAST defense,
 * never the accept path: one staller is traffic, the deadline heals it,
 * and the loop keeps serving.
 *
 * Lifecycle (shell-016): the worker is a child of `phpdup serve`, and a
 * dead parent must not leave it looping forever. The kernel reparents a
 * child the instant its parent dies, so one poll per loop iteration
 * (bound by the 5 s accept timeout) comparing the current parent pid to
 * the spawn-time one is one detection leg. Since E-34
 * (php-dup-finder-once-093) the SAME verdict is consulted INSIDE the job:
 * {@see self::executeJob()} pumps the cooperative generator and reads
 * {@see self::parentHasDied()} on every stage pulse, so a long-running
 * stage no longer burns past the daemon's death — the first pulse that
 * sees the flip cancels the run's {@see \Phpdup\Pipeline\PipelineState}
 * (the fleet's once-S166 cancellation vocabulary), the stages wind down
 * at their own poll sites and skip ahead, and the partial run NEVER
 * publishes (advisory ERR frame; the result file's absence is the
 * server-side failure signal, once-S46). It is not the only one: the
 * spawn runs through an `sh -c` wrapper, so the worker's direct parent
 * is that shell — a hard-killed daemon reparents the SHELL, not the
 * worker. ServeCommand therefore hands its own pid to the child
 * environment (PHPDUP_SERVE_PID — neither wire nor argv), and the poll
 * also treats `kill(pid, 0)` failure of that pid as daemon death. On
 * either leg the worker closes shop and unlinks its own socket file —
 * the parent's cleanup handler will never run for it. Where both reads
 * are unresolvable (no ext-posix, no env token, spawned under init) the
 * check degrades to a deliberate no-op instead of guessing, the same
 * posture WorkerPool takes without pcntl_fork. No wire change: the
 * checks read only the worker's own process-table view.
 *
 * Death paths (once-S44, php-dup-finder-once-048) tighten that lifecycle
 * into one funnel: run()'s loop ends via the watchdog above, via a
 * stop() (the bin entry's installed SIGINT/SIGTERM handlers turn a
 * targeted signal into a clean stop), or via an escaping throw — and
 * EVERY such exit removes this worker's socket file ({@see run()}'s
 * finally). The only death no process can clean up is SIGKILL/OOM, and
 * that leftover is classified, never trusted: setupSocket() probes a
 * pre-existing name before touching it — live listener → refuse the
 * steal loudly, stale file → reclaim and bind (the Linux EADDRINUSE
 * bind-error path that makes restart-after-kill work). ServeCommand's
 * results-directory pid file (flock, {@see \Phpdup\Cli\ServeCommand::
 * SERVE_PID_FILE}) is the daemon-side twin of the same doctrine.
 */
final class AnalysisWorker
{
    /**
     * Mint shape of a job id: exactly what {@see JobQueue::enqueue()}
     * produces (`bin2hex(random_bytes(8))` — 16 lowercase hex chars).
     * The worker validates every RUN frame against this before touching
     * the filesystem, so result-file names can never traverse out of
     * the results directory. Public: the queue-mint pin test and any
     * future dispatcher-side validation share this one source of truth.
     */
    public const JOB_ID_PATTERN = '/^[0-9a-f]{16}$/';

    /**
     * Upper bound (bytes) on one RUN frame line as read from a client
     * (shell-049).
     *
     * The config JSON carried by a frame is already capped at
     * {@see Application::MAX_BODY_BYTES} by HTTP admission; this ceiling
     * mirrors it for the worker's own socket read, so a peer connected
     * directly to the worker socket — bypassing the HTTP layer entirely —
     * can never make it buffer an arbitrarily long single line. The
     * 1024-byte headroom over the body ceiling covers the frame overhead
     * (`RUN ` + a 16-hex-char id + the field separator = 21 bytes) many
     * times over, so every frame the HTTP layer admits still passes the
     * worker's read bound untouched.
     *
     * Since once-S74 (php-dup-finder-once-089) the mirror is no longer a
     * private re-derivation of the HTTP number: the ceiling is declared
     * once in {@see Framing::MAX_LINE_BYTES} — the single ledger shared
     * by this reader and every future serve-side reader of worker lines —
     * and this constant names that ledger, so the two channels cannot
     * silently drift apart.
     *
     * Public so the cap-alignment pin test and any future dispatcher-side
     * check can tie themselves to this one source of truth; spawns that
     * need a different bound use the constructor seam.
     */
    public const MAX_REQUEST_BYTES = Framing::MAX_LINE_BYTES;

    /**
     * Ack answering a frame that tripped the read bound. `FAIL 0` carries
     * no job id — at read time none is known yet, and the raw bytes of an
     * overflowing line must never re-enter the line-based frame (the same
     * reason shell-022 refusals echo no id).
     */
    public const REQUEST_TOO_LONG_ACK = "FAIL 0 request line too long\n";

    /**
     * Per-read deadline (milliseconds) armed on every accepted client
     * (once-S30, php-dup-finder-once-054).
     *
     * stream_set_timeout bounds a SINGLE blocking read and restarts on
     * every chunk that arrives, so this budget never cuts off a live
     * dispatcher that has only half-written a RUN frame — it fires only
     * on a GAP longer than the budget. Legitimate traffic on this
     * channel is a unix-socket frame the daemon hands over in one
     * fwrite (exchangeAck writes the whole line before reading the
     * ack), so the deadline is never paid in health; 5 s mirrors the two
     * serve-facing windows already in force ({@see \Phpdup\Server\Application::DISPATCH_ACK_TIMEOUT_SECONDS}
     * and {@see \Phpdup\Cli\ServeCommand::CLIENT_READ_TIMEOUT_SECONDS}),
     * keeping one order of patience across the whole channel.
     */
    public const CLIENT_READ_TIMEOUT_MS = 5_000;

    /**
     * First-byte grace (milliseconds) armed on every accepted client
     * (shell-S04, php-dup-finder-shell-002 — the worker leg of the serve
     * tier's two-bound posture).
     *
     * The mirror of {@see \Phpdup\Cli\ServeCommand::CLIENT_FIRST_BYTE_TIMEOUT_MS}
     * (f40/shell-S04 refined by once-S43), completed on this channel:
     * while NO byte has arrived the connection rides THIS short window —
     * a half-open slow-loris client (connected, silent) is released after
     * 500 ms instead of holding the serial accept loop for one full
     * {@see self::CLIENT_READ_TIMEOUT_MS} budget per stalled connection.
     * The first byte that does arrive hands the connection to the per-read
     * deadline below (which restarts on every arriving chunk), so a
     * slow-but-live dispatcher is still never cut off mid-frame. 500 ms is
     * the same immune posture the serve tier chose: far below what a
     * healthz-shape probe budget can tolerate, far above the post-connect
     * first byte of Application's dispatcher (exchangeAck writes the whole
     * RUN frame in one leg).
     */
    public const CLIENT_FIRST_BYTE_TIMEOUT_MS = 500;

    /**
     * Consecutive stalled clients that trip the reaper (once-S30).
     *
     * One stall is traffic: the deadline releases the connection inside
     * one budget and the loop keeps serving. A run of stalls with no
     * completed dispatch between them is a wedged-dispatcher shape the
     * deadline cannot repair, so the loop exits through {@see self::run()}'s
     * single funnel instead of re-accepting the churn forever. Tests
     * drive real deadlines through {@see self::$clientReadTimeoutMs}
     * and never wait on this number.
     */
    public const CONSECUTIVE_TIMEOUT_LIMIT = 3;

    /**
     * Connect budget (seconds) for {@see self::socketHasLiveListener()}.
     * Same order as the dispatcher's connect timeout in Application
     * (`stream_socket_client(…, 1)`): a live unix listener answers a
     * connect immediately, so the whole window is spent waiting for a
     * verdict that only a wedged kernel socket could delay.
     */
    private const LISTENER_PROBE_TIMEOUT_SECONDS = 1;

    /**
     * Is a live process listening on this unix-socket path?
     *
     * once-S44 (php-dup-finder-once-048): the only question a reclaim
     * decision depends on. A stale leftover (owner died without cleanup)
     * refuses the connect with ECONNREFUSED; a live listener accepts it.
     * The probe sends nothing and closes immediately — the worker's
     * documented silent-probe posture (an empty connection names no job,
     * see {@see self::handleClient()}) makes it harmless against a live
     * worker, idle or mid-job (a busy worker simply finds a closed
     * zero-byte connection in its accept queue once the job lands).
     *
     * Public: ServeCommand's pre-spawn reclaim and any future stale-path
     * audit ride this ONE verdict instead of re-forking a second liveness
     * semantics (the once-S46 taxonomy law, applied to the lifecycle leg).
     */
    public static function socketHasLiveListener(string $path): bool
    {
        $errno = 0;
        $errstr = '';
        $probe = @stream_socket_client(
            'unix://' . $path,
            $errno,
            $errstr,
            self::LISTENER_PROBE_TIMEOUT_SECONDS
        );
        if ($probe === false) {
            // ECONNREFUSED / ENOENT / timeout: nothing live owns the name.
            return false;
        }
        @fclose($probe);
        return true;
    }

    /** @var resource|null */
    private $socket;

    private string $socketPath;

    private string $resultDir;

    /** Optional absolute path to which job scanning is confined. */
    private ?string $serveRoot;

    /** Byte bound enforced on one RUN frame line (see {@see self::MAX_REQUEST_BYTES}). */
    private int $maxRequestBytes;

    private bool $running = false;

    /**
     * Test seam for the parent-pid read used by the orphan self-exit
     * (mirrors the ServeCommand ownerProbe pattern): null uses the real
     * `posix_getppid()`; a probe feeds pids so the reparent comparison —
     * which runs unseamed — can be exercised hermetically.
     *
     * @var (callable(): int|null)|null
     */
    public $parentPidProbe = null;

    /**
     * Test seam for the result-file write (once-S46): a
     * `callable(string $tmpPath, string $bytes): int|false` replacing the
     * temp-write leg, so the failure STATUS arms (false / short count /
     * lying full count on a short file) are drivable hermetically without
     * exhausting a disk. Mirrors the {@see $parentPidProbe} pattern:
     * production never installs it (null = the real writer).
     *
     * @var (callable(string, string): int|false)|null
     */
    public $resultWriter = null;

    /**
     * Test seam for the accepted-client read deadline in milliseconds
     * (once-S30): null rides {@see self::CLIENT_READ_TIMEOUT_MS}; an
     * integer arms real sub-second deadlines so the stall/reaper pins
     * exercise the actual socket layer within milliseconds instead of
     * waiting on the production budget. Mirrors the {@see $parentPidProbe}
     * pattern: production never installs it.
     */
    public ?int $clientReadTimeoutMs = null;

    /**
     * Test seam for the accepted-client FIRST-BYTE grace in milliseconds
     * (shell-S04): null rides {@see self::CLIENT_FIRST_BYTE_TIMEOUT_MS};
     * an integer arms a real sub-second window so the grace pins exercise
     * the actual socket layer within milliseconds. Mirrors the serve
     * layer's own {@see \Phpdup\Cli\ServeCommand::$firstByteTimeoutMs}
     * seam and the {@see $clientReadTimeoutMs} pattern: production never
     * installs it.
     */
    public ?int $clientFirstByteTimeoutMs = null;

    /**
     * sh-26 (shell-028): counter seam — one increment per allocator-reclaim
     * beat run after an executed job (success, ERR and abort alike).
     * Production never reads it; the pins assert the cadence without any
     * timing asserts. Mirrors the {@see $parentPidProbe} discipline.
     */
    public int $interJobGcBeats = 0;

    /**
     * Test seam for the IN-JOB parent-death read consulted on every stage
     * pulse while a job runs (E-34, php-dup-finder-once-093): null rides
     * the real watchdog {@see self::parentHasDied()}; a callable owns the
     * "is this job dead?" read so pins can flip the verdict MID-JOB and
     * inspect the live state at the flip site (the seam receives the
     * run's PipelineState). Mirrors the {@see $parentPidProbe}
     * discipline: the seam overrides the READ only — the cancel call, the
     * stages' cooperative wind-down, and the publish refusal stay
     * unseamed. Production never installs it.
     *
     * @var (callable(PipelineState): bool)|null
     */
    public $jobDeathProbe = null;

    /** Parent pid captured at run() start; null = unresolvable (check disabled). */
    private ?int $spawnParentPid = null;

    /** Owning daemon's pid from the spawn env (shell-016); null = leg disabled. */
    private ?int $servePid = null;

    /**
     * Stalled-client streak driving the once-S30 reaper. Any completed
     * dispatch (or non-stall release: EOF probe, cap flood, refusal)
     * resets it — only deadline firings count, and only back-to-back.
     */
    private int $consecutiveTimeouts = 0;

    /**
     * @param string      $socketPath      Path to the Unix socket to listen on.
     * @param string      $resultDir       Directory where result files are written.
     * @param string|null $serveRoot       Serve root jobs are confined to. The entry point
     *                                     requires the third argument — the worker never
     *                                     starts unconfined (sh-31); null exists for
     *                                     in-process test construction only.
     * @param int|null    $maxRequestBytes Override for {@see self::MAX_REQUEST_BYTES};
     *                                     null keeps the production cap. The seam exists
     *                                     so tests can drive the overflow path over a
     *                                     socketpair without pushing megabytes.
     * @param int|null    $servePid        Pid of the owning `phpdup serve` process
     *                                     (shell-016, from the spawn env); null or a
     *                                     non-positive value disables the direct
     *                                     daemon-liveness leg, leaving the reparent
     *                                     belt — the posture of manual dev spawns.
     */
    public function __construct(
        string $socketPath,
        string $resultDir,
        ?string $serveRoot = null,
        ?int $maxRequestBytes = null,
        ?int $servePid = null
    ) {
        if ($maxRequestBytes !== null && $maxRequestBytes < 1) {
            throw new \InvalidArgumentException('maxRequestBytes must be a positive byte count');
        }
        $this->socketPath = $socketPath;
        $this->resultDir = $resultDir;
        $this->serveRoot = $serveRoot;
        $this->maxRequestBytes = $maxRequestBytes ?? self::MAX_REQUEST_BYTES;
        $this->servePid = ($servePid !== null && $servePid > 0) ? $servePid : null;
    }

    /**
     * Run the worker main loop, accepting and processing jobs.
     *
     * Blocks until the socket is closed, an unrecoverable error occurs,
     * the spawning `phpdup serve` parent dies (shell-016 — checked at
     * the top of every iteration, so one idle accept timeout is the
     * worst-case exit latency), or the once-S30 reaper sees
     * CONSECUTIVE_TIMEOUT_LIMIT stalled clients in a row (the serial
     * loop's answer to a dispatcher that pins connections instead of
     * using them).
     */
    public function run(): void
    {
        $this->setupSocket();

        try {
            $this->running = true;
            $this->spawnParentPid = $this->currentParentPid();
            $this->consecutiveTimeouts = 0;

            while ($this->running) {
                if ($this->parentHasDied()) {
                    // The serve parent died (the kernel reparented us the
                    // moment it did): quit instead of looping forever as
                    // an orphan — the socket file goes with the exit, the
                    // parent's cleanupWorker() can no longer remove it.
                    $this->running = false;
                    break;
                }
                $client = @stream_socket_accept($this->socket, 5);
                if ($client === false) {
                    continue;
                }
                // once-S30 (php-dup-finder-once-054): the accepted socket
                // is armed with its read deadline HERE, before the handler
                // ever touches it — a client that connects and falls
                // silent is released inside one budget instead of parking
                // the serial accept loop forever.
                $this->applyReadDeadline($client);
                $stalled = false;
                try {
                    $stalled = $this->handleClient($client);
                } catch (\Throwable) {
                    // Belt-and-braces: handleClient is self-contained, but a
                    // transport-level failure must never take the loop down.
                } finally {
                    @fclose($client);
                }
                if (!$stalled) {
                    $this->consecutiveTimeouts = 0;
                    continue;
                }
                if (++$this->consecutiveTimeouts < self::CONSECUTIVE_TIMEOUT_LIMIT) {
                    continue;
                }
                // The reaper (once-S30): CONSECUTIVE_TIMEOUT_LIMIT stalls
                // in a row, with no completed dispatch between them, is a
                // wedged-dispatcher shape the deadline alone cannot heal.
                // Exit through the same funnel as every other death path
                // (running=false → the finally below releases the socket
                // file), so the daemon's next dispatch meets a loud
                // refused connect at a dead name instead of queueing
                // onto a pinned worker.
                $this->running = false;
                break;
            }
        } finally {
            // once-S44 (php-dup-finder-once-048): ONE exit funnel for every
            // loop-completing death path. Whatever ended the loop — the
            // orphan watchdog above, a stop() (the bin entry's SIGINT/
            // SIGTERM handlers, or any harness calling stop()), or a
            // throw escaping an iteration — the socket file never
            // outlives the only process that can answer it. A SIGKILL'd
            // worker reaches no funnel (no handler can run); that
            // leftover is what setupSocket()'s probe-then-reclaim leg
            // classifies on the next bind, never silently stolen from a
            // live listener.
            $this->releaseSocket();
        }
    }

    /**
     * Stop the worker gracefully.
     */
    public function stop(): void
    {
        $this->running = false;
    }

    /**
     * Current parent pid, or null when it cannot be resolved (no
     * ext-posix). The {@see $parentPidProbe} seam overrides the real read
     * only — the comparison in {@see parentHasDied()} stays unseamed.
     */
    private function currentParentPid(): ?int
    {
        $probe = $this->parentPidProbe;
        if ($probe !== null) {
            return $probe();
        }

        return function_exists('posix_getppid') ? posix_getppid() : null;
    }

    /**
     * True once the owning daemon is gone: either its env-carried pid
     * stopped existing, or this process was reparented away from its
     * spawn-time parent.
     *
     * The daemon-pid leg is the one that matters through the real spawn
     * chain (the worker's direct parent is the `sh -c` wrapper, which
     * keeps waiting even after the daemon dies). The reparent leg is the
     * belt: it covers manual/dev spawns (no env token), a wrapper killed
     * out from under the worker, and the pid's death before the OS ever
     * releases it — a ZOMBIE daemon still answers `kill(pid, 0)`, so
     * only the un-reaped-parent window leans on reparenting, and the
     * kernel reparents at death, not at reap, so the two legs together
     * never depend on the reap. Pid reuse in the daemon-pid slot is a
     * bounded-theoretical false-alive at worst: pid_max cycles dwarf any
     * orphan's lifetime, and the reparent leg plus ServeCommand's own
     * bounded tree reap are already in front of it.
     *
     * Fail-open by design: unresolvable reads (no ext-posix), a missing
     * env token, or a worker spawned directly under init all disable the
     * affected leg — looping on is the honest answer, never a
     * speculative self-kill.
     */
    private function parentHasDied(): bool
    {
        $servePid = $this->servePid;
        if ($servePid !== null && function_exists('posix_kill') && !@posix_kill($servePid, 0)) {
            return true;
        }

        $spawn = $this->spawnParentPid;
        if ($spawn === null || $spawn <= 1) {
            return false;
        }

        $current = $this->currentParentPid();

        return $current !== null && $current !== $spawn;
    }

    /**
     * One stage pulse's verdict: has the job's owning daemon died? The
     * production posture IS the loop watchdog — the exact same
     * un-seamed {@see parentHasDied()} legs (daemon-pid liveness, then
     * the reparent belt). The {@see $jobDeathProbe} seam overrides only
     * this READ (mirroring the parentPidProbe pattern) so pins can flip
     * the verdict mid-job; the cancel call and the publish refusal that
     * consume the verdict are never routed through the seam.
     */
    private function jobIsDead(PipelineState $state): bool
    {
        $probe = $this->jobDeathProbe;
        if ($probe !== null) {
            return $probe($state);
        }

        return $this->parentHasDied();
    }

    /**
     * Remove the socket file this worker created, at the single exit
     * funnel of {@see run()} (once-S44): whichever path ended the loop,
     * the parent's cleanup unlink may never run for this file — leaving
     * it means the next pid-reusing serve false-reads it as a ready
     * worker, and no /tmp sweep knows this name.
     */
    private function releaseSocket(): void
    {
        if ($this->socketPath !== '' && file_exists($this->socketPath)) {
            @unlink($this->socketPath);
        }
    }

    /**
     * Arm the per-read deadline on an accepted client (once-S30). The
     * seconds + microseconds split mirrors the serve layer's own deadline
     * math (shell-007), so a sub-second test seam survives without being
     * rounded away; the budget restarts on every subsequent read, which
     * is exactly why a live-but-slow peer needs no further rescue.
     *
     * @param resource $client
     */
    private function applyReadDeadline($client): void
    {
        $ms = $this->clientReadTimeoutMs ?? self::CLIENT_READ_TIMEOUT_MS;
        if ($ms < 1) {
            throw new \InvalidArgumentException('clientReadTimeoutMs must be a positive millisecond count');
        }
        stream_set_timeout($client, intdiv($ms, 1000), $ms % 1000 * 1000);
    }

    /**
     * Resolve the first-byte grace for this worker (shell-S04): the seam
     * value when installed, else the production window. A non-positive
     * seam is a programming error named at the use site, mirroring the
     * read-deadline posture above — validation lives HERE, at the seam
     * read, not scattered into the two call sites (select window and
     * arithmetic) that consume the parts.
     */
    private function firstByteDeadlineMs(): int
    {
        $ms = $this->clientFirstByteTimeoutMs ?? self::CLIENT_FIRST_BYTE_TIMEOUT_MS;
        if ($ms < 1) {
            throw new \InvalidArgumentException('clientFirstByteTimeoutMs must be a positive millisecond count');
        }

        return $ms;
    }

    /**
     * True when the last read on `$client` ended because the deadline
     * fired (once-S30). An EOF close raises `eof`, NOT `timed_out`, so
     * the probe and refuse legs keep their historic traffic posture.
     * Mirrors the serve layer's helper of the same name (shell-007).
     *
     * @param resource $client
     */
    private static function readTimedOut($client): bool
    {
        return stream_get_meta_data($client)['timed_out'] === true;
    }

    /**
     * Set up the Unix socket server.
     *
     * once-S44 (php-dup-finder-once-048): the historic posture was an
     * unconditional unlink-then-bind. That silently STEALS a path a live
     * worker is still listening on — the split-brain the finding names:
     * the old holder keeps serving the now-unlinked socket forever while
     * the daemon dispatches to its replacement — and it never proved the
     * removed file was actually dead. Now the existing name is classified
     * first: a live listener refuses this worker's start loudly (the
     * daemon answers with its sync-mode warning instead of a corrupted
     * async posture); a proven-dead leftover — the normal shape after
     * `kill -9`, where no cleanup could run — is reclaimed, then bound.
     * The reclaim is not decoration: on Linux a bind to a path whose name
     * exists fails with EADDRINUSE even when the file is stale, so
     * restart-after-kill works exactly because this leg removes what the
     * probe proves dead. A bind that still fails after the reclaim is
     * reported verbatim (fail-loud, no second silent-retry posture).
     *
     * once-S73 (php-dup-finder-once-146): the bind itself moved to
     * {@see self::bindPrivateSocket()} — private at birth, not private
     * after the fact — and {@see self::assertSocketPrivate()} re-checks
     * the mode from the disk before the first accept.
     */
    private function setupSocket(): void
    {
        if (file_exists($this->socketPath)) {
            if (self::socketHasLiveListener($this->socketPath)) {
                throw new \RuntimeException(
                    "A live worker is already listening on {$this->socketPath}; refusing to steal its socket"
                );
            }
            @unlink($this->socketPath);
        }

        $this->bindPrivateSocket();

        if (!chmod($this->socketPath, 0600)) {
            throw new \RuntimeException("Failed to chmod socket: {$this->socketPath}");
        }

        $this->assertSocketPrivate();
    }

    /**
     * Bind under a tightened umask so the socket inode is BORN private
     * (once-S73, php-dup-finder-once-146). Before this seam the bind ran
     * under the caller's umask: the daemon path was safe only because
     * ServeCommand::startBackgroundWorker() wraps the spawn in its own
     * umask(0o177) (shell-S39), while a manual `php bin/phpdup-worker
     * …` inherited the shell's mask — a permissive one left the socket
     * group/world-writable for the whole chmod window. The restoration is
     * finally-guarded with the same discipline as the spawn belt: any
     * worker process reaching this seam continues with exactly the umask
     * its spawner set. The belt chmod and the stat check in setupSocket()
     * stay: creation mode and on-disk mode are separate facts.
     */
    private function bindPrivateSocket(): void
    {
        $bindUmask = umask(0o177);
        try {
            $this->socket = @stream_socket_server(
                'unix://' . $this->socketPath,
                $errno,
                $errstr
            );
        } finally {
            umask($bindUmask);
        }

        if ($this->socket === false) {
            throw new \RuntimeException("Failed to create socket at {$this->socketPath}: {$errstr}");
        }
    }

    /**
     * The acceptance of once-S73 is a fact read off the disk, not from
     * the chmod return: re-stat the bound path and refuse to serve unless
     * its permission bits are exactly 0600. Fail-loud before the first
     * accept() — a socket this worker cannot guarantee private is a
     * socket it must not own (same posture as the bind refusal above).
     */
    private function assertSocketPrivate(): void
    {
        clearstatcache(true, $this->socketPath);
        $mode = @fileperms($this->socketPath);

        if ($mode === false || ($mode & 0o777) !== 0o600) {
            throw new \RuntimeException(sprintf(
                'Worker socket %s is not owner-only after bind (mode %s, expected 0600); refusing to serve',
                $this->socketPath,
                $mode === false ? 'unreadable' : sprintf('0%3o', $mode & 0o777)
            ));
        }
    }

    /**
     * Handle a connected client, processing one job request.
     *
     * Never throws: any failure is answered with a FAIL frame so the
     * dispatching application (and any future client) gets a deterministic
     * line instead of a dead worker.
     *
     * @param resource $client
     * @return bool true ONLY when the frame read ended on the deadline,
     *              or (shell-S04) the first-byte grace expired with zero
     *              bytes on the wire — the same silent release, the same
     *              once-S30 stall signal run()'s reaper counts;
     *              completed frames, every refusal arm, silent probes and
     *              the crash path all return false — the streak counts
     *              stalls, never traffic.
     */
    private function handleClient($client): bool
    {
        $jobId = '';
        try {
            // shell-049 read bound + once-S46 (php-dup-finder-once-050)
            // sentinel discipline, in one explicit scan. An unbounded fgets
            // once let a peer wired straight to the worker socket push a
            // single endless line and have it buffered whole; the cap here
            // still refuses past MAX_REQUEST_BYTES with one byte of slack.
            // stream_get_line cannot host the sentinel check itself: it
            // also stops at the peer's EOF without consuming the delimiter,
            // and its stream feof state cannot tell "delimiter consumed,
            // peer then died" from "bytes ran out mid-frame" (a completed
            // frame from an already-shutdown sender reads back flagged
            // EOF). So the frame is accumulated chunk-wise and is COMPLETE
            // ONLY ONCE the newline is actually observed. Since once-S74
            // (php-dup-finder-once-089) that chunk-wise accumulation lives
            // in {@see Framing::readLineBounded()} — the same bounded
            // primitive the serve-side line readers adopt (or will) so no
            // reader of this channel re-forks the loop and under-caps it.
            // The three early exits mirror the finding's shapes:
            //   - past-cap without sentinel  → REQUEST_TOO_LONG_ACK leg;
            //   - non-empty without sentinel → loud partial-stream refusal
            //     carrying the byte marker (the historic silent-0 trust: a
            //     frame complete but for its `\n` parsed fine, was admitted
            //     and RUN, and a dying dispatcher saw nothing back);
            //   - empty stream / read error  → deliberate silent probe
            //     posture (a connection carrying no bytes names no job).
            // once-S30: the deadline is armed HERE too. run()'s accept
            // belt covers the loop, but this handler's documented
            // inline-drive contract (socketpair unit harness) must not
            // depend on its caller — whoever drives handleClient gets
            // the same per-read budget on the frame read.
            $this->applyReadDeadline($client);
            // shell-S04 (php-dup-finder-shell-002): the serve tier's
            // two-bound posture, mirrored on this channel. While NO byte
            // has arrived the connection rides the short first-byte grace
            // — a stream_select window (the wait takes its OWN seconds +
            // microseconds bound, never a read-side timeout: unlike
            // stream_socket_recvfrom, select provably cannot outlive its
            // budget on a silent open peer). A grace expiry is released
            // exactly like readLineBounded's stalled-empty leg already
            // drops it — silently, connection closed by run()'s finally,
            // no frame written — and with the same stall verdict the
            // once-S30 reaper counts. The first byte that arrives hands
            // the connection to the inter-chunk budget armed above; that
            // budget restarts on every arriving chunk, so a slow-but-live
            // dispatcher is still never cut off mid-frame. A select ERROR
            // (false, not 0 — EINTR from stop(), a transport anomaly)
            // falls through to the armed read: the once-S30 single-bound
            // posture as the fail-open degrade, exactly as the orphan
            // watchdog degrades without ext-posix. An EOF-carrying peer
            // is readable (select says so), so the silent-probe legs —
            // half-closed or fully closed — keep their historic answers.
            $graceMs = $this->firstByteDeadlineMs();
            $graceReaders = [$client];
            $graceWrite = null;
            $graceExcept = null;
            if (@stream_select($graceReaders, $graceWrite, $graceExcept, intdiv($graceMs, 1000), ($graceMs % 1000) * 1000) === 0) {
                return true;
            }
            $frame      = Framing::readLineBounded($client, $this->maxRequestBytes);
            $buffer     = $frame['bytes'];
            $terminated = $frame['terminated'];
            if (!$terminated) {
                // once-S30 splits the two un-terminated shapes: a peer
                // that STOPPED RESPONDING raised `timed_out` — that
                // release is a STALL run()'s streak counts. A peer that
                // CLOSED (an EOF raises `eof`, never `timed_out`) keeps
                // every existing leg untouched. A stalled partial frame
                // is answered with the same loud byte marker an EOF
                // truncation always produced; only the counting is new.
                $stalled = self::readTimedOut($client);
                if ($frame['pastCap']) {
                    @fwrite($client, self::REQUEST_TOO_LONG_ACK);
                    // A flood past the cap is traffic, not a stall: it
                    // ends reads by arriving too MUCH, never by idling.
                    return false;
                }
                if ($buffer !== '') {
                    // shell-022 discipline: `FAIL 0` echoes no unvalidated token.
                    @fwrite(
                        $client,
                        'FAIL 0 incomplete RUN frame: stream ended after ' . strlen($buffer)
                            . ' bytes without the newline terminator' . "\n"
                    );
                }
                return $stalled;
            }

            $line = rtrim($buffer, "\r\n");
            if (!str_starts_with($line, 'RUN ')) {
                return false;
            }

            $rest = substr($line, 4);
            $spacePos = strpos($rest, ' ');
            if ($spacePos === false) {
                @fwrite($client, "FAIL 0 malformed request\n");
                return false;
            }

            $jobId = substr($rest, 0, $spacePos);
            $configJson = substr($rest, $spacePos + 1);

            // shell-022: the id names `<result-dir>/<id>.json`, so it is
            // checked against the queue's mint shape BEFORE any write or
            // pipeline work. `FAIL 0` answers without echoing the raw id —
            // an unvalidated token must not re-enter the line-based frame.
            if (preg_match(self::JOB_ID_PATTERN, $jobId) !== 1) {
                @fwrite($client, "FAIL 0 invalid job id\n");
                return false;
            }

            try {
                $configData = json_decode($configJson, true, 32, JSON_THROW_ON_ERROR);
            } catch (JsonException $e) {
                $this->writeFail($client, $jobId, 'invalid JSON: ' . $e->getMessage());
                return false;
            }
            if (!is_array($configData)) {
                // Scalars and null decode fine but are not job frames — reject
                // here instead of letting admitFrame's array parameter raise a
                // TypeError through the wire.
                $this->writeFail($client, $jobId, 'config JSON must decode to an object');
                return false;
            }

            /** @var array<string,mixed> $configData */
            // shell-032: admission and execution are split. Everything that
            // can be decided BEFORE running the pipeline — path confinement
            // against the spawn-time serve root, and the refused RUN-frame
            // keys — is resolved first and answered with a FAIL frame, so a
            // frame the worker would reject never gets a misleading accept.
            $admission = $this->admitFrame($configData);
            if ($admission !== null) {
                $this->writeFail($client, $jobId, $admission['error'] ?? 'frame refused');
                return false;
            }

            // Admitted: answer the ACCEPT-ack immediately, before running the
            // job. This is the whole fix — the dispatcher reads this line and
            // returns 202 without blocking on the analysis, so a job that
            // takes longer than any socket timeout is no longer mistaken for
            // a dispatch failure. Completion is the result file, not a second
            // ack.
            @fwrite($client, "OK {$jobId}\n");

            $result = $this->executeJob($configData);

            // sh-26 (shell-028): one bounded allocator-reclaim beat after
            // EVERY executed job — success, ERR and abort alike. The worker
            // is a long-lived background process pumping job after job;
            // without this its RSS ratchets toward the largest corpus it
            // ever analyzed (PHP's collector only frees cycles on its own
            // threshold beats). The beat changes no result byte.
            $this->reclaimAfterJob();

            if ($result['status'] !== 200) {
                $this->writeErr($client, $jobId, $result['error'] ?? 'job failed');
                return false;
            }
            try {
                // shell-S50 (json-venue consolidation): the record voice. The
                // result body IS the JsonReporter payload the sync serve lane
                // answers through Application::json() — and that lane has
                // substituted invalid UTF-8 path bytes since output-S19. A
                // raw-byte path in a report therefore used to fail the WHOLE
                // async job here ('failed to encode result') while the
                // identical sync request served fine: executeJob's own
                // contract promises "the same full-report bytes the HTTP
                // transport would have produced". Both transports now emit
                // one substituted, still-valid result. The ERR frame below
                // keeps naming the class substitution cannot save.
                $encoded = Json::encode($result['body']);
            } catch (JsonException $e) {
                $this->writeErr($client, $jobId, 'failed to encode result: ' . $e->getMessage());
                return false;
            }
            $publishError = $this->publishResult($jobId, $encoded);
            if ($publishError !== null) {
                // Accepted and ran, but the result never landed IN FULL. The
                // server fails it via the result-file absence-deadline; the
                // ERR frame is the socket-visible reason (with the partial
                // byte marker) for a reader that kept the connection open
                // (the unit harness).
                $this->writeErr($client, $jobId, $publishError);
            }
            // Success is the atomic appearance of `<id>.json`; no post-work
            // line is written, because the dispatcher has already left.
            return false;
        } catch (\Throwable $e) {
            // Crash-proof dispatch: a poisoned frame or an unexpected
            // pipeline error fails this job only — the worker stays alive.
            $this->writeFail($client, $jobId, 'worker error: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Write a single-line FAIL frame. The error text is stripped of line
     * breaks so a job error can never split the line-based wire protocol.
     *
     * @param resource $client
     */
    private function writeFail($client, string $jobId, string $error): void
    {
        $error = str_replace(["\r", "\n"], ' ', $error);
        @fwrite($client, "FAIL {$jobId} {$error}\n");
    }

    /**
     * Write a single-line ERR frame — the post-accept failure signal (the
     * frame was admitted and `OK` acked, then the pipeline or the result
     * publish failed). Same newline-strip discipline as
     * {@see self::writeFail()}. Best-effort: a dispatcher that already read
     * the accept-ack and closed the socket simply never sees it; the
     * authoritative signal there is the result file's absence (deadline),
     * not this line.
     *
     * @param resource $client
     */
    private function writeErr($client, string $jobId, string $error): void
    {
        $error = str_replace(["\r", "\n"], ' ', $error);
        @fwrite($client, "ERR {$jobId} {$error}\n");
    }

    /**
     * Publish a job's result atomically (shell-032) and only after the write
     * status vouches for EVERY byte (once-S46, php-dup-finder-once-050):
     * write to a sibling temp file, verify it landed whole, then rename. A
     * rename within one directory is atomic, so the server-side reconcile —
     * which treats "the file is present" as completion — can never observe a
     * half-written result and build a summary from truncated bytes. The old
     * posture accepted any non-false return: a short write (disk-full class)
     * renamed a PARTIAL file into place — under-reported results presented
     * as truth, the exact silent-success shape this finding names.
     *
     * Returns null when the complete result stands at its final name, or the
     * failure reason (carrying the partial byte marker) when it does not —
     * the temp is unlinked on every refusal path, so no litter is left and
     * no incomplete file can ever be renamed into the completion slot.
     */
    private function publishResult(string $jobId, string $encoded): ?string
    {
        $expected = strlen($encoded);
        $resultFile = $this->resultDir . '/' . $jobId . '.json';
        $tmp = $resultFile . '.tmp.' . getmypid();

        $writer = $this->resultWriter;
        $written = $writer !== null
            ? $writer($tmp, $encoded)
            : @file_put_contents($tmp, $encoded);

        if ($written === false) {
            @unlink($tmp);
            return 'failed to write result file';
        }
        if ($written !== $expected) {
            // Mid-stream death of the byte kind: the writer streamed 23 of
            // 40 records' worth of bytes and stopped without an error. A
            // partial stream is never a completion — refuse, and say how
            // partial.
            @unlink($tmp);
            return 'partial result write: ' . $written . ' of ' . $expected . ' bytes';
        }
        // The write status is checked even on a clean end: a full-count
        // return can still sit on a file whose close lost bytes (the count
        // lied while the stream ended "happily"). Verify the on-disk size of
        // the STILL-OWNED temp — no consumer can race a `.tmp` name, unlike
        // the final one — before the atomic rename hands it to the server.
        $landed = @filesize($tmp);
        if ($landed !== $expected) {
            @unlink($tmp);
            return 'partial result write: landed ' . ($landed === false ? 0 : $landed)
                . ' of ' . $expected . ' bytes';
        }
        if (!@rename($tmp, $resultFile)) {
            @unlink($tmp);
            return 'failed to write result file';
        }
        return null;
    }

    /**
     * RUN-frame admission: every check decidable before the pipeline runs.
     * Returns null when the frame is accepted, or a `{status, error}` array
     * answering the refusal. No filesystem write and no analysis happen here.
     *
     * The dispatch handler calls this directly (so the accept-ack can fire
     * only once the frame is admitted); the reflection unit pins exercise
     * this leg in isolation, without a live pipeline.
     *
     * @param array<string,mixed> $configData
     * @return array{status:int, error:string}|null
     */
    private function admitFrame(array $configData): ?array
    {
        // Defence in depth (once-001): the worker re-validates the paths
        // against its spawn-time serve root, so a job that bypassed HTTP
        // admission (or an operator feeding the socket by hand) still
        // cannot scan outside the confinement boundary.
        $violation = Application::scanPathsError($this->serveRoot, $configData['paths'] ?? null);
        if ($violation !== null) {
            return ['status' => $violation['status'], 'error' => $violation['error']];
        }

        // Refuse config fields that must never enter through the wire (see
        // class docblock; the list itself is the one HTTP `POST /jobs`
        // admission shares).
        $refused = Application::refusedPayloadKeys($configData);
        if ($refused !== []) {
            return ['status' => 400, 'error' => 'RUN frame must not set: ' . implode(', ', $refused)];
        }

        // once-065: the optional `exact_only` posture key is shape-gated by
        // the same helper the HTTP admission runs before minting a job —
        // both layers refuse a mistyped posture identically, and a frame
        // carrying it never reaches the pipeline under either reading.
        $posture = Application::exactOnlyViolation($configData);
        if ($posture !== null) {
            return ['status' => $posture['status'], 'error' => 'RUN frame ' . $posture['error']];
        }

        return null;
    }

    /**
     * Run the full analysis pipeline for an already-admitted frame.
     *
     * The state→Report seam is the shared {@see Application::buildServeReport()}
     * — the same one site the synchronous `POST /analyze` uses — so an
     * async result byte agrees with a sync one on the payload shape AND on
     * the once-S41 scan-notes threading: symlink escapes the walk
     * contained (once-S20) ride onto the Report's `scan_notes` carrier
     * here, countable at the report layer, with the JSON body
     * otherwise unchanged (`summary.scan_notes` rides the shipped 1.8 emit, E2).
     *
     * E-34 (php-dup-finder-once-093): the run is pumped stage-pulse by
     * stage-pulse, and a parent-death verdict that flips mid-run cancels
     * the state through the cooperative vocabulary and returns an abort
     * status WITHOUT publishing (the once-S46 absence contract stands
     * behind the advisory ERR frame). A live daemon drains the same
     * generator to the same final state the historic synchronous
     * {@see \Phpdup\Pipeline\Pipeline::run()} produced, so the sealed
     * once-S84 sync/async byte-parity pin is untouched by this leg.
     *
     * @param array<string,mixed> $configData
     * @return array{status:int, body?:array<string,mixed>, error?:string}
     */
    private function executeJob(array $configData): array
    {
        try {
            /** @var list<string> $paths */
            $paths = $configData['paths'];
            $config = Config::defaults($paths);
            // sh-26 (shell-028): the worker's cache posture is now warm-by-
            // default, read per job from the SERVE ROOT's phpdup.json
            // ({@see serveCachePosture()}) — the shell-S47 comment here used
            // to call it false-by-contract because this lane had no cache
            // channel at all. The gate arm is still written UNCONDITIONALLY
            // every job (no ambient flag survives a previous frame), and the
            // poisoned-in-root case rides the SAME shared venue as analyze/
            // sync-serve: a cache dir inside a scan root of the job's paths
            // is READ-refused here exactly as there (the serve wire carries
            // no trust channel, so trusted stays false by construction).
            $warm = $this->serveCachePosture();
            CacheTrustGate::refuseInRootCacheReads(
                $config,
                useCache: $warm,
                trusted: false,
            );
            $state = new PipelineState($config);
            $out = new NullOutput();

            // once-S84 (once-191): one shared driver with the sync lane.
            // sh-26: the bit is the same $warm the gate above folded —
            // IndexStore/ClusterCache/AstCache all bind their keys through
            // the one E-20 Config::cacheFingerprint() venue, so the serve
            // lane consumes the shared cache-key derivation with zero
            // second spelling.
            // once-065: no hardcoded force — the frame's (already-gated)
            // `exact_only` posture decides, exactly as in the sync path,
            // so the result file carries the same full-report bytes the
            // HTTP transport would have produced for the same payload.
            $pipeline = PipelineFactory::analysisPipeline(
                useCache: $warm,
                exactOnly: Application::exactOnlyPosture($configData),
            );

            // E-34 (php-dup-finder-once-093): the job body pumps the
            // cooperative generator instead of draining it synchronously,
            // so the daemon-death watchdog lands WITHIN the run, not only
            // between complete jobs. Every stage pulse consults the same
            // verdict the idle accept loop rides ({@see jobIsDead()} — the
            // un-seamed parentHasDied() in production); the first pulse
            // that sees it flip cancels the run through the fleet's
            // once-S166 vocabulary, cooperative stages wind down at their
            // own poll sites, and not-yet-started stages skip at the
            // generator's soft-cancel checkpoint. Once cancelled the
            // watchdog falls silent (the isCancelled guard): the abort
            // has fired and the pump is only unwinding. The DebugLogger
            // wiring mirrors Pipeline::run() 1:1 (the shell-S23 driver
            // shape in Command.php) — inert on serve configs, which carry
            // no debug-log path, kept for driver honesty.
            $state->setDebugLogger(new DebugLogger($config->debugLog));
            foreach ($pipeline->iter($state, $out) as $pulse) {
                if (!$state->isCancelled() && $this->jobIsDead($state)) {
                    $state->cancellation->cancel();
                }
            }
            if ($state->isCancelled()) {
                // A cancelled job NEVER publishes: whatever the partial
                // run produced is discarded, so the server-side reconcile
                // fails the job on the result file's absence (the once-S46
                // contract), never on half a body. The advisory ERR frame
                // names the abort for a reader that kept the socket open
                // (the unit harness); the production dispatcher has
                // already left on the accept-ack.
                return ['status' => 500, 'error' => 'job aborted: worker parent died mid-run'];
            }

            $report = Application::buildServeReport($state, $config);

            $body = (new JsonReporter())->build($report);
            return ['status' => 200, 'body' => $body];
        } catch (\Throwable $e) {
            return ['status' => 500, 'error' => $e->getMessage()];
        }
    }

    /**
     * sh-26 (shell-028): the worker's cache posture, read PER JOB from the
     * SERVE ROOT's phpdup.json (never from the wire — `serve_use_cache`
     * sits in Application::REFUSED_PAYLOAD_KEYS, so a client can never
     * flip the operator's stance, and in REFUSED_PER_DIRECTORY, so no
     * subtree file can half-arm it either).
     *
     * Default ON, flag-free: every served job re-parsing the whole corpus
     * (the historic false-by-contract) was the defect shell-028 named.
     * Doubt runs COLD, loudly on the operator channel: an unreadable,
     * undecodable or invalid root document never silently gains cache
     * writes for this job (the roster-S23 malformed-skip voice family —
     * degrade, note, keep serving). When ON, the posture is still fully
     * gated: the shared CacheTrustGate venue read-refuses a cache dir
     * inside a scan root, and EnforcesPrivateCacheDir refuses every
     * store that cannot be private — result bytes are identical under
     * either posture (the warm≡cold parity pins prove it on this lane).
     */
    private function serveCachePosture(): bool
    {
        $root = $this->serveRoot ?? (\getcwd() ?: '');
        if ($root === '') {
            return true;
        }
        $file = $root . '/phpdup.json';
        if (!\is_file($file)) {
            return true; // no root document: the shipped default posture.
        }
        $payload = ConfigLoader::decodeConfigFile($file);
        if (\is_string($payload)) {
            \error_log('phpdup serve: worker: root config unusable (' . $payload . '): '
                . $file . '); this job runs cold');
            return false;
        }
        try {
            (new ConfigLoader())->validate($payload, $file);
        } catch (\RuntimeException $e) {
            \error_log('phpdup serve: worker: root config unusable (' . $e->getMessage()
                . '); this job runs cold');
            return false;
        }
        return (bool) ($payload['serve_use_cache'] ?? true);
    }

    /**
     * sh-26 (shell-028): one bounded allocator-reclaim beat between jobs —
     * full cycle collection plus the gc malloc cache trim, run after every
     * executed job ({@see handleClient()}).
     */
    private function reclaimAfterJob(): void
    {
        $this->interJobGcBeats++;
        \gc_collect_cycles();
        \gc_mem_caches();
    }
}
