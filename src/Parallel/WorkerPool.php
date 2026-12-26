<?php
declare(strict_types=1);

namespace Phpdup\Parallel;

use Phpdup\Persistence\SerializedClassAllowList;
use Phpdup\Util\Framing;
use SugarCraft\Core\Util\Proc\BoundedShutdown;

/**
 * pcntl_fork-based worker pool for embarrassingly parallel batch work.
 *
 * Single mode:
 *
 *   - {@see runStreaming()} — yield-as-results-arrive. Each child streams
 *     records through a per-process socketpair as soon as they're
 *     produced; the parent {@see stream_select()}s across all children and
 *     the returned {@see \Generator} yields each record live. Used by the
 *     cooperative pipeline so the TUI can repaint mid-stage.
 *
 * If `pcntl_fork` is unavailable (Windows, restricted PHP build) or
 * `workers` ≤ 1, the pool runs the work serially in the parent.
 *
 * The schedule is STATIC: {@see chunkInto()} hands every child its fixed
 * item list up front, cost-weighted by filesize with greedy LPT (shell-S28
 * / php-dup-finder-shell-029), or by the item's own declared cost when it is
 * a {@see weightedBatch()} (sh-03 / php-dup-finder-shell-003: the refactor
 * lane's locality batches, whose weight is the member-file span, not a path
 * the pool could stat). The finding's dynamic alternative — feed
 * the next chunk to whichever child goes idle first — is DEFERRED: it
 * needs a parent→child task-pump (new wire frames in both directions)
 * while the fixed-chunk protocol exists precisely so children never ask
 * for more work. LPT bounds the makespan without touching the dialect.
 *
 * Children inherit the parent's loaded autoloader, so the closure can
 * use any class without re-bootstrapping. Closures must be
 * Serializable-compatible: no references to non-serializable objects
 * outside the captured `use` list. Plain functions (Closure::bind to
 * static or top-level) are safest.
 */
final class WorkerPool
{
    /**
     * The streaming wire dialect (four-byte big-endian length prefix +
     * serialized payload) and its ceilings live in {@see Framing}
     * (once-S74 / once-089) — shared codec, shared cap, one home.
     */

    /**
     * shell-S13 (php-dup-finder-shell-050): fixed window for one fwrite of a
     * framed record. The pre-fix loop handed fwrite the WHOLE shrinking
     * remainder (`substr($framed, $written)`) on every attempt, so each
     * partial write under backpressure re-copied every remaining byte —
     * quadratic memcpy churn exactly when the parent drains slowly. A fixed
     * window bounds every intermediate copy at this many bytes, making total
     * copy work linear in the record size.
     */
    private const WRITE_WINDOW = 65536;

    /**
     * shell-S13: how long a would-block parks per stream_select pulse while
     * waiting for the peer to drain. The select call sleeps in the kernel
     * until the stream turns writable, so this is the wake-up clock (and the
     * EINTR re-check cadence), not a spin interval — it matches the one
     * second pulse the parent-side drain loop uses.
     */
    private const WRITE_WAIT_PULSE_SECONDS = 1;

    /**
     * shell-S13: consecutive writable wake-ups that accepted zero further
     * bytes before the write is abandoned. Writability is reported on
     * low-water-mark granularity: a select can answer "writable" a moment
     * before the kernel would still only take a fraction of the window, and
     * an AF_UNIX send that can push at least one byte of the window may still
     * return 0. Genuine slow readers always make progress (the counter
     * resets on any accepted byte), so this ceiling only ever trips on a
     * stream that wakes us and refuses to take data — a stall, which must
     * end the write instead of spinning forever on it (the pool's EOF-
     * without-sentinel lifecycle then surfaces the truncated stream).
     */
    private const WRITE_STALL_LIMIT = 16;

    /**
     * once-S45 (php-dup-finder-once-049): the TERMINATE-class signals the
     * parent-side app stack installs handlers for (TUI Program::catchInterrupts
     * arms SIGINT/SIGTERM/SIGHUP; CLI SignalHandler arms SIGINT; serve and the
     * watch React loop arm SIGINT/SIGTERM) plus the manual `kill -TERM` /
     * SIGQUIT teardown shapes. A forked child inherits every one of these
     * dispositions; {@see disarmInheritedSignals()} hands each back to the
     * kernel before the child does any work, so the pool's kill switch stays
     * real. SIGKILL needs no entry — it cannot be caught, ignored or
     * laundered, which is exactly why the escalation leg always worked.
     */
    private const CHILD_DISARM_SIGNALS = [SIGTERM, SIGINT, SIGHUP, SIGQUIT];

    /**
     * shell-038 — ceiling multiplier for the effective concurrent-worker
     * count: the pool never forks more than `4 × detected CPUs` children in
     * one run, no matter how large the requested value is. The request can
     * arrive through several admission layers (CLI flag, config file,
     * programmatic Config/WorkerPool construction, serve workers), so the
     * clamp lives HERE — the one choke point every fork path passes
     * through — and ConfigLoader only notes an above-ceiling request
     * (shell-S10 lane ruling: clamp-with-note, not an exit-2 rejection).
     */
    public const WORKERS_CEILING_MULTIPLIER = 4;

    /**
     * once-S51 (php-dup-finder-once-119): the input size below which
     * {@see runStreaming()} keeps the work in-process — forking costs more
     * than the batch is worth. Named (it used to be a bare literal `8`)
     * because {@see runsSerially()} must mirror this exact arm: the
     * PreprocessStage debug line lied about the mode for as long as the
     * predicate had two spellings.
     */
    public const MIN_PARALLEL_ITEMS = 8;

    /**
     * once-S77 (once-093): the DECLARED fallback CPU count for platforms
     * the probe chain in {@see detectCpuCount()} cannot see (a macOS or
     * FreeBSD host without a cgroup quota). The old code hardcoded the same
     * 4, but reached it silently through a Linux-only shell pipeline; now
     * it is an intentional, documented floor after every portable probe.
     */
    public const CPU_FALLBACK_COUNT = 4;

    /**
     * shell-S28 (php-dup-finder-shell-029): the weight floor {@see
     * chunkInto()} costs every UNMEASURABLE item at — a non-path item, a
     * vanished path, an unreadable path, or a zero-byte file. One unit is
     * the honest statement 'this is about as cheap as work gets here',
     * which is exactly what the empty/near-empty files are; it also keeps
     * the all-floor case (the integer/pair/cluster lanes) degenerating to
     * equal-count round-robin, i.e. the pre-step protocol for lanes that
     * never had a filesize to read.
     */
    public const UNMEASURABLE_ITEM_WEIGHT = 1;

    /**
     * shell-S10 fix (review L-2): how long the exit-status verification pass
     * waits for a child whose stream has already ended to be collectable on
     * its own before escalating to SIGTERM, then (after the term grace) to
     * SIGKILL. The windows are bounded BY DESIGN: the pre-fix single
     * blocking pcntl_waitpid could stall the whole analyze forever on a
     * SIGSTOPped or shutdown-stalled child — a wedged child must surface as
     * a descriptive error, never as an infinite hang. once-S12
     * (php-dup-finder-once-031) split the VERDICT away from these WINDOWS:
     * a child whose __done sentinel already arrived is reaped through the
     * same bounded ladder as process-table hygiene and can never fail the
     * run. The ruling does NOT widen the windows — the grace is a wait
     * bound, not a patience timer; a slow exit is a non-event the sentinel
     * already settled, not a failure to route around with a longer clock.
     */
    private const VERIFY_COLLECT_GRACE_SECONDS = 5.0;
    private const VERIFY_TERM_GRACE_SECONDS    = 2.0;
    private const VERIFY_KILL_GRACE_SECONDS    = 2.0;

    /**
     * sh-25 (php-dup-finder-shell-027): the parent drain's cyclic-GC
     * cadence — at most one collect per this many MONOTONIC seconds. The
     * pre-fix gate fired every 10th stream_select iteration: under load
     * those iterations sit milliseconds apart (the collect thrash the
     * finding names — full GC cycles every few hundred microseconds of
     * streaming), and a quiet-but-unfinished drain — heartbeat spins and
     * EINTR retries `continue`d past the tail-positioned beat entirely —
     * could go the whole run without one collect. A time cadence checked
     * at the loop HEAD binds both ends of that range.
     */
    private const GC_COLLECT_INTERVAL_SECONDS = 0.5;

    /**
     * Test seam shrinking the three verification graces by a factor
     * (1.0 = production timing). Production never sets it; tests MUST
     * restore null in a finally — same discipline as
     * {@see setSocketPairFactory()}.
     */
    private static ?float $verifyGraceScale = null;

    /**
     * Test seam for the socketpair creation inside the fork loop
     * (shell-028): lets a test force a mid-loop failure after k children
     * were already spawned and prove the partial set is reaped. Production
     * code never sets it.
     *
     * @var (\Closure(): (false|array{0: resource, 1: resource}))|null
     */
    private static ?\Closure $socketPairFactory = null;

    /**
     * Probe-read seam for the CPU-detection file probes (once-S77):
     * `path → contents|null`. Production never installs it (reads the real
     * /sys and /proc files through the PHP file API); unit tests install
     * fixture readers so "container with a cpu.max quota" scenarios are
     * reproducible on any host. Same restore-in-finally discipline as
     * {@see setSocketPairFactory()}.
     *
     * @var (\Closure(string): (string|null))|null
     */
    private static ?\Closure $sysFileReader = null;

    /**
     * Test seam for the availability probe (once-S51, php-dup-finder-once-119):
     * when installed, {@see isAvailable()} answers the probe instead of the
     * real `function_exists` walk, so a pcntl-loaded host can exercise the
     * serial-fallback leg of every consumer (notice parity, debug wording)
     * without uninstalling the extension. Production never installs it;
     * tests MUST restore null in a finally — same discipline as
     * {@see setSocketPairFactory()}.
     *
     * @var (\Closure(): bool)|null
     */
    private static ?\Closure $availabilityProbe = null;

    /**
     * Test seam for the drain loop's monotonic clock (sh-25,
     * php-dup-finder-shell-027): null reads the real clock; a probe
     * returns a fixed/advanced seconds value so the GC cadence gate is
     * pinned without wall-time waits — the same shape as the serve tier's
     * reconcile seam (\Phpdup\Server\Application::$asyncClock, shell-032):
     * ONLY the number is seamed, the interval comparison and the
     * collection call stay in the drain. Production never installs it;
     * tests MUST restore null in a finally — same discipline as
     * {@see setSocketPairFactory()}.
     *
     * @var (\Closure(): float)|null
     */
    private static ?\Closure $gcClock = null;

