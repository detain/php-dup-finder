<?php
declare(strict_types=1);

namespace Phpdup\Watch;

use Phpdup\Scanning\FileScanner;
use Psr\Log\LoggerInterface;
use React\EventLoop\Loop;
use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;
use SplFileInfo;

/**
 * Unified file watcher with native backend support and polling fallback.
 *
 * Detects new, modified, and deleted files by integrating with React's
 * event loop. Uses inotify on Linux and periodic polling as a portable
 * fallback. Native FSEvents support (macOS) is planned for a future release
 * when a suitable PHP extension is available.
 *
 * ## Hint → debounce → diff → ONE dispatch (php-dup-finder-shell-024)
 *
 * Raw backends never call the consumer per event any more. An inotify
 * event or a poll tick is only a HINT that something may have changed;
 * the first hint after an idle period arms a one-shot debounce timer
 * ({@see FileWatcher::DEBOUNCE_SECONDS}, tunable, deliberately not a CLI
 * flag). When the window expires, `flush()` performs the authoritative
 * pass:
 *
 *  - re-enumerate watchable files through {@see FileScanner::scan()},
 *    which is the single home of both the PHP-extension predicate
 *    (`looksLikePhp` — reused, never forked here), the shell-006
 *    symlink containment posture (out-of-root and root-re-entering
 *    links are pruned, so the watcher cannot follow them either), and
 *    the exclude verdicts this watcher applies (see below), and
 *  - diff that list against the snapshot, rebase the snapshot, and
 *  - dispatch the consumer ONCE with the whole coalesced batch.
 *
 * Consequences the consumer can rely on: a burst of edits inside one
 * window is a single callback; a touch of a non-PHP file changes nothing
 * in the enumerated set and dispatches nothing at all; changes landing
 * DURING a dispatch are caught by the next window's diff against the
 * post-dispatch rebase (nothing mid-run is lost, nothing is restarted
 * per event — the once-086 A-16/A-19 halves). A consumer that instead
 * DEFERS dispatch while a run is in flight (the TUI watch leg gates on
 * viewState->analysisComplete) relies on the ledger described next: the
 * rebase-before-dispatch ordering means the next window's diff will NOT
 * re-see the deferred paths, so `pendingChanges` IS the deferred window
 * and the replay-on-completion is what keeps the :39-44 promise.
 *
 * ## Deferred window: cap + newest-wins (php-dup-finder-once-154)
 *
 * Every dispatched batch is recorded into {@see pendingChanges()} in
 * newest-first insertion order (a re-touched path moves to the tail).
 * A consumer that never rebases would grow that ledger at the churn
 * rate, so the coalescing ceiling {@see MAX_PENDING_PATHS} bounds it:
 * overflow evicts the OLDEST deferred entries, accumulates the count
 * in {@see droppedPendingChanges()}, and logs exactly one observable
 * warning per overflow episode (the WatchRunner pause-note posture —
 * the episode closes when a rebase clears the ledger). Evicting a path
 * costs no correctness: the replay owes the consumer ONE re-analysis
 * pass over the tree, and a full scan sees every file whatever the
 * ledger still lists. The consumer-side half of the replay rides
 * Command.php's watch leg (once-S29 / php-dup-finder-once-053).
 *
 * ## Coherence (php-dup-finder-once-051 / 086 / 094)
 *
 * - **Recursive inotify.** The kernel watch set covers the scan root and
 *   EVERY existing watchable subdirectory ({@see collectInotifySetupDirs()}),
 *   follows directory creation under watched parents, and ADOPTS
 *   directories moved in whole — an IN_MOVED_TO arrival is walked to the
 *   same depth as the start-time walk, so an edit below a just-moved-in
 *   branch wakes the debounce instead of waiting for a poll rescan
 *   (shell-S11). The HIGH finding's "only the root is watched" backend
 *   asymmetry is closed in every direction.
 * - **Bounded wd bookkeeping.** IN_DELETE_SELF/IN_IGNORED sit in the
 *   mask; a self-destroyed watch drains its `wdToPath` entry, so the map
 *   tracks the live kernel set instead of growing across churn.
 * - **Size-aware poll key.** The snapshot stores `mtime:size` composites
 *   ({@see statKey()}); an edit that lands within the mtime resolution
 *   but moves bytes (exFAT/FAT cards, editor fsync races) is seen.
 * - **Config::exclude honored in BOTH backends.** The glob list supplied
 *   via the constructor or {@see applyExcludes()} drives the poll
 *   enumeration (through FileScanner itself), the inotify setup walk, and
 *   the new-directory watch decision alike.
 *
 * ## Loop survival (php-dup-finder-once-055)
 *
 * Every callback this class registers with the event loop — the debounced
 * flush timer, the inotify read listener, the poll tick — runs inside
 * {@see guardedCallback()}. React's `Loop::run()` aborts when a throw
 * escapes a listener, so before this wrap one exploding consumer (or one
 * internal failure in a wake leg) terminated the whole watch daemon from
 * under WatchRunner — whose `dispatchGuarded()` catch-all covers only the
 * dispatch legs WatchRunner itself runs, never the callbacks registered
 * HERE. With the wrap, a Throwable from any loop edge degrades to one
 * logged note naming the surface and the crash, and the loop keeps
 * running: the next hint re-arms the window and the next change still
 * dispatches. Known trade: a window whose dispatch died is not
 * redelivered — flush() rebases the snapshot before calling the consumer
 * (the once-086 mid-run guarantee), and a consumer that throws is failing
 * on its own surface.
 *
 * ## Snapshot lifecycle
 *
 * The watcher maintains an internal snapshot of known files and their
 * stat keys:
 * - Call {@see resync()} after each pipeline run to rebase the snapshot on
 *   the watcher's own enumeration (what a flush would diff against anyway).
 * - {@see syncFromFileList()} remains for callers that seed from an external
 *   list (the TUI watch leg). Such a list is only consistent with this
 *   watcher when it was produced under the SAME exclude view the watcher
 *   enumerates with; {@see applyExcludes()} rebases the snapshot itself, so
 *   a mid-life view swap never fabricates a phantom Created/Deleted batch.
 *   The TUI leg in Command.php currently seeds its exclude-shaped list
 *   into a watcher built without globs — the wiring half of that cure
 *   (`applyExcludes($config->exclude)` at that leg) rides its own Command
 *   lane; {@see resync()} is the glob-free alternative.
 * - Call {@see detectNewFiles()}, {@see detectModifiedFiles()}, and
 *   {@see detectDeletedFiles()} to diff a given file list against the
 *   snapshot and return the respective change sets.
 * - All three `detect*` methods read from the snapshot but do not modify it.
 *   Only {@see syncFromFileList()}, {@see resync()}, {@see applyExcludes()}
 *   and an internal flush update the snapshot.
 *
 * The consumer callback is invoked once per debounced flush with the
 * representative (last) change, its type, and the full coalesced batch.
 */