    /**
     * Test seam for the collection beat itself (sh-25): the cadence pins
     * COUNT collects through a spy installed here — `gc_collect_cycles()`
     * has no externally visible effect the drain could assert against.
     * The production default calls the real collector. Production never
     * installs this; tests MUST restore null in a finally.
     *
     * @var (\Closure(): void)|null
     */
    private static ?\Closure $gcCycleCollector = null;

    /**
     * Children this process ABANDONED — a bounded reap ladder spent its
     * windows while the child still answered (php-dup-finder-once-180).
     * Before the ledger, each abandonment left the zombie standing with no
     * one ever revisiting it: the pool detached from the pid, and on a
     * long-lived host (`serve`, watch mode) the entries accumulate one per
     * occurrence. The list is process-global because the children are: they
     * belong to the PID that forked them, not to whichever pool instance
     * is running. {@see reapAbandonedChildren()} probes it (WNOHANG, via
     * the same double-duty {@see BoundedShutdown::pidExited()} step the
     * straggler ladder uses) at the next pool entry and at the end of the
     * straggler finally, so an abandonment self-heals on the next touch
     * instead of waiting for host teardown.
     *
     * @var list<int>
     */
    private static array $abandonedPids = [];

    public function __construct(
        public readonly int $workers = 0,
    ) {
    }

    public static function isAvailable(): bool
    {
        $probe = self::$availabilityProbe;
        if ($probe !== null) {
            return (bool) $probe();
        }

        return function_exists('pcntl_fork')
            && function_exists('pcntl_waitpid')
            && function_exists('posix_kill');
    }

    /**
     * Install the availability-probe seam (see $availabilityProbe); pass
     * null to restore the real function_exists walk. Tests MUST restore it
     * in a finally block: the pool is shared across the whole test process.
     *
     * @param (\Closure(): bool)|null $probe
     */
    public static function setAvailabilityProbe(?\Closure $probe): void
    {
        self::$availabilityProbe = $probe;
    }

    /**
     * The one home of the serial-fallback notice (once-S51,
     * php-dup-finder-once-119): both transports consume it — `serve` speaks
     * it through {@see \Phpdup\Cli\ServeCommand::serialFallbackNotice()}
     * before the bind (once-S97 posture: DEFAULT verbosity, never silent),
     * and `analyze` now speaks the very same line at admission instead of
     * falling back mute on pcntl-less hosts. The requested-count arms are
     * shared too: `0` is the auto posture, the flag name is the only
     * transport-specific word. Byte-stable — docs/SERVER.md quotes the
     * serve rendering verbatim.
     */
    public static function serialFallbackNotice(int $workersRequested, string $flagName): string
    {
        $asked = $workersRequested === 0
            ? 'auto (CPU-count) worker selection'
            : $flagName . ' ' . $workersRequested;

        return $asked . ' requested but ext-pcntl/pcntl_fork is unavailable — the '
            . 'synchronous analysis falls back to SERIAL in-process scanning; '
            . 'see the concurrency section of docs/SERVER.md.';
    }

    /**
     * The pool's serial-vs-fork decision, published (once-S51): consumers
     * that narrate a run ask the pool which mode the work will ACTUALLY take
     * instead of re-deriving — the PreprocessStage debug line lied for as
     * long as it printed the REQUESTED count while {@see runStreaming()}
     * was about to take the fallback arm. Mirrors the exact entry gate in
     * runStreaming() (workers == 1 after clamping, probe unavailable, or
     * fewer than {@see MIN_PARALLEL_ITEMS} items); it does NOT model the
     * shell-S12 pre-armed-cancel arm, which ends the stream rather than
     * choosing a mode.
     */
    public static function runsSerially(int $requestedWorkers, int $itemCount): bool
    {
        $workers = self::clampWorkers(max(1, $requestedWorkers > 0 ? $requestedWorkers : self::detectCpuCount()));

        return $workers === 1 || !self::isAvailable() || $itemCount < self::MIN_PARALLEL_ITEMS;
    }

    /**
     * Hard ceiling for concurrent children in one run: 4 × the detected
     * CPU count (PHPDUP_WORKERS SEEDS the detection through
     * {@see detectCpuCount()} whenever the count is automatic, and
     * therefore moves the ceiling too — but an explicit `--workers N`
     * request is independent of it, once-110 seed-not-override).
     */
    public static function workersCeiling(): int
    {
        return self::WORKERS_CEILING_MULTIPLIER * max(1, self::detectCpuCount());
    }

    /**
     * Clamp a requested worker count into [1, {@see workersCeiling()}].
     * Applied before chunking so an oversized request yields fewer, bigger
     * chunks (chunk/child count == ceiling) instead of a fork storm.
     */
    public static function clampWorkers(int $requested): int
    {
        return min(max(1, $requested), self::workersCeiling());
    }

    /**
     * Install the socketpair test seam (see $socketPairFactory); pass null
     * to restore the real stream_socket_pair(). Tests MUST restore it in a
     * finally block: the pool is shared across the whole test process.
     *
     * @param (\Closure(): (false|array{0: resource, 1: resource}))|null $factory
     */
    public static function setSocketPairFactory(?\Closure $factory): void
    {
        self::$socketPairFactory = $factory;
    }

    /**
     * Install the verification-grace scale (see $verifyGraceScale); pass
     * null to restore production timing. Tests MUST restore it in a finally.
     */
    public static function setVerifyGraceScale(?float $scale): void
    {
        self::$verifyGraceScale = $scale;
    }

    /** Production grace scaled through the test seam. */
    private static function verifyGrace(float $production): float
    {
        return self::$verifyGraceScale === null ? $production : $production * self::$verifyGraceScale;
    }

    /**
     * Install the drain-clock test seam (see $gcClock); pass null to
     * restore the real monotonic clock. Tests MUST restore it in a finally
     * block: the pool is shared across the whole test process.
     *
     * @param (\Closure(): float)|null $clock
     */
    public static function setGcClock(?\Closure $clock): void
    {
        self::$gcClock = $clock;
    }

    /**
     * Install the collect-beat test seam (see $gcCycleCollector); pass
     * null to restore the real `gc_collect_cycles()` call. Tests MUST
     * restore it in a finally block.
     *
     * @param (\Closure(): void)|null $collector
     */
    public static function setGcCycleCollector(?\Closure $collector): void
    {
        self::$gcCycleCollector = $collector;
    }

    /**
     * The drain's monotonic-seconds read (sh-25): the seamed value in
     * tests, the real clock otherwise. hrtime is the same monotonic venue
     * the family's bounded waits run on (SugarCraft BoundedShutdown
     * "DEADLINES RUN ON hrtime()") — one timing venue, NTP-proof.
     */
    private static function gcNow(): float
    {
        $clock = self::$gcClock;

        return $clock !== null ? (float) $clock() : hrtime(true) / 1_000_000_000;
    }

    /** The collection beat itself, seamed for the cadence pins (sh-25). */
    private static function collectWorkerCycles(): void
    {
        $collector = self::$gcCycleCollector;
        if ($collector !== null) {
            $collector();

            return;
        }
        gc_collect_cycles();
    }

    /** @return false|array{0: resource, 1: resource} child end first */
    private static function openWorkerPair()
    {
        $factory = self::$socketPairFactory;
        if ($factory !== null) {
            return $factory();
        }
        $pair = @stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        return $pair === false ? false : $pair;
    }

    /**
     * Install the probe-read seam (once-S77); pass null to restore real
     * file reads. Tests MUST restore it in a finally block: the pool is
     * shared across the whole test process. While a seam is installed,
     * {@see detectCpuCount()} probes fresh on every call and never writes
     * the production memoization cache, so fixture results cannot leak.
     *
     * @param (\Closure(string): (string|null))|null $reader
     */
    public static function setSysFileReader(?\Closure $reader): void
    {
        self::$sysFileReader = $reader;
    }

    /**
     * Portable CPU-count detection — no shell (once-S77 retires
     * `shell_exec('nproc 2>/dev/null')`, which was Linux-only advice,
     * ignored cgroup quotas (containers counted the whole host), and on
     * Windows reached cmd with a `2>/dev/null` redirect cmd does not honor).
     *
     * Candidate order, first positive wins:
     *
     *   1. `PHPDUP_WORKERS` — an explicit SEED for the detection: it
     *      short-circuits every probe and moves the fork ceiling
     *      ({@see workersCeiling()}), but it never overrides a
     *      `--workers N` request with N ≥ 1 (once-110: seed-not-override,
     *      pinned by WorkerPoolTest and documented in docs/CLI.md).
     *   2. cgroup CPU quota — v2 `cpu.max`, then the v1 cpu-controller
     *      cfs_quota/cfs_period pair: a quota-limited container counts its
     *      share, not the host topology.
     *   3. `/proc/cpuinfo` processor entries (Linux hosts).
     *   4. `NUMBER_OF_PROCESSORS` — the portable Windows equivalent, read
     *      through plain getenv(): no shell, no redirect.
     *   5. {@see CPU_FALLBACK_COUNT} — the DECLARED default for platforms
     *      nothing above can see (macOS/FreeBSD hosts), replacing the old
     *      silent `4` with a documented constant.
     */
    public static function detectCpuCount(): int
    {
        static $cache = null;

        // PHPDUP_WORKERS always short-circuits: env wins over any cached value.
        $env = (int)getenv('PHPDUP_WORKERS');
        if ($env > 0) {
            $cache = $env;
            return $env;
        }

        // A seam-installed run is a test run: probe fresh, never memoize.
        if (self::$sysFileReader !== null) {
            return max(1, self::probeCpuCount());
        }

        if ($cache !== null) {
            return $cache;
        }
        $cache = max(1, self::probeCpuCount());
        return $cache;
    }

    /** The probe chain of {@see detectCpuCount()} after the env seed. */
    private static function probeCpuCount(): int
    {
        $candidates = [
            self::cgroupQuotaCpuCount(),
            self::cpuinfoCount(),
            self::windowsProcessorCount(),
            self::CPU_FALLBACK_COUNT,
        ];
        foreach ($candidates as $n) {
            if ($n > 0) {
                return $n;
            }
        }
        return 1;
    }

    /**
     * cgroup CPU quota — the container truth. 0 means "no quota visible,
     * keep probing". Quotas that are not whole multiples of the period
     * round UP: 1.8 CPUs still gets 2 children, mirroring the kernel's own
     * slice delivery over a wall-clock window.
     */
    private static function cgroupQuotaCpuCount(): int
    {
        $v2 = self::parseCgroupV2Max(self::readProbeFile('/sys/fs/cgroup/cpu.max'));
        if ($v2 > 0) {
            return $v2;
        }
        return self::parseCgroupV1Quota(
            self::readProbeFile('/sys/fs/cgroup/cpu/cpu.cfs_quota_us'),
            self::readProbeFile('/sys/fs/cgroup/cpu/cpu.cfs_period_us'),
        );
    }

    /**
     * Parse a cgroup v2 `cpu.max` body: "QUOTA PERIOD" (microseconds) or
     * "max PERIOD" when unlimited. Non-positive or malformed bodies yield
     * 0 (= "no quota seen"), never an error.
     */
    public static function parseCgroupV2Max(?string $contents): int
    {
        if ($contents === null) {
            return 0;
        }
        $fields = preg_split('/\s+/', trim($contents), -1, PREG_SPLIT_NO_EMPTY);
        if (!is_array($fields) || count($fields) < 2) {
            return 0;
        }
        [$quotaRaw, $periodRaw] = $fields;
        // "max 100000" is the unlimited spelling; anything non-digit in the
        // two slots is a malformed body — both keep probing.
        if (!ctype_digit($quotaRaw) || !ctype_digit($periodRaw)) {
            return 0;
        }
        $quota  = (int)$quotaRaw;
        $period = (int)$periodRaw;
        if ($quota <= 0 || $period <= 0) {
            return 0;
        }
        return (int)ceil($quota / $period);
    }

    /**
     * Parse the cgroup v1 cpu-controller pair (cfs_quota_us /
     * cfs_period_us). A quota of -1 (unlimited), a missing side, or any
     * non-positive value yields 0 (= "no quota seen").
     */
    public static function parseCgroupV1Quota(?string $quota, ?string $period): int
    {
        if ($quota === null || $period === null) {
            return 0;
        }
        $q = (int)trim($quota);
        $p = (int)trim($period);
        if ($q <= 0 || $p <= 0) {
            return 0;
        }
        return (int)ceil($q / $p);
    }

    /** Linux host topology: one "processor\t:" entry per logical CPU. */
    private static function cpuinfoCount(): int
    {
        return self::parseCpuinfo(self::readProbeFile('/proc/cpuinfo'));
    }

    /** Parse a /proc/cpuinfo body (null when the file is not readable). */
    public static function parseCpuinfo(?string $contents): int
    {
        if ($contents === null) {
            return 0;
        }
        return substr_count($contents, "processor\t:");
    }

    /**
     * Windows: the OS exports NUMBER_OF_PROCESSORS to every process — the
     * portable equivalent of `nproc` there, read through plain getenv().
     * On other platforms the variable is simply unset, so the probe falls
     * through (0) instead of shelling out.
     */
    private static function windowsProcessorCount(): int
    {
        $raw = getenv('NUMBER_OF_PROCESSORS');
        if (!is_string($raw)) {
            return 0;
        }
        $n = (int)trim($raw);
        return $n > 0 ? $n : 0;
    }

    /** Seam-first read of a probe file; null when absent or unreadable. */
    private static function readProbeFile(string $path): ?string
    {
        $reader = self::$sysFileReader;
        if ($reader !== null) {
            return $reader($path);
        }
        if (!is_readable($path)) {
            return null;
        }
        $contents = @file_get_contents($path);
        return $contents === false ? null : $contents;
    }