final class FileWatcher
{
    /**
     * Quiet window (seconds) that raw change hints are coalesced into a
     * single dispatch. Middle of the 150–500 ms band named by shell-024;
     * interactive watch latency stays imperceptible while a 100-file
     * touch collapses from 100 pipeline passes into one.
     */
    public const DEBOUNCE_SECONDS = 0.25;

    /**
     * Coalescing ceiling of the deferred window (php-dup-finder-once-154):
     * how many paths a paused consumer may be owed before the oldest
     * entries are evicted and the drop noted once. The default is
     * deliberately far above any interactive burst — it exists for the
     * pathological run (long analysis + a churn storm), not for normal
     * editing. Test-injectable through the constructor's 8th argument.
     */
    public const MAX_PENDING_PATHS = 1024;

    /** Allowed values of the $backend constructor argument. */
    public const BACKEND_AUTO    = 'auto';
    public const BACKEND_POLL    = 'poll';
    public const BACKEND_INOTIFY = 'inotify';

    // inotify event mask constants — matches PHP's inotify extension constants.
    // shell-S11: the MOVED pair previously held each other's label (kernel:
    // IN_MOVED_FROM=0x040, IN_MOVED_TO=0x080). Inert while both bits only
    // rode the union mask, but the adoption gate now BRANCHES on
    // IN_MOVED_TO, so the names must mean what they say — the drift guard
    // in FileWatcherTest (canonical roster + ext cross-check) pins this.
    private const IN_MODIFY      = 2;      // IN_MODIFY
    private const IN_MOVED_FROM  = 64;     // IN_MOVED_FROM (0x040): left a watched dir
    private const IN_MOVED_TO    = 128;    // IN_MOVED_TO (0x080): arrived in a watched dir
    private const IN_CREATE      = 256;    // IN_CREATE
    private const IN_DELETE      = 512;    // IN_DELETE
    private const IN_DELETE_SELF = 1024;   // IN_DELETE_SELF (0x400): watched dir removed
    private const IN_IGNORED     = 32768;  // IN_IGNORED (0x8000): kernel dropped the watch

    /**
     * Mask combining all events the watcher cares about. The self-destroy
     * pair (once-094) is what lets the read handler drain `wdToPath` the
     * moment the kernel retires a watch, instead of leaving dead entries
     * behind after directory deletions.
     */
    private const INOTIFY_MASK = self::IN_MODIFY | self::IN_CREATE | self::IN_DELETE | self::IN_MOVED_FROM | self::IN_MOVED_TO | self::IN_DELETE_SELF | self::IN_IGNORED;

    /** @var array<string,string> path -> "mtime:size" snapshot of known files */
    private array $snapshot = [];

    /** @var array<string,FileChangeType> paths that changed since last sync */
    private array $pendingChanges = [];