    /**
     * Streaming variant. The task closure may return either an
     * array or a {@see \Generator} of records; this method yields each record
     * to the caller as soon as it arrives from a child process, instead of
     * waiting for the whole pool to finish.
     *
     * Falls back to serial in-process iteration when {@see isAvailable()}
     * returns false, when workers ≤ 1, or for trivially small inputs (fewer
     * than {@see MIN_PARALLEL_ITEMS} items). The mode decision itself is
     * published through {@see runsSerially()} so consumers never narrate a
     * mode the pool will not take.
     *
     * @template TItem
     * @template TResult
     * @param list<TItem> $items
     * @param \Closure(list<TItem>): iterable<TResult> $task
     * @param (\Closure(): bool)|null $cancel shell-S12 (shell-041)
     *        cooperative-cancel probe. Polled once before anything starts
     *        (a pre-armed cancel forks NOTHING and runs the serial task
     *        nothing either — the generator just ends) and again after
     *        every {@see stream_select()} wake-up, including the 1-second
     *        timeout arm and the EINTR arm that lets dispatched SIGINT
     *        handlers flip the pipeline's cancel flag. When it returns
     *        true the stream ENDS PROMPTLY AND QUIET: the drain loop
     *        breaks, the exit-status verification pass is skipped (it
     *        exists for ACCIDENTAL child deaths — children we are about
     *        to SIGTERM on purpose would all "fail" it, and throwing
     *        there would turn a deliberate abort into a false alarm),
     *        and the finally still SIGTERMs + reaps the whole set. A
     *        stalled child no longer spins the loop forever: before this
     *        parameter existed the consumer could only notice a cancel at
     *        a yield boundary it never reached. `null` (the default)
     *        keeps the pre-S12 behaviour byte-for-byte. The serial
     *        fallback is gated by the entry probe only — between-records
     *        granularity there is the task's and the consumer's own loop.
     *        E-16 (php-dup-finder-once-072) closes the last race the head
     *        check left: a Ctrl+C that lands WHILE a select batch is being
     *        dispatched used to lose the race to the killed child's own
     *        EOF — the EOF arm's collect-and-verdict step fired before
     *        the next head poll and threw "killed by signal 2 mid-chunk"
     *        over the consumer's exit-130 partial-report path. The arms
     *        that verdict a death (EOF without sentinel, `__error` frame)
     *        now consult the probe FIRST: a cancelled run breaks quiet
     *        and the straggler finally owns the TERM + reap, exactly as
     *        for a head-check cancel.
     * @param (\Closure():(TResult|null))|null $heartbeat E-16
     *        (php-dup-finder-once-094): pulse the drain loop takes when a
     *        select wakes on FULL QUIET (the 1-second timeout arm — every
     *        child silent, no bytes, no EOFs). Pre-fix that arm just
     *        `continue`d: the generator never suspended, so a TUI pump
     *        waiting on records saw zero repaint ticks while children
     *        computed in silence. When installed, the timeout arm calls
     *        the closure and YIELDS whatever it returns, suspending the
     *        generator on a pulse the pre-fix loop spun through. A null
     *        return is a SILENT pulse — the kernel-side parking already
     *        happened, nothing joins the stream. The value arrives in the
     *        consumer's record loop AS-IS: installers yield a marker and
     *        MUST filter their own marker (documented contract), which is
     *        how the pipeline pump distinguishes a paint tick from a
     *        worker record. `null` (the default) keeps the historic arm
     *        byte-for-byte — every existing consumer and golden is
     *        unaffected.
     * @return \Generator<int, TResult>
     *
     * @note When the generator is abandoned (e.g., on TUI/pipeline cancel with ^C),
     * the `finally` block is triggered via PHP Generator GC: children are sent
     * SIGTERM via posix_kill() before being reaped with pcntl_waitpid(), ensuring
     * no orphaned workers linger on stream_select(). A deliberate abandon is
     * silent by design — the exit-status verification below runs only when the
     * drain loop completed on its own, so cancelling never surfaces as a throw.
     *
     * @throws \RuntimeException if a child dies mid-chunk, exits nonzero,
     *         exits without its __done sentinel, reports an __error frame,
     *         wedges uncollectably WITHOUT ever sending its sentinel (the
     *         bounded verification escalation), or the fork set cannot be
     *         completed (shell-005, shell-028, shell-S10, once-S12). A run
     *         ended by the shell-S12 cancel probe is NOT such a case: it
     *         ends without error by contract — and neither does a child
     *         that completed its stream, sentined, then exited slowly: the
     *         sentinel settles the verdict before the escalation ever
     *         fires (php-dup-finder-once-031). Since E-16
     *         (php-dup-finder-once-072) neither is a signal death or an
     *         __error frame the parent meets AFTER its own cancel probe
     *         flipped inside the verdict arm: the same quiet-abort
     *         contract covers the race between Ctrl+C and the death's EOF
     *         landing in the same select batch.
     */
    public function runStreaming(array $items, \Closure $task, ?\Closure $cancel = null, ?\Closure $heartbeat = null): \Generator
    {
        // once-180: children abandoned by an EARLIER run of this process
        // get their reap revisit here — before the empty-items return, so
        // even a no-work call acts as the hygiene tick a long-lived serve
        // loop needs. Non-blocking (WNOHANG probes only); a foreign pid
        // that already ceased to exist simply drops off the ledger.
        self::reapAbandonedChildren();

        if (!$items) {
            return;
        }

        // shell-S12 (shell-041): a pre-armed cancel means the consumer has
        // already given up before the first pull — start nothing at all.
        if ($cancel !== null && $cancel()) {
            return;
        }

        $workers = max(1, $this->workers > 0 ? $this->workers : self::detectCpuCount());
        // shell-038: bound the fork set BEFORE chunking — an oversized
        // request yields fewer, bigger chunks instead of one child per file.
        $workers = self::clampWorkers($workers);
        if ($workers === 1 || !self::isAvailable() || count($items) < self::MIN_PARALLEL_ITEMS) {
            yield from $task($items);
            return;
        }

        $chunks   = self::chunkInto($items, $workers);
        $pipes    = [];   // parent socket per chunk index
        $pids     = [];   // child pid per chunk index; entries vanish as reaped
        $buffers  = [];
        // shell-S25 (php-dup-finder-shell-026): per-index read cursor, the
        // offset of the next frame header inside $buffers[$idx]. $buffers
        // may briefly carry a consumed prefix (see the read-loop comment
        // block); the cursor is what makes parsing copy-free anyway.
        $readPos  = [];   // chunk idx → bytes already parsed in $buffers
        $sawDone  = [];   // chunk idx → child's __done sentinel arrived
        // sh-25 (php-dup-finder-shell-027): the GC cadence is a monotonic
        // TIME anchor now (was the select-iteration counter $gcCounter) —
        // seeded when the drain starts, re-anchored on every collect.
        $gcLastCollect = self::gcNow();

        // Decode with the same explicit class allow-list the disk caches use
        // (IndexStore / ClusterCache via SerializedClassAllowList): worker
        // rows legitimately embed Block / Hole / LineRange / PhpParser node
        // graphs, and 'allowed_classes' => false turned every such object
        // arriving here into __PHP_Incomplete_Class, corrupting downstream
        // consumers (BUG-B: `analyze src` died at PreprocessStage id-assign).
        // Hoisted per run; since shell-S11 the list itself is memoized
        // inside SerializedClassAllowList (shell-034), so even a fresh
        // call is a pointer reuse — the hoist stays because this is the
        // hot decode path and the frame loop reads it per record.
        $allowList = SerializedClassAllowList::blockCacheClasses();

        // shell-S12: set when the drain loop broke on the cancel probe
        // instead of draining all pipes; suppresses the exit-status
        // verification (deliberate cancels must not throw, see below).
        $cancelledRun = false;

        // shell-028: the try/finally that owns pipe-closing and child-reaping
        // opens BEFORE the fork loop. A stream_socket_pair() or pcntl_fork()
        // failure mid-loop then unwinds through the same cleanup: every
        // already-spawned child is SIGTERMed and reaped, every parent-side fd
        // is closed, and the generator-abandon path covers partial sets too.
        try {
            foreach ($chunks as $idx => $chunk) {
                $pair = self::openWorkerPair();
                if ($pair === false) {
                    throw new \RuntimeException(sprintf(
                        'stream_socket_pair failed before worker %d of %d could start (%d already spawned)',
                        $idx + 1,
                        count($chunks),
                        count($pids),
                    ));
                }
                [$childEnd, $parentEnd] = $pair;

                $pid = pcntl_fork();
                if ($pid === -1) {
                    // This iteration's pair is registered nowhere yet, so the
                    // finally cannot see it — close both ends here or its two
                    // fds litter the parent on every fork shortfall.
                    @fclose($childEnd);
                    @fclose($parentEnd);
                    throw new \RuntimeException(sprintf(
                        'pcntl_fork failed before worker %d of %d could start (%d already spawned)',
                        $idx + 1,
                        count($chunks),
                        count($pids),
                    ));
                }
                if ($pid === 0) {
                    // child
                    // once-S45 (php-dup-finder-once-049): the FIRST act is
                    // to shed the inherited signal posture — the parent's
                    // TUI/CLI/watch handlers caught under async dispatch
                    // made this worker's SIGTERM a no-op return, so the
                    // teardown kill below would wait out the whole chunk.
                    //
                    // once-S01 (php-dup-finder-once-003) names the twin
                    // hazard the disarm CANNOT cover: fork() also copies the
                    // parent's register_shutdown_function() list, and this
                    // branch's exit(0)/exit(1) runs every inherited handler
                    // INSIDE the child. Userland PHP offers no way to drop
                    // those entries, so the obligation is on every handler
                    // that touches parent-owned state: identify the forked
                    // child (pid-vs-stamp, the one fact fork cannot fake) and
                    // return inert. `serve`'s shutdown cleanup does exactly
                    // that at its ServeCommand::cleanupWorker() chokepoint —
                    // without it, the first finished --serve-workers>=2
                    // request unlinked the live daemon's socket and reaped
                    // its worker on the way out.
                    //
                    // once-S100 (php-dup-finder-once-212, PROC-09) names the
                    // third inherited copy at this same boundary: fork() also
                    // duplicates every EARLIER pair's parentEnd, and the line
                    // below sheds only this iteration's own end. Until this
                    // step, child k woke holding readable duplicates of all
                    // its siblings' parent ends — it could consume records the
                    // parent was waiting for on another worker's stream.
                    // {@see closeInheritedParentEnds()} sweeps the registry.
                    self::disarmInheritedSignals();
                    @fclose($parentEnd);
                    self::closeInheritedParentEnds($pipes);
                    try {
                        foreach ($task($chunk) as $record) {
                            self::writeRecord($childEnd, $record);
                        }
                        self::writeRecord($childEnd, ['__done' => true]);
                        @fclose($childEnd);
                        exit(0);
                    } catch (\Throwable $e) {
                        @self::writeRecord($childEnd, ['__error' => $e->getMessage() . "\n" . $e->getTraceAsString()]);
                        @fclose($childEnd);
                        exit(1);
                    }
                }

                // parent
                @fclose($childEnd);
                stream_set_blocking($parentEnd, false);
                $pipes[$idx]    = $parentEnd;
                $pids[$idx]     = $pid;
                $buffers[$idx]  = '';
                $readPos[$idx]  = 0;
                $sawDone[$idx]  = false;
            }

            while ($pipes !== []) {
                // shell-S12 (shell-041): the cancellation pulse. With a
                // stalled child the select loop used to spin its 1-second
                // timeouts forever — the consumer's cancel poll sits at a
                // yield boundary it could never reach. Every wake-up (data,
                // timeout, or EINTR after the dispatched SIGINT flipped
                // state->isCancelled() probe) passes this check first, so a cancel
                // lands within one pulse.
                if ($cancel !== null && $cancel()) {
                    $cancelledRun = true;
                    break;
                }
                // sh-25 (php-dup-finder-shell-027): help PHP's cyclic GC
                // collect objects created during deserialize/unserialize
                // round-trips — at most once per GC_COLLECT_INTERVAL_SECONDS
                // of monotonic time. At the loop HEAD so every wake-up
                // passes it: data batch, heartbeat spin, EINTR retry (the
                // pre-fix tail position was unreachable from the latter
                // two, and the 10-iteration cadence thrashed under load).
                $gcNow = self::gcNow();
                if ($gcNow - $gcLastCollect >= self::GC_COLLECT_INTERVAL_SECONDS) {
                    $gcLastCollect = $gcNow;
                    self::collectWorkerCycles();
                }
                $read   = $pipes;
                $write  = null;
                $except = null;
                $ready  = @stream_select($read, $write, $except, 1, 0);
                if ($ready === false) {
                    // EINTR can show up here when a signal arrives mid-select; just retry.
                    // Since shell-S12 the retry's head-check turns a SIGINT that
                    // only signalled the handler into a prompt cooperative abort.
                    if (function_exists('pcntl_signal_dispatch')) {
                        pcntl_signal_dispatch();
                    }
                    continue;
                }
                if ($ready === 0) {
                    // once-094: full-quiet wake. Pre-fix this was a bare
                    // continue — with silent children the loop spun its
                    // one-second timeouts without EVER suspending the
                    // generator, so a pump that paints on records saw no
                    // ticks at all. The installed heartbeat turns each
                    // quiet second into a suspension: its return value
                    // joins the stream as-is (installers filter their own
                    // marker), null stays silent. Uninstalled, the arm is
                    // the historic spin byte-for-byte.
                    if ($heartbeat !== null) {
                        $pulse = $heartbeat();
                        if ($pulse !== null) {
                            yield $pulse;
                        }
                    }
                    continue;
                }

                foreach (array_keys($read) as $idx) {
                    if ($cancelledRun) {
                        // an earlier socket in THIS batch already found the
                        // run cancelled — the rest of the batch verdicts
                        // nothing (their deaths are our SIGTERMs landing).
                        break;
                    }
                    $sock = $pipes[$idx];
                    $chunk = @fread($sock, 65536);
                    if ($chunk === false || ($chunk === '' && @feof($sock))) {
                        @fclose($sock);
                        unset($pipes[$idx]);
                        // shell-S25: retire the cursor before this index's
                        // buffer is ever read as residue — the verification
                        // wording counts the UNdrained tail, and $buffers
                        // may now carry a consumed prefix.
                        self::collapseReadBuffer($buffers, $readPos, $idx);
                        // shell-005: EOF without the child's __done sentinel is
                        // never a normal close — the child died or exited short
                        // of its contract. If it is already collectable, fail
                        // now instead of idling until the slowest sibling
                        // drains; otherwise the post-drain verification pass
                        // below collects and verifies it (a child is collectable
                        // at latest once it has exited, and it exits right after
                        // the socket can no longer carry more data).
                        if (!$sawDone[$idx]) {
                            // once-072: consult the cancel BEFORE this
                            // arm's verdict. A Ctrl+C racing its own
                            // SIGTERM'd child's EOF into this same select
                            // batch used to lose: waitpid found the
                            // signal death, assertWorkerStatus threw
                            // "killed by signal 2 mid-chunk" — and the
                            // consumer's quiet exit-130 path never ran.
                            // A cancelled run breaks quiet here; the pid
                            // stays in $pids and the straggler finally
                            // owns its reap (pidExited's WNOHANG step
                            // collects the zombie on its own).
                            if ($cancel !== null && $cancel()) {
                                $cancelledRun = true;
                                break;
                            }
                            $status   = 0;
                            $deadPid  = $pids[$idx];
                            if (@pcntl_waitpid($deadPid, $status, WNOHANG) === $deadPid) {
                                unset($pids[$idx]);
                                self::assertWorkerStatus($idx, $status, $buffers[$idx] ?? '');
                            }
                        }
                        continue;
                    }
                    if ($chunk === '') {
                        continue;
                    }
                    $buffers[$idx] .= $chunk;

                    // shell-S25 (php-dup-finder-shell-026): read-side offset
                    // cursor — the twin of shell-S13's write-window fix. The
                    // pre-fix shape advanced the buffer by re-copying its
                    // ENTIRE remainder after every frame
                    // (`$buffers[$idx] = substr($buffers[$idx], HEADER + $len)`),
                    // so a single 65536-byte read that lands ~243 small
                    // frames paid one memcpy of everything still queued per
                    // frame — quadratic churn exactly on the hot path.
                    // The cursor replaces that copy with arithmetic:
                    //
                    //   - $pos is the offset of the NEXT frame header; the
                    //     header peek and the bounds test read from it, and
                    //     the payload slice below is the only per-frame
                    //     copy — it is the copy unserialize must have;
                    //   - one compaction copy (substr from the cursor)
                    //     runs when the consumed prefix reaches half the
                    //     live window, so a retained prefix never exceeds
                    //     half a window regardless of frame count — total
                    //     copy work stays linear in bytes received;
                    //   - a full drain (cursor meets the last byte) drops
                    //     the buffer to '' outright: no copy at all.
                    //
                    // $pos is a generator local: it survives the yields, so
                    // a consumer that abandons the run mid-loop unwinds
                    // through the same finally with consistent state, and
                    // it is published to $readPos whenever this read event
                    // ends on a split header/partial frame. The framing law
                    // is untouched — decodeFrame/writeRecord stay the sole
                    // codec; only the slicing of the read side moved.
                    $pos     = $readPos[$idx];
                    $pending = strlen($buffers[$idx]);

                    $closeAfter = false;
                    while ($pending - $pos >= Framing::HEADER_BYTES) {
                        $lenInfo = unpack('N', substr($buffers[$idx], $pos, Framing::HEADER_BYTES));
                        if ($lenInfo === false) {
                            break;
                        }
                        $len = $lenInfo[1];
                        // once-089 bounded read: the header is the whole
                        // commitment, so the cap is enforced AT ANNOUNCEMENT
                        // TIME — a peer (or a corrupt stream) can never make
                        // the parent buffer toward an oversized claim. No
                        // S13-era byte pin is affected: legitimate frames
                        // never approach Framing::MAX_FRAME_BYTES.
                        if ($len > Framing::MAX_FRAME_BYTES) {
                            throw new \RuntimeException(
                                "Worker $idx announced a frame of $len bytes, above the "
                                    . Framing::MAX_FRAME_BYTES . ' byte wire cap — refusing to buffer it.'
                            );
                        }
                        if ($pending - $pos < Framing::HEADER_BYTES + $len) {
                            break;
                        }
                        $payload = substr($buffers[$idx], $pos + Framing::HEADER_BYTES, $len);
                        $pos    += Framing::HEADER_BYTES + $len;

                        $record = self::decodeFrame($idx, $payload, $allowList);
                        if (is_array($record) && isset($record['__error'])) {
                            // once-072, same race as the EOF arm one
                            // screen up: an __error frame that arrives in
                            // the same batch as the cancel must not throw
                            // over the consumer's quiet abort path. The
                            // frame loop breaks; the foreach-top guard ends
                            // the batch; the finally owns the reap.
                            if ($cancel !== null && $cancel()) {
                                $cancelledRun = true;
                                break;
                            }
                            throw new \RuntimeException("Worker $idx failed: " . $record['__error']);
                        }
                        if (is_array($record) && isset($record['__done'])) {
                            // shell-005: the sentinel is the ONLY thing that
                            // vouches for a complete chunk; remember it saw one.
                            $sawDone[$idx] = true;
                            $closeAfter = true;
                            break;
                        }
                        yield $record;

                        if ($pos * 2 >= $pending) {
                            // Half the window is consumed — compact it away
                            // before the next slice pays for the dead prefix.
                            $buffers[$idx] = substr($buffers[$idx], $pos);
                            $pending      -= $pos;
                            $pos           = 0;
                        }
                    }
                    if ($pos === $pending) {
                        // Drained exactly: nothing is retained (the frame-
                        // drain arm — drop the buffer instead of parking a
                        // cursor at its end).
                        $buffers[$idx] = '';
                        $readPos[$idx] = 0;
                    } else {
                        // Split header / partial frame at the tail: keep the
                        // cursor, the next append extends the same window.
                        $readPos[$idx] = $pos;
                    }
                    if ($closeAfter) {
                        @fclose($pipes[$idx]);
                        unset($pipes[$idx]);
                        // shell-S25: the stream is over — fold any cursor
                        // left behind the __done frame so $buffers[$idx]
                        // is pure tail for the verification pass below.
                        self::collapseReadBuffer($buffers, $readPos, $idx);
                    }
                }
                if ($cancelledRun) {
                    // a verdict arm inside the last batch took the cancel
                    // (once-072) — end the drain now; the head check would
                    // catch a sticky probe on the next turn, but the break
                    // here makes the quiet path exact for one-shot probes.
                    break;
                }
                // sh-25 (php-dup-finder-shell-027): the old beat lived
                // HERE — `if (++$gcCounter >= 10) gc_collect_cycles();`,
                // every 10th data-bearing select iteration. The monotonic
                // time gate at the loop head replaced it (and its tail
                // position, which heartbeat/EINTR spins continued past).
            }

            // shell-S12: cooperative abort. Every child left in $pids is
            // about to be SIGTERMed and reaped by the finally below — the
            // S10 exit-status logic would (correctly, for ACCIDENTAL
            // deaths) throw on each of them as a signal death without a
            // sentinel. A deliberate cancel is not an accident: end the
            // generator quietly. No orphan outlives this path; the finally
            // owns the TERM + bounded reap.
            if ($cancelledRun) {
                return;
            }

            // once-S12 (php-dup-finder-once-031): the __done sentinel is the
            // stream contract's ONLY vouchment of a complete chunk, so the
            // verdict for each still-uncollected child is settled by
            // sentinel presence BEFORE the escalation ladder runs — not by
            // the exit status it leaves behind. A child that sentined and
            // then exited slowly (buffer flush, destructors, shutdown
            // handlers outliving the collect grace) is reaped through the
            // bounded windows as hygiene and the run SUCCEEDS. The pre-fix
            // false alarm: `bin/phpdup analyze vendor` on default workers
            // streamed every record and still died exit 1 because the grace
            // SIGTERM landed on an already-completed worker.
            // shell-S10 fix (review L-2) stands UNTOUCHED for every child
            // that never sentined: collection is bounded and escalates
            // (WNOHANG grace → SIGTERM → SIGKILL) instead of an unbounded
            // blocking wait, so a SIGSTOPped or shutdown-stalled PARTIAL
            // stream turns into a descriptive throw, never a hung analyze;
            // shell-005's rule that a partially filled chunk is never
            // silently dropped — including the child that raced past the
            // fast-fail's WNOHANG window and is met here — is the verdict
            // this pass still owns.
            foreach ($pids as $idx => $childPid) {
                // Dealt with whatever the outcome — reaped, vanished, or
                // escalated past the graces (the child has then taken a
                // terminal signal): the finally must never wait on it again.
                unset($pids[$idx]);
                $status = 0;
                if ($sawDone[$idx] ?? false) {
                    // Hygiene-only reap: the same bounded ladder, zero
                    // verdict riding on it. The stream proved the chunk
                    // complete the moment the sentinel frame parsed; an
                    // uncollectable survivor is abandoned (see
                    // collectVerificationChild), never diagnosed.
                    self::collectVerificationChild($idx, $childPid, $status, true);
                    continue;
                }
                $collected = self::collectVerificationChild($idx, $childPid, $status, false);
                if ($collected !== $childPid) {
                    // ECHILD/-1 without status and NO sentinel: the child
                    // vanished from under us with its contract unfulfilled.
                    throw new \RuntimeException(
                        "Worker $idx vanished before its exit status could be inspected and never wrote "
                        . 'its __done sentinel. Refusing to report a partial result stream as success.'
                    );
                }
                self::assertWorkerStatus($idx, $status, (string)($buffers[$idx] ?? ''));
            }
        } finally {
            foreach ($pipes as $sock) {
                @fclose($sock);
            }
            foreach ($pids as $pid) {
                // Only children NOT already collected by the drain loop or
                // the verification pass land here — the throw/cancel paths.
                // once-S106 (php-dup-finder-once-038): this leg's pre-fix
                // shape was SIGTERM + a BARE BLOCKING pcntl_waitpid, which
                // handed the finally's return to any child unable to
                // acknowledge TERM (stopped, or wedged in its own
                // shutdown). The blocking wait is gone: each straggler now
                // rides the vendored sugar-core BoundedShutdown ladder —
                // the shell-S12 comment at the cancel return already named
                // this leg "the TERM + bounded reap"; the code finally
                // agrees with the comment.
                self::terminateStraggler($pid);
            }
            // once-180: this run may just have enrolled stragglers of its
            // own (or an earlier one's); take the same non-blocking sweep a
            // fresh entry takes, so the final act of every teardown path —
            // clean, thrown, or cancelled — leaves the ledger shorter.
            self::reapAbandonedChildren();
        }
    }

    /**
     * The finally-leg ladder for one straggler: probe, and only if the
     * child still answers, the vendored TERM → bounded poll → KILL →
     * bounded poll sequence over raw signal numbers.
     *
     * NO DOUBLE-REAP: the pre-probe and every rung poll are the direct-
     * child WNOHANG `waitpid` that {@see BoundedShutdown::pidExited()}
     * doubles as its own reap, so a reaped child is never signalled and a
     * signalled child is reaped exactly once (the S100 sibling-sweep
     * posture stays orthogonal — this touches only the pool's own pids).
     * The budgets are the same scaled verification windows the
     * post-drain pass uses: the grace is a wait bound, not a patience
     * timer. A child that somehow survives the literal 9 inside them is
     * abandoned ONTO THE LEDGER ({@see $abandonedPids}), never waited on forever — the vendor class reserves that
     * kernel-wait shape for caller-side judgement, and the hygiene arm of
     * {@see collectVerificationChild()} applies the same doctrine.
     */
    private static function terminateStraggler(int $pid): void
    {
        // One probe identity for the pre-check and every rung of the
        // ladder: WNOHANG waitpid, which doubles as the reap. The state of
        // the child genuinely CHANGES between the seats (the ladder
        // signals it, time lets it die), so each rung must re-ask.
        $hasExited = static fn(): bool => BoundedShutdown::pidExited($pid);

        if ($hasExited()) {
            return; // already gone (the probe's WNOHANG step was the reap)
        }

        if (BoundedShutdown::escalate(
            static function (int $signal) use ($pid): void {
                @posix_kill($pid, $signal);
            },
            $hasExited,
            self::verifyGrace(self::VERIFY_TERM_GRACE_SECONDS),
            self::verifyGrace(self::VERIFY_KILL_GRACE_SECONDS),
        )) {
            return; // gone inside the budgets — the ladder's polls reaped it
        }

        // once-180: escalate() answered HONESTLY — the child still answers
        // after both windows, the kernel-wait shape the vendor class
        // reports rather than acts on ("caller-side judgement"). Pre-fix
        // this seat was a silent forget: enrol it, and the next pool entry
        // or straggler finally revisits it with a non-blocking probe; if it
        // died in the meantime the sweep's WNOHANG step reaps it, if it
        // vanished the sweep retires the pid. Never waited on forever.
        self::abandonChild($pid);
    }

    /**
     * Enrol a still-answering, already-detached child on the abandoned
     * ledger ({@see $abandonedPids}). Deduped — the hygiene arm and the
     * straggler ladder can hand in the same pid across runs, and the
     * ledger exists to be swept, not to be counted.
     */
    private static function abandonChild(int $pid): void
    {
        if ($pid > 0 && !\in_array($pid, self::$abandonedPids, true)) {
            self::$abandonedPids[] = $pid;
        }
    }