    /**
     * Effective coalescing ceiling of {@see self::$pendingChanges} —
     * the constructor seam or {@see self::MAX_PENDING_PATHS}.
     */
    private int $pendingCap;

    /**
     * Paths the cap has evicted since construction (observability of
     * once-154; the counter is cumulative, {@see stop()} reclaims it
     * with the rest of the diff state).
     */
    private int $droppedPendingPaths = 0;

    /** Whether the current overflow episode has already logged its note. */
    private bool $dropNoted = false;

    private bool $running = false;

    /** @var resource|null inotify file descriptor (Linux) */
    private $inotifyFd = null;

    /** @var array<int,string> watch descriptor -> watched path */
    private array $wdToPath = [];

    /** Loop actually driving this watcher (resolved in watch()). */
    private ?LoopInterface $activeLoop = null;

    private ?TimerInterface $flushTimer = null;

    private ?TimerInterface $pollTimer = null;

    /** @var (callable(string,FileChangeType,array<string,FileChangeType>):void)|null */
    private $changeCallback = null;

    /**
     * The exclude view both backends honor (once-086/094). Mutable via
     * {@see applyExcludes()} because WatchRunner learns the pipeline's
     * Config::exclude from the first dispatch state, while the watcher
     * itself is built (and in the TUI leg, started) before that state
     * exists.
     *
     * @var list<string>
     */
    private array $excludeGlobs;

    /**
     * The watchable-file enumerator. The PHP predicate + symlink
     * containment come from FileScanner itself (reused, never forked
     * here); the exclude globs ride this watcher's own view. warnOnSkip
     * stays off — the pipeline's own scan renders skip notes once per
     * pass; the watcher must not spray them from a timer callback.
     */
    private FileScanner $fileScanner;