    /**
     * Non-blocking revisit of the abandoned ledger (php-dup-finder-once-180).
     * Each entry gets the SAME double-duty step the straggler ladder uses:
     * {@see BoundedShutdown::pidExited()} reaps a zombie and returns true,
     * answers false for a child still running (it outgrew our reach — the
     * kernel will reap it when it finally dies, nothing spins here), and
     * drops vanished pids via the ESRCH path. The ledger therefore only
     * ever holds what a sweep could not retire, costs one waitpid per
     * abandoned pid per entry, and never blocks.
     */
    private static function reapAbandonedChildren(): void
    {
        if (self::$abandonedPids === []) {
            return;
        }

        $stillHere = [];
        foreach (self::$abandonedPids as $pid) {
            if (!BoundedShutdown::pidExited($pid)) {
                $stillHere[] = $pid;
            }
        }
        self::$abandonedPids = $stillHere;
    }

    /**
     * Fold the consumed prefix out of one index's read buffer (shell-S25,
     * php-dup-finder-shell-026). Called when a worker stream goes away:
     * $buffers[$idx] must then hold EXACTLY the undrained tail that the
     * {@see assertWorkerStatus()} residue wording counts, and the cursor
     * retires with the pipe. One copy per closing worker, off the frame
     * path entirely.
     *
     * @param array<int,string> $buffers
     * @param array<int,int>    $readPos
     */
    private static function collapseReadBuffer(array &$buffers, array &$readPos, int $idx): void
    {
        $pos = $readPos[$idx] ?? 0;
        if ($pos > 0) {
            $buffers[$idx] = substr($buffers[$idx], $pos);
        }
        unset($readPos[$idx]);
    }

    /**
     * Bounded re-collection of one verification-pass child (shell-S10 fix,
     * review L-2). Mirrors the finally leg's SIGTERM posture and hardens it:
     * poll WNOHANG through the collect grace, then SIGTERM + its grace, then
     * SIGKILL + its grace. A child that somehow survives even SIGKILL without
     * ever becoming collectable raises a descriptive RuntimeException rather
     * than blocking the run forever (the kernel delivers SIGKILL through a
     * stop, so in practice this arm is a safety net, not an expected path).
     *
     * once-S12 (php-dup-finder-once-031): $sentinelSeen marks the hygiene-
     * only pass for a child whose stream already vouched for its chunk. The
     * ladder runs IDENTICALLY — same bounded windows, no widening — but the
     * exhausted arm abandons the child instead of throwing: there is no
     * verdict left to guard, and a child the kernel refuses to reap must
     * not be allowed to refuse a completed run. The caller already dropped
     * it from $pids, so the finally never waits on it either. Without a
     * sentinel the throw stands — a wedged incomplete chunk IS the failure
     * the error names.
     *
     * @return int the child's pid once reaped (inspect $status), -1 when
     *              it vanished from under the pool before a window closed,
     *              or 0 when a SENTINELED child outlived every window and
     *              was abandoned
     * @throws \RuntimeException when no window reaped a SENTINEL-LESS child
     *              and it never vanished
     */
    private static function collectVerificationChild(int $idx, int $childPid, int &$status, bool $sentinelSeen): int
    {
        // once-S106 (php-dup-finder-once-038): the rungs are the vendored
        // ladder's now — waitBounded for the signal-free collect grace,
        // escalate() for the TERM/KILL pair. The three terminal outcomes
        // this method has always reported are captured by the poll closure
        // verbatim: reaped pid, -1 vanished (ECHILD), or window-exhausted.
        // The windows themselves are UNCHANGED product budgets (scaled
        // through the existing seam), exactly as the vendor doc-block
        // demands: "Callers bring their own budgets; only the sequence,
        // the poll and the literal-signal doctrine are shared."
        /**
         * @var int $terminal mutated through the by-reference capture in
         *                  the closure below (0 while the child still
         *                  answers the polls; the poll tick writes the
         *                  terminal pid or -1 there) — annotated so the
         *                  type does not narrow to the initial literal.
         */
        $terminal = 0;
        $isGone = static function () use ($childPid, &$status, &$terminal): bool {
            $collected = self::verificationTick($childPid, $status);
            if ($collected === $childPid || $collected === -1) {
                $terminal = $collected;

                return true;
            }

            return false;
        };

        if (!BoundedShutdown::waitBounded($isGone, self::verifyGrace(self::VERIFY_COLLECT_GRACE_SECONDS))) {
            BoundedShutdown::escalate(
                static function (int $signal) use ($childPid): void {
                    @posix_kill($childPid, $signal);
                },
                $isGone,
                self::verifyGrace(self::VERIFY_TERM_GRACE_SECONDS),
                self::verifyGrace(self::VERIFY_KILL_GRACE_SECONDS),
            );
        }

        if ($terminal !== 0) {
            return $terminal; // reaped pid, or -1 vanished
        }
        if ($sentinelSeen) {
            // once-180: enrol the spent-budget child on the abandoned
            // ledger instead of forgetting it — sentinel-vouched, so this
            // is hygiene detach, never a diagnosis; the next pool entry
            // or straggler finally revisits it non-blocking.
            self::abandonChild($childPid);
            return 0; // hygiene budget spent; the stream already vouched
        }
        throw new \RuntimeException(sprintf(
            'Worker %d (pid %d) was still not collectable %.1f s after SIGTERM and %.1f s after SIGKILL '
            . '(on top of a %.1f s collect grace). Refusing to block the run on a wedged child.',
            $idx,
            $childPid,
            self::verifyGrace(self::VERIFY_TERM_GRACE_SECONDS),
            self::verifyGrace(self::VERIFY_KILL_GRACE_SECONDS),
            self::verifyGrace(self::VERIFY_COLLECT_GRACE_SECONDS),
        ));
    }

    /**
     * ONE non-blocking WNOHANG step against a verification child — the
     * poll the vendored {@see BoundedShutdown::waitBounded()} drives. The
     * window arithmetic that used to live in a private loop here is the
     * vendor's monotonic-clock budget now (once-S106); this method answers
     * only the question for a single tick.
     *
     * EINTR from waitpid only means a signal interrupted the call — it is
     * answered 0 ("still there"), which lets the vendor keep polling
     * inside the window; any other -1 (ECHILD) is "vanished".
     *
     * @return int the child's pid (reaped this tick), 0 (still running or
     *              interrupted), or -1 (vanished from under the pool)
     */
    private static function verificationTick(int $childPid, int &$status): int
    {
        $collected = @pcntl_waitpid($childPid, $status, WNOHANG);
        if ($collected === $childPid) {
            return $childPid;
        }
        if ($collected === -1
            && function_exists('pcntl_get_last_error')
            && pcntl_get_last_error() === PCNTL_EINTR
        ) {
            return 0;
        }

        return $collected === -1 ? -1 : 0;
    }

    /**
     * The stream contract's verdict for one reaped child whose __done
     * sentinel NEVER arrived (shell-005): exit(0) with the sentinel
     * observed is the only accepted ending, so without the sentinel every
     * terminal status is the death of an incomplete chunk — signal deaths,
     * nonzero exits and clean exits alike throw, each with the strongest
     * diagnosis the wire provided.
     *
     * once-S12 (php-dup-finder-once-031): a SENTINELED child never reaches
     * this verdict — the verification pass classifies by sentinel presence
     * BEFORE any escalation, and the pre-fix post-sentinel refusal
     * ("killed … after its __done sentinel") retired with that ruling:
     * after the sentinel the contract is complete, and what a process still
     * doing its exit work does on the way out is post-contract noise, not
     * result-stream data. Nothing here may be reached with a fulfilled
     * contract.
     *
     * An __error frame is NOT diagnosed here — decodeFrame's caller throws
     * the moment such a frame parses, carrying the child's message verbatim
     * ("Worker $idx failed: <message+trace>"), which is the "throw with the
     * child's message frame when present" posture. This verifier owns the
     * cases where no frame ever arrived.
     *
     * @param string $residue undrained bytes left in that index's buffer
     *                        (a half-written frame from the death moment).
     */
    private static function assertWorkerStatus(int $idx, int $status, string $residue): void
    {
        if (pcntl_wifsignaled($status)) {
            $signal = pcntl_wtermsig($status);
            throw new \RuntimeException(sprintf(
                'Worker %d was killed by signal %d (%s) mid-chunk%s; its stream never reached the '
                . '__done sentinel. Refusing to report a partial result stream as success.',
                $idx,
                $signal,
                self::signalName($signal),
                $residue !== '' ? sprintf(' (%d bytes of a half-written frame were still in the pipe)', strlen($residue)) : '',
            ));
        }
        $exit = pcntl_wifexited($status) ? pcntl_wexitstatus($status) : -1;
        if ($exit !== 0) {
            throw new \RuntimeException(sprintf(
                'Worker %d exited with status %d mid-chunk without completing its sentinel. '
                . 'Refusing to report a partial result stream as success.',
                $idx,
                $exit,
            ));
        }
        // Clean exit, sentinel never seen — same taxonomy as the signal
        // arms above, worded by the strongest fact the wire left behind.
        throw new \RuntimeException(sprintf(
            'Worker %d exited cleanly without its __done sentinel%s. The chunk was dropped '
            . 'without completing; refusing to report a partial result stream as success.',
            $idx,
            $residue !== '' ? sprintf(' (%d bytes of a half-written frame were still in the pipe)', strlen($residue)) : '',
        ));
    }

    /** Best-effort name for the worker-killing signals a bounded answer helps with. */
    private static function signalName(int $signal): string
    {
        return match ($signal) {
            SIGKILL => 'SIGKILL',
            SIGSEGV => 'SIGSEGV',
            SIGABRT => 'SIGABRT',
            SIGBUS  => 'SIGBUS',
            SIGFPE  => 'SIGFPE',
            SIGPIPE => 'SIGPIPE',
            SIGTERM => 'SIGTERM',
            SIGINT  => 'SIGINT',
            default => 'unnamed',
        };
    }

    /**
     * once-S45 (php-dup-finder-once-049): make the pool's kill switch real in
     * a forked child, whatever the parent had armed before forking.
     *
     * fork() copies the parent's signal disposition wholesale. Under the TUI
     * (Program::catchInterrupts), the CLI SignalHandler, `serve`, or the watch
     * loop, the parent has pcntl_async_signals(true) plus userland handlers
     * installed for exactly the signals the pool's lifecycle routes through —
     * and the handlers' cooperative contract is "stop the PARENT's loop", so
     * in a child they run and RETURN. A teardown SIGTERM then does nothing:
     * the worker lives out its whole chunk while the finally's blocking
     * pcntl_waitpid waits with it (measured abandon 2.84 s against 0.21 s —
     * the finding's timing differential).
     *
     * So the child's first act, before it closes fds or touches the task, is:
     *   1. async delivery OFF — inherited userland handlers must not fire at
     *      VM tick points inside the worker, and
     *   2. every signal in {@see CHILD_DISARM_SIGNALS} reset to SIG_DFL — the
     *      kernel's default action (terminate) restored for the kill-switch
     *      set.
     *
     * The reset is UNCONDITIONAL, not "only where a handler was installed":
     * an inherited SIG_IGN swallows the kill just as silently as a returning
     * handler (same immortal shape, different disposition), and even a
     * legitimate inherited handler is the PARENT's code — it belongs nowhere
     * inside a worker. The task closure runs after the disarm, so a worker
     * with a genuine need may arm its own handlers. Signals outside the
     * terminate class the lifecycle routes (SIGWINCH, SIGTSTP/SIGCONT) keep
     * the inherited posture untouched, and SIGPIPE keeps PHP's own internal
     * handler: its EPIPE→fwrite(false) taxonomy is shell-S13's domain, not a
     * kill switch. A kill delivered before this method finished is already
     * pending — with the disposition now SIG_DFL the kernel applies the
     * default action on delivery, so the worker dies anyway.
     *
     * This runs ONLY in the child branch of the fork (or, in pins, through a
     * reflection seam); the serial fallback executes the task in the parent
     * and must leave the parent's own posture exactly as its owner armed it.
     */
    private static function disarmInheritedSignals(): void
    {
        if (!function_exists('pcntl_signal')) {
            return; // no ext-pcntl: no inherited userland posture to shed
        }
        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(false);
        }
        foreach (self::CHILD_DISARM_SIGNALS as $signal) {
            pcntl_signal($signal, SIG_DFL);
        }
    }

    /**
     * once-S100 (php-dup-finder-once-212, PROC-09): shed every inherited
     * socketpair PARENT end a forked worker woke holding.
     *
     * fork() copies the parent's WHOLE fd table, and the fork loop
     * registers each pair's parentEnd into $pipes before forking the NEXT
     * worker — so every later child carried readable duplicates of all its
     * earlier siblings' parent ends. Two hazards ride those stale copies:
     * a worker can fread (and consume) the records the parent is waiting
     * for on a SIBLING's stream — one cross-child read starves the parent's
     * drain and falsifies the sibling's chunk — and after an uncatchable
     * parent death the extra read ends keep unrelated sockets alive,
     * delaying awaitWritable()'s EPIPE self-heal to reverse-fork order, on
     * top of a fd tax that grows with the pool.
     *
     * PHP userland cannot enumerate the fd table, so the parent's pipe
     * registry IS the exhaustive list of socketpair ends this fork boundary
     * creates: the child sweeps $pipes wholesale. This iteration's own
     * parentEnd is not in it (the parent registers after the fork) and the
     * caller sheds it beside this call; the child's task end lives only in
     * $childEnd — the parent closed its own duplicate before this fork
     * could ever happen. fclose() on a fork-duplicated fd touches only the
     * closing process's table: the parent's ends and every live sibling's
     * ends stay exactly as they were.
     *
     * @param array<int, resource> $siblingParentEnds the parent's $pipes map as of this fork
     */
    private static function closeInheritedParentEnds(array $siblingParentEnds): void
    {
        foreach ($siblingParentEnds as $inheritedParentEnd) {
            @fclose($inheritedParentEnd);
        }
    }

    /**
     * Decode one framed worker record, failing loud on anything the stream
     * contract forbids, and return the decoded value otherwise.
     *
     * Three reject classes, all previously silent corruption or silent
     * slowness:
     *  - @unserialize() returning false on a non-decodable payload. A valid
     *    record can never serialize to an invalid payload (writeRecord owns
     *    the encoder), so false here means a broken/truncated frame — the
     *    old code yielded that false straight into the results stream.
     *  - an object whose class is missing from the allow-list arriving as
     *    __PHP_Incomplete_Class (a wire type whose author forgot to
     *    extend the list, or a child coaxed into serializing one).
     *    Pre-S11 the guard was a recursive walk of the WHOLE decoded
     *    graph run over EVERY frame — measured at 2.13x the cost of the
     *    unserialize it gated (447 ms scan vs 210 ms decode). shell-S11
     *    replaced the unconditional walk with a C-speed candidate pass
     *    over the frame's own bytes
     *    ({@see SerializedClassAllowList::firstUnallowlistedClassHeader()}):
     *    the serializer spells a literal class header for every
     *    instance it writes, so a frame whose headers all name classes
     *    that are on the list AND resolvable provably cannot decode an
     *    incomplete — it skips the walk entirely. Any doubt (an off-
     *    list name, a forged header framing, an enum token) routes the
     *    frame through the shared graph walk for the baseline verdict.
     *    Decision-equivalence is pinned in WorkerPoolTest: poison
     *    nested three deep is still refused by name, serialized-
     *    lookalike bait still yields, real graph-wire records still
     *    restore DAG-shared.
     *    Side effect worth naming: a blocked class parked in a TYPED
     *    slot used to escape decodeFrame as a raw "Cannot assign
     *    __PHP_Incomplete_Class to property ..." TypeError mid-decode;
     *    the suspect path now refuses it descriptively instead.
     *
     * Sentinel precedence is unaffected: __error/__done frames are plain
     * arrays of string/bool (the child writes only those shapes) — zero
     * class headers, so the gate clears them and both guards can never
     * fire on a well-formed control frame before the caller inspects it.
     *
     * @param list<class-string> $allowList
     */
    private static function decodeFrame(int $idx, string $payload, array $allowList): mixed
    {
        $suspect = SerializedClassAllowList::firstUnallowlistedClassHeader($payload, $allowList);
        try {
            $record = @unserialize($payload, ['allowed_classes' => $allowList]);
        } catch (\TypeError $t) {
            if ($suspect === null || $suspect === SerializedClassAllowList::SCAN_UNDECIDABLE) {
                throw $t; // nothing to name — the baseline's own escape, kept verbatim
            }
            // A blocked class parked in a typed slot of an allowed
            // class: PHP throws WHILE assigning the incomplete, mid-
            // decode. The frame was named by the header gate anyway —
            // refuse descriptively rather than leak the type system.
            throw self::blockedFrameException($idx, $suspect);
        }
        if ($record === false) {
            $preview = addcslashes(substr($payload, 0, 32), "\0..\37\177..\377");
            throw new \RuntimeException(
                "Worker $idx sent a frame that failed to decode: unserialize() returned false for " .
                strlen($payload) . " bytes (payload starts: \"$preview\"). " .
                'Refusing to continue with corrupt data.'
            );
        }
        if ($suspect === null) {
            return $record; // gate-cleared: the walk could only have found nothing
        }
        $blocked = SerializedClassAllowList::findIncompleteClass($record);
        if ($blocked === SerializedClassAllowList::SCAN_UNRESOLVED) {
            // The graph walk is bounded; an out-budget frame can be
            // neither screened nor trusted, so it fails loud rather
            // than yielding unchecked data (the stores' miss posture
            // has no wire analogue).
            throw new \RuntimeException(
                "Worker $idx sent a frame the class-header gate could not clear AND whose " .
                'decoded graph exceeded the blocked-class scan budget — refusing to yield unchecked data.'
            );
        }
        if ($blocked !== null) {
            throw self::blockedFrameException($idx, $blocked);
        }
        // Bait or restored-real: the unlisted name was spelled only
        // inside string data (or an E: token that decodes to a real
        // enum) and the authoritative walk cleared the graph — the
        // baseline chain walked the same graph and yielded here too.
        return $record;
    }

    /**
     * The one blocked-class refusal wording, shared by the typed-slot
     * refusal and the graph-walk refusal so every blocked frame speaks
     * identically (WireTest pins: the message carries 'allow-list' and
     * the offending name).
     */
    private static function blockedFrameException(int $idx, string $blocked): \RuntimeException
    {
        return new \RuntimeException(
            "Worker $idx sent a frame embedding an object of class '$blocked', which is missing from the " .
            "unserialize allow-list (SerializedClassAllowList::blockCacheClasses()) — " .
            'extend the allow-list for the new wire class. Refusing to continue with corrupt data.'
        );
    }

    /**
     * Write one length-prefixed frame, coping with partial writes LINEARLY.
     *
     * shell-S13 (php-dup-finder-shell-050): a record bigger than the socket
     * buffer leaves fwrite short of the framed length — the kernel answers
     * with a partial count when only part of the window fits and with 0 when
     * the peer queue is full. The pre-fix loop was broken for exactly that
     * shape twice over: it re-sliced the whole shrinking remainder per
     * attempt (quadratic copies under backpressure) AND it treated every
     * short/zero return as fatal, silently truncating the frame — a stalled
     * parent then produced a corrupt stream whose tail never existed,
     * laundered into the pool as if it had been delivered.
     *
     * Now: a fixed {@see WRITE_WINDOW} cursor walks the original framed
     * string (each copy is bounded, total work linear); any accepted byte
     * advances the cursor and the write resumes at it; a zero return is
     * resolved by the stream's own mode via {@see awaitWritable()} — never
     * a busy-spin, never a give-up mid-frame. A hard stream error (false:
     * a closed parent end, EPIPE) and a permanently stalled stream still
     * end the write, and the unchanged error taxonomy routes them: the
     * half-written frame is met by the drain loop's EOF path and S10's
     * exit-status check refuses a sentinel-less stream — the stuck peer
     * surfaces there instead of being absorbed here.
     *
     * @param resource $stream
     * @param mixed $record  serialized TResult or a {__done:true} / {__error:string} sentinel
     */
    private static function writeRecord($stream, mixed $record): void
    {
        // once-S74 / once-089: the shared codec owns the frame shape and
        // its cap. An oversized record is an explicit protocol error at
        // emit time — in the child this throw rides the existing
        // __error/sentinel taxonomy (the parent surfaces "Worker $idx
        // failed: Framing: …"), never a silently unbounded frame. The
        // production call passes no ceiling argument: Framing's
        // MAX_FRAME_BYTES is the wire policy.
        $framed  = Framing::encode($record);
        $cursor  = 0;
        $total   = strlen($framed);
        $stalled = 0;

        while ($cursor < $total) {
            // Fixed window into the original string — never the shrinking
            // remainder (shell-050: each copy is at most WRITE_WINDOW bytes).
            $n = @fwrite($stream, substr($framed, $cursor, self::WRITE_WINDOW));
            if ($n === false) {
                return; // broken pipe / hard error: the pool surfaces the dead child
            }
            if ($n === 0) {
                if ($stalled >= self::WRITE_STALL_LIMIT || !self::awaitWritable($stream)) {
                    return; // a stall or an unwaitable refusal: end, do not spin
                }
                $stalled++;
                continue; // retry the SAME window from the SAME cursor — linear resume
            }
            $cursor += $n;
            $stalled = 0;
        }
    }

    /**
     * Park (event-driven, no busy-spin) until $stream may accept bytes again.
     *
     * shell-S13 mode honesty: the same `fwrite() === 0` return means two
     * different things depending on how the stream is armed. A BLOCKING
     * stream has already waited in the kernel for whatever it could get, so
     * zero there is an error posture — return false and let the caller end
     * the write on the existing surfacing path. A NON-BLOCKING stream
     * reports a full peer queue with zero; that is a pause, not a death, and
     * the frame must survive it, so wait on the stream's writability through
     * stream_select: the select call sleeps in the kernel until the peer
     * drains (the one-second pulse is the wake-up clock, never a spin
     * interval, and it doubles as the EINTR re-check cadence, mirroring the
     * drain loop above). A stream select can keep no answer for at all
     * (EINTR, or a type it cannot cast — the latter also throws ValueError,
     * which folds into the same posture) gets two pulses before the wait is
     * declared mute: an isolated EINTR resumes the normal wait, a mute
     * stream stops instead of spinning on it.
     *
     * There is deliberately no self-imposed write deadline: the child that
     * reaches this wait is streaming to the parent's drain, and the lifecycle
     * that decides the parent is gone or cancelled already exists (S12's
     * cooperative cancel + the finally's SIGTERM/reap, with once-S45 keeping
     * that kill switch real; a closed peer unwinds to the false arm in
     * {@see writeRecord()}). Laundering a stuck-but-alive reader into a
     * timeout here would drop frames the pool may still collect.
     *
     * @param resource $stream
     */
    private static function awaitWritable($stream): bool
    {
        // stream_get_meta_data() documents 'blocked', but not every wrapper
        // reports it (php://temp carries no such key at runtime), so the
        // mode default is supplied as a key-union rather than trusting the
        // offset to exist.
        $meta = (array) @stream_get_meta_data($stream) + ['blocked' => true];
        if ($meta['blocked'] !== false) {
            // Blocking mode (or a stream that cannot name its mode): the
            // zero return is already the kernel's final word on this write.
            return false;
        }

        $unanswered = 0;
        while (true) {
            $read     = [];
            $write    = [$stream];
            $except   = null;
            $selectOk = true;
            try {
                $ready = @stream_select($read, $write, $except, self::WRITE_WAIT_PULSE_SECONDS, 0);
            } catch (\ValueError) {
                $ready   = false; // no castable stream array: select cannot answer for this stream
                $selectOk = false;
            }
            if ($ready === false) {
                if (function_exists('pcntl_signal_dispatch') && $selectOk) {
                    pcntl_signal_dispatch(); // EINTR posture: service handlers, then re-ask
                }
                if (++$unanswered >= 2) {
                    return false; // a mute stream is not a stream we can wait on
                }
                continue; // give it one more pulse: an isolated EINTR must not truncate
            }
            if ($ready === 0) {
                continue; // the peer has not drained yet — sleep in the kernel, not in a loop
            }
            return true; // writable again: retry the same window
        }
    }

    /**
     * shell-S28 (php-dup-finder-shell-029): cost-weighted chunking replaces
     * the old `array_chunk` count split.
     *
     * Equal counts of UNEQUAL files made one child the straggler the whole
     * select-loop waits out: on a corpus where one path is 100× the bytes
     * of its neighbours, a contiguous slice that lands on the fat files
     * runs long after its siblings have sent their sentinels. LPT (longest
     * processing time first) greedy walks the items in descending weight
     * and hands each to the lightest-loaded bin — the classic static
     * schedule, within a 4/3 factor of optimal, and every item still goes
     * to exactly one child.
     *
     * Determinism: the descending sort breaks weight ties on original
     * position (a total order, so sort stability cannot leak into the
     * schedule), the lightest-bin scan takes the LOWEST index on a
     * load tie, and each bin is re-emitted in original order. Same items +
     * same worker count ⇒ byte-identical assignment, pinned in tests.
     *
     * Weights are honest costs, never guesses: a readable path weighs its
     * filesize (zero-byte floors to UNMEASURABLE_ITEM_WEIGHT like every
     * other floor), and anything the parent cannot stat — integers, pair
     * arrays, Cluster objects, vanished or unreadable paths — floors to the
     * same constant. All-equal weights degenerate to round-robin: the
     * equal-COUNT protocol the non-path lanes always had, bin for bin.
     *
     * The wire protocol is untouched: children still receive a fixed item
     * list (through the forked memory — there was never a parent→child
     * frame and none is added), no per-item cost frames travel anywhere,
     * and Framing's caps stay in single truth. Only which items SHARE a
     * chunk moves; the multiset union of all chunks is the input.
     *
     * @template T
     * @param list<T> $items
     * @param int $n worker count (≥ 2 by the time runStreaming gets here)
     * @return list<list<T>> non-empty chunks; empty bins are dropped rather
     *         than forked (the count-split never produced an empty chunk,
     *         and a child with no items is a child with nothing to sentine)
     */
    private static function chunkInto(array $items, int $n): array
    {
        $weights = [];
        foreach ($items as $index => $item) {
            $weights[$index] = self::chunkWeight($item);
        }

        // Descending weight; an equal-weight pair keeps input order. The
        // index tie-break makes this a TOTAL order, so usort's (stable)
        // behaviour and any future re-sort cannot shift the schedule.
        $order = array_keys($weights);
        usort($order, static fn (int $a, int $b): int => $weights[$b] <=> $weights[$a] ?: $a <=> $b);

        $loads = array_fill(0, $n, 0);
        $bins  = array_fill(0, $n, []);
        foreach ($order as $index) {
            $lightest = 0;
            for ($bin = 1; $bin < $n; $bin++) {
                if ($loads[$bin] < $loads[$lightest]) {
                    $lightest = $bin;
                }
            }
            $bins[$lightest][] = $index;
            $loads[$lightest] += $weights[$index];
        }

        $chunks = [];
        foreach ($bins as $bin) {
            if ($bin === []) {
                continue; // only possible when $n outruns the items
            }
            sort($bin); // original order inside the chunk
            $chunk = [];
            foreach ($bin as $index) {
                $chunk[] = $items[$index];
            }
            $chunks[] = $chunk;
        }
        return $chunks;
    }

    /**
     * shell-S28: the per-item cost a chunk is weighted by — filesize() for
     * a path the parent can stat, the documented floor for everything else.
     * The floor is a HONEST cost statement, not a guess: an unreadable or
     * vanished path will fail (or skip) near-instantly in the child, and a
     * zero-byte file parses empty, so weighing any of them as one unit
     * keeps the fat files off the straggler's pile without pretending to
     * know a size the filesystem will not give.
     *
     * sh-03 (php-dup-finder-shell-003): the DECLARED-WEIGHT arm. A dispatch
     * batch minted through {@see self::weightedBatch()} carries its own cost
     * (the refactor lane's member-file span) through this same channel, so
     * the LPT schedule balances the real per-child load instead of dealing
     * cluster-counts. The pool stays payload-agnostic — it reads an int the
     * producer vouched for, never a shape-specific guess — and no other
     * lane is touched: path strings, integers and plain arrays carry no
     * 'weight' key and floor exactly as before. The wire stays byte-for-byte
     * the old dialect: batch items reach children through the forked memory
     * like every other item list, and the floor law binds the declared cost
     * the same way it binds a measured one.
     */
    private static function chunkWeight(mixed $item): int
    {
        $declared = self::declaredBatchWeight($item);
        if ($declared !== null) {
            return max(self::UNMEASURABLE_ITEM_WEIGHT, $declared);
        }
        if (!is_string($item)) {
            return self::UNMEASURABLE_ITEM_WEIGHT;
        }
        $size = @filesize($item);
        if ($size === false) {
            return self::UNMEASURABLE_ITEM_WEIGHT;
        }
        return max(self::UNMEASURABLE_ITEM_WEIGHT, $size);
    }

    /**
     * sh-03: the one batch-shape reading — shared by {@see self::chunkWeight()}
     * (its consume arm) and the mint-side signature of
     * {@see self::weightedBatch()} — a batch is exactly a declared int cost
     * over a payload list in that key order, so the producer cannot mint a
     * mis-shaped one and the scheduler cannot half-parse a foreign array that
     * merely happens to carry the keys. Answers the declared cost or null
     * (never a batch), which keeps every non-batch item on the old floors.
     */
    private static function declaredBatchWeight(mixed $item): ?int
    {
        if (!is_array($item)) {
            return null;
        }
        $weight = $item['weight'] ?? null;
        $items  = $item['items'] ?? null;
        if (array_keys($item) !== ['weight', 'items'] || !is_int($weight) || !is_array($items)) {
            return null;
        }
        return $weight;
    }

    /**
     * sh-03 (php-dup-finder-shell-003): mint one cost-carrying dispatch
     * batch — the funded locality unit for lanes whose items are not
     * single stat-able paths. The refactor lane groups clusters by shared
     * member file and hands each group here, so one file's AST load stays
     * inside one child (RefactorStage::localityBatches()).
     *
     * This is a DISPATCH-side shape only: batch items are dealt to children
     * through the forked memory exactly like bare items were, no frame of
     * the streaming dialect names or carries them, and {@see self::chunkInto()}
     * still guarantees the conservation law (every batch to exactly one
     * child; the multiset union of the chunks is the input).
     *
     * @template T
     * @param list<T> $items
     * @return array{weight:int, items:list<T>}
     */
    public static function weightedBatch(int $weight, array $items): array
    {
        if ($weight < 0) {
            throw new \InvalidArgumentException('weightedBatch cost must be a non-negative int (the floor law caps it at 1 downstream).');
        }
        return ['weight' => $weight, 'items' => $items];
    }
}