    /**
     * @param float $pollInterval seconds between poll-backend ticks
     * @param list<string> $excludeGlobs Config::exclude globs the watcher
     *        must honor in both backends from the first flush (an empty
     *        list watches the whole tree — Callers whose exclude view
     *        arrives late use {@see applyExcludes()} instead).
     * @param ?int $maxPendingPaths coalescing ceiling of the deferred
     *        window (once-154): null takes {@see self::MAX_PENDING_PATHS};
     *        a positive override is the test seam the memory pin churns
     *        against a small cap. Refused at construction otherwise.
     */
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly string $scanRoot,
        private readonly float $pollInterval = 1.0,
        private readonly ?LoopInterface $loop = null,
        private readonly string $backend = self::BACKEND_AUTO,
        private readonly float $debounceSeconds = self::DEBOUNCE_SECONDS,
        array $excludeGlobs = [],
        ?int $maxPendingPaths = null,
    ) {
        if (!in_array($this->backend, [self::BACKEND_AUTO, self::BACKEND_POLL, self::BACKEND_INOTIFY], true)) {
            throw new \InvalidArgumentException("FileWatcher: unknown backend '{$this->backend}' (expected auto, poll or inotify)");
        }
        if ($maxPendingPaths !== null && $maxPendingPaths < 1) {
            throw new \InvalidArgumentException("FileWatcher: maxPendingPaths must be >= 1 (got {$maxPendingPaths})");
        }
        $this->pendingCap = $maxPendingPaths ?? self::MAX_PENDING_PATHS;
        $this->excludeGlobs = array_values($excludeGlobs);
        $this->fileScanner = new FileScanner($this->excludeGlobs, false);
    }

    /**
     * Start watching for file changes.
     *
     * @param callable(string $path, FileChangeType $type, array<string,FileChangeType> $batch): void $onChange
     *     Called ONCE per debounced flush. $path/$type carry the last
     *     change of the coalesced batch; $batch maps every changed path
     *     to its change type. Callbacks declaring only the first two
     *     parameters (the historical per-event shape) keep working: PHP
     *     ignores the extra positional argument.
     */
    public function watch(callable $onChange): void
    {
        if ($this->running) {
            return;
        }
        $this->running = true;
        $this->changeCallback = $onChange;
        $loop = $this->activeLoop = $this->loop ?? Loop::get();

        if ($this->backend === self::BACKEND_POLL) {
            $this->startPolling($loop);
            return;
        }
        if ($this->backend === self::BACKEND_INOTIFY) {
            if (!function_exists('inotify_init')) {
                $this->logger->warning('FileWatcher: inotify requested but the extension is unavailable, falling back to polling');
                $this->startPolling($loop);
                return;
            }
            $this->startInotify($loop);
            return;
        }

        // auto: inotify when the extension exists, portable poll otherwise.
        if (function_exists('inotify_init')) {
            $this->startInotify($loop);
            return;
        }
        $this->logger->info('FileWatcher: inotify not available, using polling backend (native FSEvents planned for future release)');
        $this->startPolling($loop);
    }

    /**
     * Stop watching and clean up resources: backends, a pending debounce
     * flush, and the diff state all drop together. Every fd/timer/map
     * resource acquired by a start path is released here (once-086
     * teardown symmetry; fenced by the fd-count test).
     */
    public function stop(): void
    {
        if (!$this->running) {
            return;
        }
        $this->running = false;

        if ($this->activeLoop !== null) {
            if ($this->flushTimer !== null) {
                $this->activeLoop->cancelTimer($this->flushTimer);
            }
            if ($this->pollTimer !== null) {
                $this->activeLoop->cancelTimer($this->pollTimer);
            }
        }
        $this->flushTimer = null;
        $this->pollTimer = null;

        $this->stopInotify();
        $this->snapshot = [];
        $this->pendingChanges = [];
        $this->droppedPendingPaths = 0;
        $this->dropNoted = false;
        $this->changeCallback = null;
    }

    /**
     * Rebase the snapshot on the watcher's OWN enumeration of the scan
     * root (FileScanner::scan — PHP predicate + containment + this
     * watcher's exclude view included). This is exactly the set the next
     * flush diffs against, so a resync after a completed pass can never
     * manufacture phantom "created" events out of an exclude-shape
     * mismatch between the pipeline's file list and the watcher's walk.
     */
    public function resync(): void
    {
        $this->rebaseSnapshot($this->collectWatchableFiles());
        $this->pendingChanges = [];
        $this->dropNoted = false;
    }

    /**
     * Adopt a Config::exclude glob view (once-086/094: the excludes the
     * pipeline scans under must be the excludes the watcher wakes under —
     * otherwise vendor/.git churn re-analyzes every tick, or an
     * exclude-shaped external seed fabricates a phantom Created batch).
     *
     * Replaces the enumerator and rebases the snapshot on the NEW view
     * immediately: a stale-view key left in the snapshot would classify
     * as a phantom Deleted against the first flush of the new view. The
     * inotify kernel watch set keeps any already-watched directories
     * (including ones a mid-life exclude now covers): a redundant wake
     * flushes to an empty diff and stays silent — the flush walk remains
     * the single authority. New directories are gated by the new view.
     *
     * @param list<string> $excludeGlobs
     */
    public function applyExcludes(array $excludeGlobs): void
    {
        $globs = array_values($excludeGlobs);
        if ($globs === $this->excludeGlobs) {
            return;
        }
        $this->excludeGlobs = $globs;
        $this->fileScanner = new FileScanner($globs, false);
        $this->resync();
    }

    /**
     * Sync the internal file snapshot from a caller-supplied file list.
     *
     * Consistency note (why this is NOT generally "just seed the list"):
     * flush() diffs against this watcher's OWN enumeration — PHP
     * predicate + containment + {@see applyExcludes()} view — so a
     * caller-supplied list shaped by different rules (the TUI watch leg
     * in Command.php currently seeds its exclude-shaped pipeline list
     * into a watcher that was never given the globs) leaves files out of
     * the snapshot and the next flush dispatches them as a phantom
     * Created batch. The watcher-side half of the once-S47 cure is
     * delivered: both backends now DO honor whatever view they were
     * given. The leg-side wiring (pass the globs / call applyExcludes,
     * or flip to {@see resync()}) rides Command.php's own lane.
     * WatchRunner already uses {@see resync()} + per-dispatch
     * {@see applyExcludes()} so enumeration and diffing share one
     * predicate.
     *
     * @param SplFileInfo[] $currentFiles
     */
    public function syncFromFileList(array $currentFiles): void
    {
        $this->rebaseSnapshot($currentFiles);
        $this->pendingChanges = [];
        $this->dropNoted = false;
    }

    /**
     * Detect newly-added files compared to the last snapshot.
     *
     * @param SplFileInfo[] $currentFiles
     * @return SplFileInfo[] newly-added files
     */
    public function detectNewFiles(array $currentFiles): array
    {
        $newFiles = [];
        foreach ($currentFiles as $file) {
            $path = $file instanceof SplFileInfo ? $file->getPathname() : (string)$file;
            if (!array_key_exists($path, $this->snapshot)) {
                $newFiles[] = $file;
            }
        }
        return $newFiles;
    }

    /**
     * Detect files that have disappeared since the last snapshot.
     *
     * @param SplFileInfo[] $currentFiles
     * @return array<string> paths of deleted files
     */
    public function detectDeletedFiles(array $currentFiles): array
    {
        $currentPaths = [];
        foreach ($currentFiles as $file) {
            $path = $file instanceof SplFileInfo ? $file->getPathname() : (string)$file;
            $currentPaths[$path] = true;
        }

        $deleted = [];
        foreach (array_keys($this->snapshot) as $tracked) {
            if (!isset($currentPaths[$tracked])) {
                $deleted[] = $tracked;
            }
        }
        return $deleted;
    }

    /**
     * Detect files whose stat key (mtime + size, once-094) changed since
     * the last snapshot.
     *
     * shell-S40 (php-dup-finder-shell-051): the stat-cache clear is
     * hoisted to once per scan instead of once per file. Every path is
     * stat'd at most once after the clear within this walk, so the
     * scan-wide clear gives exactly the same read-freshness guarantee
     * the per-file clears did, with N calls fewer on a hot corpus.
     *
     * @param SplFileInfo[] $currentFiles
     * @return array<string> paths of modified files
     */
    public function detectModifiedFiles(array $currentFiles): array
    {
        clearstatcache(true);

        $modified = [];
        foreach ($currentFiles as $file) {
            $path = $file instanceof SplFileInfo ? $file->getPathname() : (string)$file;
            if (!array_key_exists($path, $this->snapshot)) {
                continue;
            }
            $key = $this->statKey($path);
            if ($key !== null && $key !== $this->snapshot[$path]) {
                $modified[] = $path;
            }
        }
        return $modified;
    }

    /**
     * Changes accumulated by debounced flushes since the last
     * {@see syncFromFileList()}/{@see resync()} — the deferred window.
     * A consumer that skips dispatch while a run is in flight replays
     * exactly this map once the run completes (once-053; the Command.php
     * watch leg is that consumer). Capped newest-wins — see the class
     * docblock's "Deferred window" section and {@see absorbPendingBatch()}.
     *
     * @return array<string,FileChangeType>
     */
    public function pendingChanges(): array
    {
        return $this->pendingChanges;
    }

    /**
     * Paths evicted from the deferred window by the coalescing cap
     * (once-154). Cumulative since construction/watch start; a rebase
     * does NOT rewind it — only teardown does.
     */
    public function droppedPendingPaths(): int
    {
        return $this->droppedPendingPaths;
    }

    /**
     * Clear pending changes after they have been processed.
     */
    public function clearPendingChanges(): void
    {
        $this->pendingChanges = [];
        $this->dropNoted = false;
    }

    /**
     * @return bool true when running, false when stopped
     */
    public function isRunning(): bool
    {
        return $this->running;
    }

    // ─── Debounce core ────────────────────────────────────────────────────────

    /**
     * Record that something MAY have changed. Both backends funnel here;
     * the first hint of a burst arms the coalescing window, later hints
     * merge into it. The authoritative diff happens once, at flush time.
     */
    private function noteChangeHint(): void
    {
        if (!$this->running || $this->flushTimer !== null || $this->activeLoop === null) {
            return;
        }
        $loop = $this->activeLoop;
        // once-055: this timer callback is a loop edge — flush() dispatches
        // the consumer from here, so the guard is what keeps one throwing
        // dispatch from killing Loop::run(). The flushTimer is cleared
        // FIRST: even when the guarded body dies, the window is re-armed
        // by the next hint (nothing deafens the watcher).
        $this->flushTimer = $loop->addTimer($this->debounceSeconds, $this->guardedCallback('debounce flush', function (): void {
            $this->flushTimer = null;
            $this->flush();
        }));
    }

    /**
     * Authoritative pass: re-enumerate watchable files, diff against the
     * snapshot, and dispatch the consumer once with the coalesced batch.
     * An empty batch (a .txt touch, a file behind an out-of-root symlink,
     * excluded-tree churn) stays silent. The stat key is
     * mtime-AND-size-aware (once-094, closing the N-2 preview from
     * shell-S40): an edit that lands within the same second but moves
     * bytes is classified Modified; only a re-touch that changes neither
     * mtime nor size stays silent on this clock.
     */
    private function flush(): void
    {
        $currentFiles = $this->collectWatchableFiles();
        $batch = [];

        foreach ($this->detectNewFiles($currentFiles) as $info) {
            $batch[$info->getPathname()] = FileChangeType::Created;
        }
        foreach ($this->detectModifiedFiles($currentFiles) as $path) {
            $batch[$path] = FileChangeType::Modified;
        }
        foreach ($this->detectDeletedFiles($currentFiles) as $path) {
            $batch[$path] = FileChangeType::Deleted;
        }

        if ($batch === []) {
            return;
        }

        $this->rebaseSnapshot($currentFiles);
        $this->absorbPendingBatch($batch);

        $onChange = $this->changeCallback;
        if ($onChange === null) {
            return;
        }
        $representative = array_key_last($batch);
        $onChange($representative, $batch[$representative], $batch);
    }

    /**
     * Merge one flushed window into the deferred ledger, newest-wins, and
     * enforce the coalescing ceiling (php-dup-finder-once-154). A
     * re-touched path moves to the TAIL, so overflow eviction always
     * costs the STALEST deferred entries, never a fresh one. Eviction is
     * observable twice over: the cumulative count in
     * {@see droppedPendingPaths()} and exactly one warning per overflow
     * episode (episode = the stretch of churn since the last rebase;
     * the WatchRunner pause-note posture — one note, not one per flush).
     *
     * @param array<string,FileChangeType> $batch
     */
    private function absorbPendingBatch(array $batch): void
    {
        foreach ($batch as $path => $type) {
            unset($this->pendingChanges[$path]);
            $this->pendingChanges[$path] = $type;
        }
        $overflow = count($this->pendingChanges) - $this->pendingCap;
        if ($overflow <= 0) {
            return;
        }
        foreach (array_slice(array_keys($this->pendingChanges), 0, $overflow) as $stale) {
            unset($this->pendingChanges[$stale]);
        }
        $this->droppedPendingPaths += $overflow;
        if (!$this->dropNoted) {
            $this->dropNoted = true;
            $this->logger->warning(sprintf(
                'FileWatcher: deferred-window cap of %d path(s) reached — dropped %d oldest pending change(s) (cumulative %d); '
                . 'newest paths are retained and the completion replay re-scans the whole tree regardless (php-dup-finder-once-154)',
                $this->pendingCap,
                $overflow,
                $this->droppedPendingPaths,
            ));
        }
    }

    /**
     * The snapshot's change-detector key: an mtime:size composite. mtime
     * alone missed same-second content moves (exFAT/FAT cards, editor
     * fsync races — once-094); size alone would miss same-size rewrites;
     * the composite catches either signal moving.
     */
    private function statKey(string $path): ?string
    {
        $mtime = @filemtime($path);
        if ($mtime === false) {
            return null;
        }
        $size = @filesize($path);
        return $mtime . ':' . ($size === false ? -1 : $size);
    }

    /**
     * @param SplFileInfo[] $fileInfos
     */
    private function rebaseSnapshot(array $fileInfos): void
    {
        $this->snapshot = [];
        foreach ($fileInfos as $file) {
            $path = $file instanceof SplFileInfo ? $file->getPathname() : (string)$file;
            $key = $this->statKey($path);
            if ($key !== null) {
                $this->snapshot[$path] = $key;
            }
        }
    }

    /**
     * Enumerate watchable files via FileScanner::scan — the single source
     * of truth for "is this a PHP file" (its private looksLikePhp is
     * reused, not forked), for symlink containment (shell-006):
     * out-of-root links are pruned before the walk descends, so the poll
     * path cannot leak events for files outside the scan root, and for
     * the exclude verdicts of this watcher's current view.
     *
     * @return list<SplFileInfo>
     */
    private function collectWatchableFiles(): array
    {
        $files = [];
        foreach ($this->fileScanner->scan($this->scanRoot) as $path) {
            $files[] = new SplFileInfo($path);
        }
        return $files;
    }

    /**
     * Root-relative slash form of a path this watcher constructed, or
     * null when the path is not under the root (kernel events only ever
     * arrive for watched paths, but the guard keeps the exclude verdict
     * fail-closed: an unmappable path is never watched).
     */
    private function relUnderRoot(string $abs): ?string
    {
        $root = FileScanner::normalizeRoot($this->scanRoot);
        if ($abs === $root) {
            return '';
        }
        // '/'-safe join: a whole-kept "/" root is its own frame — the base
        // is "/" itself, never "//" (shell-S30 shares FileScanner's single
        // yardstick instead of hand-trimming here).
        $base = $root === '/' ? '/' : $root . '/';
        if (!str_starts_with($abs, $base)) {
            return null;
        }
        return str_replace('\\', '/', substr($abs, strlen($base)));
    }

    /**
     * Is one child entry of a watched directory worth its own kernel
     * watch? Directories only, never through a symlink (the containment
     * posture has no realpath duplication here: a link's real target is
     * enumerated — and watched, if in-root — under its own path by the
     * setup walk), and never under the exclude view (once-086).
     */
    private function inotifyWatchableChild(string $basePath, string $name): bool
    {
        if ($name === '' || !is_dir($basePath . '/' . $name)) {
            return false;
        }
        if (is_link($basePath . '/' . $name)) {
            return false;
        }
        $rel = $this->relUnderRoot($basePath . '/' . $name);
        if ($rel === null) {
            return false;
        }
        return !$this->fileScanner->isExcluded($rel . '/');
    }

    /**
     * Recursive watch setup (once-051): the root plus every existing
     * watchable subdirectory. Deriving the set by hand here is only a
     * WAKE-latency decision — flush() re-enumerates through FileScanner
     * regardless — but without it an edit inside a pre-existing (or
     * empty) nested directory produced no kernel event at all, and the
     * default Linux backend silently missed everything below the root.
     *
     * @return list<string> absolute paths, root excluded
     */
    private function collectInotifySetupDirs(): array
    {
        $watchable = [];
        foreach ($this->walkWatchableSubtree('', 'inotify setup walk') as $dir) {
            $watchable[] = $dir;
        }
        return $watchable;
    }

    /**
     * The ONE descent behind every watch-minting walk (shell-S11): yields
     * the absolute path of every watchable directory strictly below the
     * root-relative $startRel. The start-time setup walk begins at the
     * root (''); the adoption walk begins at a directory that appeared
     * mid-session. Same order, same exclude verdicts, same link posture,
     * same per-branch fail-soft catch — the walks cannot drift apart
     * because there is only one walk.
     *
     * Bounded depth is exactly what the start walk has always had: an
     * explicit queue (a deep import cannot exhaust the stack), descent
     * stopping at every exclude verdict, and a branch lost to its own
     * listing failure — never a separate numeric limit the setup path
     * does not honour ("consistent with the start-time walk", shell-S11).
     *
     * A directory joins the result only after its OWN listing completed:
     * the kernel likewise refuses to watch what PHP cannot open
     * (read-permission), so an unreadable branch is never watchable and
     * never listed, and every UnexpectedValueException the raw SPL walk
     * can raise (once-094: symlink loops, vanished-mid-descent races)
     * costs exactly its own branch, never the tree.
     *
     * @param string $noteLabel surface named in skip-log lines
     * @return \Generator<int,string> absolute directory paths
     */
    private function walkWatchableSubtree(string $startRel, string $noteLabel): \Generator
    {
        $root = FileScanner::normalizeRoot($this->scanRoot);
        // '/'-safe join (shell-S30): children of a whole-kept "/" root are
        // "/name", not the "//name" a raw concatenation would build.
        $base = $root === '/' ? '/' : $root . '/';
        /** @var list<string> $queue root-relative directory paths */
        $queue = [$startRel];
        while ($queue !== []) {
            $rel = (string)array_pop($queue);
            $abs = $rel === '' ? $root : $base . $rel;
            $children = [];
            try {
                foreach (new \DirectoryIterator($abs) as $entry) {
                    if ($entry->isDot() || !$entry->isDir() || $entry->isLink()) {
                        continue;
                    }
                    $childRel = $rel === '' ? $entry->getFilename() : $rel . '/' . $entry->getFilename();
                    if ($this->fileScanner->isExcluded($childRel . '/')) {
                        continue;
                    }
                    $children[] = $childRel;
                }
            } catch (\UnexpectedValueException $e) {
                // Per-entry catch, mirroring the scanner's posture: this
                // branch cannot be listed → it is not watchable → descend
                // no further; siblings already queued keep walking.
                $this->logger->info('FileWatcher: ' . $noteLabel . ' skipped ' . $abs . ' (' . $e->getMessage() . ')');
                continue;
            }
            if ($rel !== $startRel) {
                yield $abs;
            }
            foreach ($children as $childRel) {
                $queue[] = $childRel;
            }
        }
    }

    // ─── Private backend starters ─────────────────────────────────────────────

    private function startInotify(LoopInterface $loop): void
    {
        $this->inotifyFd = @inotify_init();
        if (!is_resource($this->inotifyFd)) {
            $this->logger->warning('inotify_init failed, falling back to polling');
            $this->startPolling($loop);
            return;
        }

        stream_set_blocking($this->inotifyFd, false);

        $this->addInotifyWatch($this->scanRoot);
        foreach ($this->collectInotifySetupDirs() as $dir) {
            $this->addInotifyWatch($dir);
        }

        // once-055: the wake legs are loop edges too — a throw escaping
        // here (in the mask bookkeeping, the watch adoption, or the
        // hint-arming call) used to end Loop::run() with the stream still
        // registered.
        $loop->addReadStream($this->inotifyFd, $this->guardedCallback('inotify read', function (): void {
            $events = @inotify_read($this->inotifyFd);
            if ($events === false || $events === []) {
                return;
            }
            $this->processInotifyEvents($events);
            $this->noteChangeHint();
        }));

        $this->logger->info('FileWatcher: using inotify backend');
    }

    /**
     * Per-batch bookkeeping the kernel events exist for: drain destroyed
     * watches, adopt new watchable directories. WHICH paths changed is
     * decided by the flush diff, never by the raw mask — so no extension
     * filter and no snapshot edits happen in here (the once-051 fix stays
     * a wake-latency surface, not a second source of truth).
     *
     * @param array<array-key, array<string, mixed>> $events raw inotify_read batch
     */
    private function processInotifyEvents(array $events): void
    {
        foreach ($events as $event) {
            $wd = (int)$event['wd'];
            $mask = (int)$event['mask'];
            $basePath = $this->wdToPath[$wd] ?? null;
            if ($basePath === null) {
                continue;
            }
            if (($mask & (self::IN_DELETE_SELF | self::IN_IGNORED)) !== 0) {
                // once-094: the kernel retired (or is retiring) this watch;
                // drain the map so deletions cannot grow it unboundedly.
                // IN_IGNORED is always the last event for a wd, so a
                // delete-self entry dropped here can never shadow a wake.
                unset($this->wdToPath[$wd]);
                continue;
            }
            // Track new directories so deeper events keep arriving —
            // shell-S11: IN_MOVED_TO joins IN_CREATE at this gate. A
            // directory renamed in from an unwatched branch announces
            // itself with exactly ONE event naming its top entry only;
            // without adoption every edit inside the moved-in subtree
            // stayed dark until a poll tick rescanned (shell-010). Same
            // predicate, same watch path, same walk as the setup leg.
            $name = (string)($event['name'] ?? '');
            if (($mask & (self::IN_CREATE | self::IN_MOVED_TO)) !== 0 && $this->inotifyWatchableChild($basePath, $name)) {
                $this->adoptInotifySubtree($basePath . '/' . $name);
            }
        }
    }

    /**
     * Adopt a directory that just appeared inside the tree: watch it and,
     * immediately, everything watchable beneath it.
     *
     * For IN_CREATE the walk is cheap (a freshly created directory is
     * empty and the descent finds nothing); for IN_MOVED_TO it IS the
     * feature — the moved-in branch already carries children the kernel
     * will never report to us again. Both legs share the start-time
     * discipline through walkWatchableSubtree(): exclude-aware, link-safe,
     * fail-soft per branch, never a recursion to exhaust.
     *
     * Idempotence is kernel-given: inotify_add_watch on an already-watched
     * inode REARMS the same descriptor, so a repeat arrival (IN_CREATE
     * followed by IN_MOVED_TO for one name, or overlapping walks) updates
     * its wdToPath entry in place and never grows the set — and an
     * internal move self-heals, the walk re-recording moved directories
     * and their descendants under their fresh paths. Adopted watches live
     * in that same map, so stop()'s rm_watch sweep reclaims them under
     * the existing fd fence, adopted churn included.
     */
    private function adoptInotifySubtree(string $absDir): void
    {
        $this->addInotifyWatch($absDir);
        $rel = $this->relUnderRoot($absDir);
        if ($rel === null) {
            return; // fail-closed: an unmappable path is never descended
        }
        foreach ($this->walkWatchableSubtree($rel, 'adoption walk') as $descendant) {
            $this->addInotifyWatch($descendant);
        }
    }

    private function addInotifyWatch(string $path): void
    {
        $wd = @inotify_add_watch($this->inotifyFd, $path, self::INOTIFY_MASK);
        if ($wd === false) {
            return;
        }
        $this->wdToPath[$wd] = $path;
    }

    private function startPolling(LoopInterface $loop): void
    {
        $interval = $this->pollInterval;

        // A tick is only a HINT. The periodic walk stays the cost ceiling;
        // everything the window accumulates is diffed and dispatched once.
        // once-055: guarded like every other loop edge — a throwing tick
        // degrades to a note and the periodic timer stays registered.
        $this->pollTimer = $loop->addPeriodicTimer($interval, $this->guardedCallback('poll tick', function (): void {
            $this->noteChangeHint();
        }));

        $this->logger->info('FileWatcher: using polling backend (interval=' . $interval . 's, debounce=' . $this->debounceSeconds . 's)');
    }

    private function stopInotify(): void
    {
        if ($this->inotifyFd !== null) {
            $fd = $this->inotifyFd;
            $wdToPath = $this->wdToPath;
            $this->inotifyFd = null;
            $this->wdToPath = [];
            if ($this->activeLoop !== null) {
                $this->activeLoop->removeReadStream($fd);
            }
            foreach (array_keys($wdToPath) as $wd) {
                @inotify_rm_watch($fd, $wd);
            }
            @fclose($fd);
        }
    }

    // ─── Loop survival (php-dup-finder-once-055) ──────────────────────────────

    /**
     * The dispatchGuarded-equivalent for EVERY callback this class hands
     * to the event loop (class docblock: "Loop survival"). The returned
     * closure swallows any Throwable escaping $body and turns it into one
     * logged note naming the surface and the crash — never a propagating
     * throw, because a throw escaping a React listener terminates
     * Loop::run() and takes the whole watch daemon with it.
     *
     * Declared parameter-less on purpose: React calls timer callbacks with
     * the Timer and stream listeners with the stream; the inner bodies
     * take neither, and user-defined closures ignore the extra argument.
     *
     * @param callable():void $body
     */
    private function guardedCallback(string $surface, callable $body): \Closure
    {
        return function () use ($surface, $body): void {
            try {
                $body();
            } catch (\Throwable $e) {
                // The note is the whole degrade posture: WatchRunner's
                // consumer render owns the console; the watcher's surface
                // is this logger.
                $this->logger->warning(sprintf(
                    'FileWatcher: %s callback threw (%s: %s) — degraded to a note, the watch loop continues',
                    $surface,
                    $e::class,
                    $e->getMessage(),
                ));
            }
        };
    }
}
