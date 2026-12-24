<?php
declare(strict_types=1);

namespace Phpdup\Pipeline\Stages;

use Phpdup\Extraction\Block;
use Phpdup\Extraction\BlockExtractor;
use Phpdup\Fingerprint\NgramFingerprint;
use Phpdup\Fingerprint\SubtreeHasher;
use Phpdup\Index\SequenceIndex;
use Phpdup\Parallel\PreprocessWorker;
use Phpdup\Parallel\WorkerPool;
use Phpdup\Persistence\IndexStore;
use Phpdup\Pipeline\CooperativeStageInterface;
use Phpdup\Scanning\RepoLabels;
use Phpdup\Pipeline\NullProgressListener;
use Phpdup\Pipeline\PipelineState;
use Phpdup\Pipeline\ProgressListener;
use Phpdup\Pipeline\Stage;
use Phpdup\Text\LangProfiles;
use Phpdup\Text\TextBlockFactory;
use Phpdup\Text\TextFileTokens;
use Phpdup\Text\TextRunHarvester;
use Phpdup\Text\TextTokenizer;
use Phpdup\Util\ControlText;
use Phpdup\Util\CountPhrase;
use Phpdup\Util\Framing;
use Phpdup\Util\Markup;
use Phpdup\Util\MemoryDebug;
use Symfony\Component\Console\Output\OutputInterface;

final class PreprocessStage implements CooperativeStageInterface
{
    /** Yield to the runtime every N records streamed from workers. */
    private const YIELD_EVERY = 32;

    /**
     * How many individual parse failures --verbose lists before it folds
     * (once-S37 / php-dup-finder-once-080): enough to triage a broken
     * tree by eye; past it the tail is noise and the count line carries
     * the truth.
     */
    private const PARSE_FAILURE_DISPLAY = 50;

    /**
     * Item 2.1 doc parameter fragment_min_sites: a mined run is reported
     * only when at least this many sites carry it.
     */
    private const FRAGMENT_MIN_SITES = 3;

    /**
     * roster-S54 (fixes roster-031, owner-ruled arm a): the text tier's
     * size-admission gate, checked on the file's stat BEFORE it is read or
     * tokenized — an oversized file never enters memory at all. Oversize
     * lands honest: the file joins the no-blocks bucket ($skippedFiles,
     * already the tier's zero-runs carrier) plus one scanNotes row naming
     * the path and the cap, riding the tier's existing disclosure voice
     * (notes() -> summary.scan_notes carrier — no new emission key, no
     * schema event). The 8 MB threshold stands as the finding recommended:
     * the measured 4.6 MB corpus case must still analyse (pinned), and
     * the advertised corpora include minified bundles whose lex cost past
     * this ceiling buys no clone signal. Deliberately a constant, not a
     * config knob: this is the TOKEN tier's internal memory guard, a
     * different gate than the scanner-tier --max-file-size ceiling
     * (Config::$maxFileSize, consumed at ScanningStage.php:103 as
     * maxFileBytes) which admits scanned files for PHP parsing — the two
     * semantics must not be conflated.
     */
    private const MAX_TEXT_FILE_BYTES = 8 * 1024 * 1024;

    private readonly ProgressListener $listener;

    /**
     * Seam for the peak allocated-emalloc read (bytes), seeded by tests so
     * the ceiling guard can be pinned on a deterministic number instead of
     * the live allocator ({@see self::checkMemory()}).
     *
     * @var \Closure(): int
     */
    private readonly \Closure $peakMemoryReader;

    /**
     * @param list<string> $pluginExclusionNotes once-S66: notes for plugins
     *        the Command-side screen excluded; appended to
     *        PipelineState::$scanNotes when this stage runs.
     * @param \Closure(): int|null $peakMemoryReader seeder for the
     *        memory_get_peak_usage(true) read (bytes); null is the real
     *        allocator, so every non-injected run is byte-identical.
     */
    public function __construct(
        private readonly bool $useCache,
        private readonly bool $showStats = false,
        ?ProgressListener $listener = null,
        private readonly int $maxMemoryMb = 0,
        private readonly array $pluginExclusionNotes = [],
        ?\Closure $peakMemoryReader = null,
    ) {
        $this->listener = $listener ?? new NullProgressListener();
        $this->peakMemoryReader = $peakMemoryReader ?? static fn(): int => memory_get_peak_usage(true);
    }

    private function checkMemory(OutputInterface $output): void
    {
        // sh-16 (MM 45): this number is memory_get_peak_usage(true) — the
        // peak of PHP's allocated-emalloc arena, NOT OS RSS (kernel-
        // resident pages incl. interpreter text/libs). The label must say
        // emalloc; the rejected VmRSS backer is the plan's portability seam.
        $peakMb = (int)floor(($this->peakMemoryReader)() / (1024 * 1024));
        // Debug: always emit the memory gauge when verbosity is DEBUG.
        if ($output->getVerbosity() >= OutputInterface::VERBOSITY_DEBUG) {
            $output->writeln(sprintf('<debug>phpdup</debug> preprocess check: %s</debug>', MemoryDebug::getMemoryUsage()));
        }
        if ($this->maxMemoryMb <= 0) {
            return;
        }
        if ($peakMb > $this->maxMemoryMb && $output->getVerbosity() >= OutputInterface::VERBOSITY_VERBOSE) {
            $output->writeln(sprintf(
                "<comment>phpdup: peak emalloc %d MB exceeded --max-memory=%d. Consider --exact-only or a larger --min-block-size.</comment>",
                $peakMb, $this->maxMemoryMb,
            ));
        }
    }

    #[\Override]
    public function name(): Stage
    {
        return Stage::Preprocessing;
    }

    #[\Override]
    public function run(PipelineState $state, OutputInterface $output): void
    {
        foreach ($this->iter($state, $output) as $_) {
            // synchronous drain
        }
    }

    /**
     * Streaming preprocessing pipeline.
     *
     * Blocks are accumulated in a single $blocks array throughout the run.
     * At cache-save time a per-file map is built from $blocks in one O(n) pass
     * (no separate per-file accumulator), keeping peak block memory at ~1x.
     *
     * @return \Generator<Stage>
     */
    #[\Override]
    public function iter(PipelineState $state, OutputInterface $output): \Generator
    {
        $config = $state->config;
        $files  = $state->files;

        // Item 7.1: the token tier partition. Under an armed run ('text'
        // named explicitly in the kind roster — Config::tokenTierArmed())
        // the non-PHP files LangProfiles speaks are pulled out of the PHP
        // pipeline HERE, before the cache check and the workers, because
        // neither may ever see non-PHP bytes (a PHP parse of a .js would
        // mint a bogus parse error). They come back as kind-'text' blocks
        // through the harvest below. Unarmed, $textFiles stays empty and
        // this whole lane is inert — the byte-identical default posture
        // the frozen goldens require.
        $scannedFiles = $files; // the summary line counts the FULL scan
        $textFiles    = [];
        $tokenTier    = $config->tokenTierArmed();
        if ($tokenTier) {
            $phpFiles = [];
            foreach ($files as $f) {
                if (LangProfiles::profileFor($f) !== null) {
                    $textFiles[] = $f;
                } else {
                    $phpFiles[] = $f;
                }
            }
            $files = $phpFiles;
        }

        // once-S66 (finding once-075): the Command-side plugin screen
        // excluded broken entries and handed their notes here. ScanningStage
        // snapshotted $state->scanNotes BEFORE this stage runs, so these are
        // appends onto the once-S37 channel — ReportStage threads the full
        // list into the report payload (summary.scan_notes has shipped with
        // 1.8 in the E2 emit; the carriage was live from once-S37).
        foreach ($this->pluginExclusionNotes as $note) {
            $state->scanNotes[] = $note;
        }

        $configKey = $this->indexStoreConfigKey($config);
        // Item 2.1: the §5c miner's ONE row stream has its consumer armed
        // by demand — the 'fragment' kind selection. (3.x census legs add
        // their own demand predicates here; they must NOT get a second
        // walker or a second row type.)
        $sequenceDemand = in_array(BlockExtractor::FRAGMENT_KIND, $config->allowedKinds, true);
        // Item 3.1 ingestion (MINE-D): the census demand rides the SAME
        // walker and the SAME row stream — a second predicate on the
        // worker constructor, never a second pass (§5c one-walker law).
        // The Config invariant has already guaranteed the fragment roster
        // an armed mining needs; the predicate is read off the knob.
        $idiomDemand = $config->idiomMining;
        // Item 3.2 adoption (MINE-D-2): the summary re-queries the census
        // 3.1 just mined — the Config invariant guarantees idiom_mining is
        // on whenever this is, so the store-bypass posture above already
        // covers it. Adoption mints NO mined rows and persists NOTHING:
        // its derivation runs master-side once blocks exist (built at the
        // tail below), which is why it deliberately does NOT join
        // indexStoreConfigKey (pinned: the key is invariant across this
        // flip — warm replays re-derive identical adoption from
        // re-mined-complete corpora; an armed run never takes the store).
        $helperDemand = $config->helperAdoption;
        // Item 3.5 call sequences (MINE-E): rides the SAME walker and the
        // SAME row stream (the 'calls' flavor is a third predicate on the
        // worker constructor, never a second pass). The Config invariant
        // has already paired it with idiom_mining, so the store-bypass
        // posture below (armed idiom => no store) covers it transitively
        // — and the flavor mints rows, so it DOES join
        // indexStoreConfigKey (unlike adoption): were the bypass ever
        // relaxed, an armed-calls snapshot must never be served to an
        // unarmed run. Second belt, same doctrine.
        $callDemand = $config->callSequence;
        // Item 3.3 literal census (MINE-E): the one flavor that reads the
        // file's WHOLE raw parsed tree (class members and top-level
        // statements the block lists skip) — still from the same
        // in-memory artifact the extractor consumed: no second parse, no
        // second file read, §5c honoured. It carries NO fragment or idiom
        // precondition (literals are visible without the roster), so it
        // needs its OWN store-bypass term below; like 'calls' it mints
        // rows and joins indexStoreConfigKey.
        $literalDemand = $config->literalCensus;
        // Warm asymmetry, obeyed as the substrate contract states it:
        // cache-reused files emit NO mined rows of ANY flavor, so an armed
        // run that replayed blocks from IndexStore would ingest a census
        // missing every reused file while presenting it as complete — the
        // exact silent-misfeed the 2.1 suppression pass designed its
        // block-relative fields to avoid, and the census has no such
        // persisted carrier (the miner's truth lives in no Block field;
        // AstSerializer/BlockExtractor are other lanes' zones to change).
        // The armed run therefore takes NO store: every file passes the
        // worker (the disk AST blob-cache under astDiskCache still saves
        // the parse cost — rows are emitted from cached blobs too), the
        // census is corpus-complete, and nothing is written or read under
        // any key this flip could stale-serve. The idiomMining leg in
        // indexStoreConfigKey is the second belt: were the bypass ever
        // relaxed, an armed snapshot could never be served unarmed.
        $store = ($this->useCache && $config->incremental && !$idiomDemand && !$literalDemand)
            ? new IndexStore($config->cacheDir, $configKey)
            : null;

        $blocks = [];

        // Phase 2a: split files into reuse (cache hit) and process (need work).
        // Yield every YIELD_EVERY cache lookups so the renderer can repaint while
        // we walk a large file list.
        //
        // shell-S13 (leg B, php-dup-finder-shell-011): on a fork-capable
        // run this split used to pay the whole serial walk — per-file
        // hash prefix included — before ANY cold child had started. The
        // finding's fallback asks the opposite: cold children run while
        // the parent finishes the warm replay. So a forked SCALAR probe
        // pass (IndexStore::probe — load()'s blob-free prefix, verdicts
        // only, nothing new on the wire) classifies the corpus first;
        // the files it proves cold spawn the phase-2b pool immediately
        // ($coldGen->current() forks the children and parks the first row
        // un-consumed; the foreach in phase 2b resumes AT that row); the
        // parent then replays hits serially — passing the probe's fresh
        // hash through to load() only while size+mtime are untouched —
        // and drains the pool after. Files that drift from probe-hit to
        // walk-miss inside that window join $lateCold and ride the same
        // task serially after the drain; never dropped, never silently
        // re-served. Every refusal-bearing leg of load() stays
        // parent-owned: probe() answers 'cold' ONLY on paths load()
        // itself returns null before reading the payload, so a cold
        // verdict can never launder the shell-S11/S12 refusal grammar —
        // a poisoned snapshot is a hash-MATCH and is therefore answered
        // 'hit', replayed through load(), and thrown bare (no worker
        // prefix, byte-identical to the serial refusal). The ordering
        // contract for assignCanonicalIds is untouched: replayed hits
        // still precede every cold block, $toProcess is built in scan
        // order, and the pool's S28 chunk bins keep file order inside
        // each bin. Serial, tiny, pcntl-less and store-less runs take
        // the historic loop verbatim ($probeOn false).
        $toProcess  = [];
        $sinceYield = 0;
        $probeCold = [];    // file => true: probe-verified pre-blob miss
        $probeSeeds = [];   // file => hash/size/mtime seed for the replay
        $lateCold = [];     // drifted probe-hit -> walk-miss after the spawn
        $workerCount = $config->workers > 0 ? $config->workers : WorkerPool::detectCpuCount();
        $task = null;
        $coldGen = null;
        $probeOn = false;
        if ($store !== null) {
            // shell-S13: the probe only pays for itself when there IS cold
            // work to overlap - a fully-warm repeat run would carry the
            // scalar pass as pure overhead (measured 0.86-0.96x). The
            // stat-only coldSignalPresent gate keeps those runs on the
            // historic serial walk; the signal never decides correctness,
            // only which lane reads first.
            if ($store->isEnabled() && $files !== [] && !WorkerPool::runsSerially($workerCount, count($files)) && $this->coldSignalPresent($store, $files)) {
                $probeOn = true;
                $probePool = new WorkerPool(workers: $workerCount);
                $probeCancel = static function () use ($state): bool {
                    return $state->isCancelled();
                };
                $probeTask = static function (array $batch) use ($config, $configKey): \Generator {
                    // One store per child; the sweepOnce hook rides it
                    // exactly as load() would have (prunable-only,
                    // idempotent across children).
                    static $probeStore = null;
                    $probeStore ??= new IndexStore($config->cacheDir, $configKey);
                    foreach ($batch as $f) {
                        $verdict = $probeStore->probe((string) $f);
                        if ($verdict['v'] === 'hit') {
                            yield [
                                'type' => 'probe', 'v' => 'hit', 'file' => (string) $f,
                                'hash' => $verdict['hash'],
                                'size' => $verdict['size'],
                                'mtime' => $verdict['mtime'],
                            ];
                        } else {
                            yield ['type' => 'probe', 'v' => 'cold', 'file' => (string) $f];
                        }
                    }
                };
                $state->debug($output, sprintf('preprocess: probing cache for %s across %s [fork] [%s]', CountPhrase::files(count($files)), CountPhrase::phrase($workerCount, 'worker'), MemoryDebug::getMemoryUsage()));
                $probeSeen = 0;
                foreach ($probePool->runStreaming($files, $probeTask, $probeCancel) as $row) {
                    if ($row['v'] === 'cold') {
                        $probeCold[$row['file']] = true;
                    } else {
                        $probeSeeds[$row['file']] = [
                            'hash' => (string) $row['hash'],
                            'size' => (int) $row['size'],
                            'mtime' => (int) $row['mtime'],
                        ];
                    }
                    if (++$probeSeen % self::YIELD_EVERY === 0) {
                        // Unpolled rows keep no verdict; the replay walk
                        // loads those files fresh (seed absent) — safe
                        // for the same pre-blob reason as above.
                        if ($state->isCancelled()) {
                            break;
                        }
                        $state->sampleMemory();
                        yield Stage::Preprocessing;
                    }
                }
                foreach ($files as $f) {
                    if (isset($probeCold[$f])) {
                        $toProcess[] = $f;
                    }
                }
                if ($toProcess !== [] && !WorkerPool::runsSerially($workerCount, count($toProcess))) {
                    [$task, $pool] = $this->makeParallelLane($config, $workerCount, $output, $idiomDemand, $callDemand, $literalDemand);
                    $cancel = static function () use ($state): bool {
                        return $state->isCancelled();
                    };
                    $coldGen = $pool->runStreaming($toProcess, $task, $cancel);
                    // The rewind forks every child and pulls the FIRST
                    // row into the generator's cursor; foreach below
                    // continues from it, so the value read here is
                    // re-delivered, never consumed. Children write into
                    // the socketpair buffers while the parent walks; a
                    // full buffer parks the child, never the parent.
                    $coldGen->current();
                }
            }
            $state->debug($output, sprintf('preprocess: checking cache for %s [%s]', CountPhrase::files(count($files)), MemoryDebug::getMemoryUsage()));
            foreach ($files as $f) {
                if (isset($probeCold[$f])) {
                    continue; // the early pool already works this file
                }
                $seed = $probeSeeds[$f] ?? null;
                if ($seed !== null) {
                    $srcStat = @stat($f);
                    if ($srcStat !== false
                        && (int) $srcStat['size'] === $seed['size']
                        && (int) $srcStat['mtime'] === $seed['mtime']
                    ) {
                        $cached = $store->load($f, $seed['hash']); // probe hash, stat-verified
                    } else {
                        $cached = $store->load($f);                // edited since probe: fresh verdict
                    }
                } else {
                    $cached = $store->load($f);
                }
                if ($cached !== null) {
                    // U19 (warm no-blocks fidelity): a replayed positive-
                    // empty snapshot (the sh-02 zero_blocks witness shape)
                    // is the SAME file shape the cold leg books into the
                    // no-blocks bucket ('skipped' row → $skippedFilesSet),
                    // so it joins that bucket here too — never the reused
                    // one. The buckets stay disjoint (every scanned file in
                    // exactly one), the balance law reused + processed +
                    // no-blocks + parse-errors == scanned holds on cold,
                    // warm AND mixed legs, and summary files_without_blocks
                    // is warm/cold faithful. Pre-cure the empty replay
                    // incremented reusedFiles only, so the stat silently
                    // undercounted on every warm run of a corpus that
                    // contained a block-free file (latent since sh-02;
                    // exposed by sh-19's new block-free src/Reporting
                    // file tripping WarmReplayReportParityTest).
                    if ($cached === []) {
                        $state->skippedFiles++;
                    } else {
                        foreach ($cached as $b) {
                            $blocks[] = $b;
                        }
                        $state->reusedFiles++;
                    }
                    $this->listener->onFilePreprocessed(
                        $state->processedFiles, $state->reusedFiles, $state->parseErrors,
                    );
                } elseif ($probeOn) {
                    $lateCold[] = $f; // drifted after the spawn — serial lane below
                } else {
                    $toProcess[] = $f;
                }
                if (++$sinceYield >= self::YIELD_EVERY) {
                    $sinceYield = 0;
                    // shell-042 (aborted-run accounting): cancel is polled
                    // only at this yield boundary, so breaking here abandons
                    // the rest of the loop - reused+toProcess can fall short
                    // of scanned on an aborted run. Partial report by design.
                    if ($state->isCancelled()) {
                        break;
                    }
                    $state->sampleMemory();
                    $state->debug($output, sprintf('preprocess: cache check progress %d/%s [%s]', $state->processedFiles, CountPhrase::files(count($files)), MemoryDebug::getMemoryUsage()));
                    yield Stage::Preprocessing;
                }
            }
        } else {
            $toProcess = $files;
        }

        // Phase 2b: process the rest. Streaming WorkerPool yields records as
        // each child produces them; we yield up to the runtime every
        // YIELD_EVERY records so the TUI can repaint mid-stage instead of
        // freezing for the duration of the parallel work.
        //
        // shell-008: the child task is a GENERATOR (PreprocessWorker::
        // processStream), mirroring the pair-score task in
        // ClusterStage::scorePairs. With the old array-returning task,
        // runStreaming's `foreach ($task($chunk) ...)` in the child only
        // began writing after the child had materialized the WHOLE chunk —
        // every Block + canonical AST alive at once per child (peak emalloc)
        // and zero records observable until a full chunk finished (the
        // YIELD_EVERY repaint contract degenerated to chunk granularity).
        // Per-file yields make both live; row CONTENT is unchanged, so
        // Golden reports stay byte-identical (ids are canonical-sorted at
        // assignCanonicalIds below, independent of arrival order).
        $tPre = microtime(true);
        if ($toProcess !== [] || $lateCold !== []) {
            if ($coldGen === null) {
                // Classic leg: no early spawn happened (probe off, cold
                // count below the fork floor, or cold discovered only by
                // the walk). Build the lane now; the foreach below starts
                // the pool — today's exact behaviour. engine-019:
                // --no-cache reaches the worker's on-disk AST cache
                // through $useCache (no blob writes, no serving of
                // planted blobs) — single home in makeParallelLane().
                [$task, $pool] = $this->makeParallelLane($config, $workerCount, $output, $idiomDemand, $callDemand, $literalDemand);
                $cancel = static function () use ($state): bool {
                    return $state->isCancelled();
                };
                // sh-02 (php-dup-finder-shell-002, fix 3): straggler sets
                // below the pool's fork floor (or serial hosts / workers=1
                // — one predicate: WorkerPool::runsSerially) drive the SAME
                // task in-process and never reach the pool's fork machinery.
                // runStreaming() would have taken its internal
                // `yield from $task($items)` fallback arm for exactly these
                // counts, so the row stream is byte-identical either way and
                // the fork==serial parity law holds by identity. The lane
                // below carries runStreaming's ENTRY effects too (fix round
                // 1, finding 2): the once-180 reap tick and the shell-S12
                // pre-armed-cancel quiet abort. The skip keeps the stage's
                // decision explicit at the call site (the finding's absent
                // check) and pins 1-7 file sets away from pool machinery —
                // the socketpair/fork seam stays at zero there, proven by
                // tests/Unit/Pipeline/Stages/PreprocessStageWarmSaveTest::
                // testStragglerSetBypassesThePoolWhileAFullSetPools.
                $coldGen = WorkerPool::runsSerially($workerCount, count($toProcess))
                    ? self::serialBypassLane($pool, $task, $toProcess, $cancel)
                    : $pool->runStreaming($toProcess, $task, $cancel);
            }

            // once-S51 (php-dup-finder-once-119): this line used to print
            // "across N workers" unconditionally — on a pcntl-less host it
            // narrated forks the pool was about to refuse. The mode is now
            // asked of the pool itself (runsSerially mirrors the exact
            // fallback gate), so the serial leg reads 'serial'.
            $modeLeg = WorkerPool::runsSerially($workerCount, count($toProcess))
                ? 'in-process [serial]'
                : 'across ' . CountPhrase::phrase($workerCount, 'worker') . ' [fork]';
            $state->debug($output, sprintf('preprocess: processing %s %s [%s]', CountPhrase::files(count($toProcess)), $modeLeg, MemoryDebug::getMemoryUsage()));

            $processedFilesSet = [];
            $skippedFilesSet   = []; // files that parsed but yielded zero blocks (0.6)
            // U19: the warm replay leg above may already have booked
            // no-blocks files (replayed positive-empty snapshots). The
            // drain below REASSIGNS the bucket from its own set on every
            // row (per-row live progress for the TUI), so it must ride on
            // top of the replay base — without it a mixed warm+cold run
            // (anything reaches the drain: stale files, errored files,
            // late-cold drift) would clobber the replayed count straight
            // back down — the same undercount class this cure removes.
            $skippedFilesBase  = $state->skippedFiles;
            $errorFiles        = []; // files that emitted an error row — never cache-saved
            // sh-27 (php-dup-finder-shell-029): the received per-file
            // envelope bytes, keyed by file — the store persists THESE
            // (disk payload = wire payload), so a framed file never pays
            // a second serialize on the store path.
            $blobsByFile       = [];
            $sinceYield        = 0;

            $state->debug($output, sprintf('preprocess: collecting results from workers... [%s]', MemoryDebug::getMemoryUsage()));
            // shell-S13 late-cold lane: files that drifted from probe-hit
            // to walk-miss after the early spawn (its item list is frozen
            // at fork time). Same task, in-process, chained behind the
            // pool drain so the dispatch below stays the single
            // row-consumer; a non-empty $lateCold implies the early arm
            // built $task. (The shell-S12 cancel probe now rides
            // makeParallelLane and reaches every runStreaming site.)
            $drain = $lateCold !== [] && $task !== null
                ? (static function () use ($coldGen, $task, $lateCold): \Generator {
                    yield from $coldGen;
                    yield from $task($lateCold);
                })()
                : $coldGen;

            foreach ($drain as $row) {
                // Counter law (0.6): every fresh file lands in exactly one
                // bucket — a 'block'-emitting file counts as processed, a
                // 'skipped' file as without-blocks, an 'error' file as a
                // parse error. The worker emits one error row per file and
                // one skipped row per zero-block file, so per-row counting
                // here is per-file counting. Previously EVERY row (errors
                // included) entered $processedFilesSet, so a file that only
                // produced an error was double-counted (processed + error)
                // and a zero-block file was counted as processed while
                // contributing no blocks — scanned vs processed vs the
                // blocks/buckets below never balanced.
                if ($row['type'] === 'error') {
                    $state->parseErrors++;
                    $errorFiles[$row['file']] = true;
                    // once-S37 (php-dup-finder-once-080): the worker row
                    // ALWAYS carries the real parser message (PreprocessWorker
                    // : 'parse error' fallback included) — the old arm read
                    // the count and threw the why away. Keep both: the file
                    // and its message ride $state->parseFailures for the
                    // --verbose list and the future JSON summary fields.
                    $message = $row['message'] ?? null;
                    $state->parseFailures[] = [
                        'file' => (string) $row['file'],
                        'message' => is_string($message) && $message !== '' ? $message : 'parse error',
                    ];
                } elseif ($row['type'] === 'block') {
                    $processedFilesSet[$row['file']] = true;
                    /** @var Block $b */
                    $b = $row['block'];
                    $blocks[] = $b;
                } elseif ($row['type'] === Framing::ROW_BLOCK_FILE) {
                    // sh-27 (php-dup-finder-shell-029): the per-file
                    // envelope row — ONE frame carrying the whole file's
                    // blocks as scalar bytes. Counter law unchanged (one
                    // row = one file, like the block/skipped/error legs
                    // before it); the byte string is kept beside the
                    // decoded twin so the save pass persists EXACTLY
                    // what arrived (accept-validate-persist, zero store-
                    // side re-serialize). decodeBlockFileBlob owns the
                    // screen: poison inside a foreign envelope detonates
                    // with the corrupt() grammar HERE, before the store
                    // ever sees the bytes — the envelope screen the old
                    // per-block regime ran one layer lower.
                    $file = (string) $row['file'];
                    $blob = $row['payload'] ?? null;
                    $decoded = IndexStore::decodeBlockFileBlob($blob, $file);
                    $processedFilesSet[$file] = true;
                    if (is_string($blob)) {
                        $blobsByFile[$file] = $blob;
                    }
                    foreach ($decoded as $b) {
                        $blocks[] = $b;
                    }
                } elseif ($row['type'] === 'skipped') {
                    $skippedFilesSet[$row['file']] = true;
                } elseif ($row['type'] === 'oversized') {
                    // Item 0.6 (oversized leg): one row per file that had
                    // at least one fully-dropped oversized block (the
                    // worker stages it inside the same buffer-and-discard
                    // envelope as the block rows, so a poison file never
                    // leaks a count). Scalar payload only — the count is
                    // run-total; files stay identifiable through the row,
                    // the CLI/JSON surface the honest aggregate.
                    $state->oversizedBlocks += (int) ($row['dropped'] ?? 0);
                } elseif ($row['type'] === 'mined') {
                    // roster-S23 (owner ruling arm a): the whole mined-row
                    // ingest moved behind ingestMinedRow()'s per-row
                    // containment seam — corrupt payloads skip-count onto
                    // the note channel and the stream (and the run)
                    // continues. The design comments for each flavor arm
                    // travel with the code into that method.
                    $this->ingestMinedRow(
                        $state,
                        $row,
                        $sequenceDemand,
                        $idiomDemand,
                        $callDemand,
                        $literalDemand,
                        $helperDemand,
                    );
                } elseif ($row['type'] === Framing::ROW_PLUGIN_NOTES) {
                    // E-05 (php-dup-finder-once-014): a batch's terminal
                    // plugin_notes row — the normalization-plugin skip notes
                    // minted inside THIS worker (forked child or the serial
                    // in-process lane: same generator, same arm, so the two
                    // postures agree on summary.scan_notes by identity).
                    // Ingested onto the run's scan-notes carrier with the
                    // RefactorStage-style dedupe; the roster-S23 voice
                    // contains corrupt payloads. See ingestPluginNotesRow().
                    $this->ingestPluginNotesRow($state, $row);
                }
                $state->processedFiles = count($processedFilesSet);
                $state->skippedFiles = $skippedFilesBase + count($skippedFilesSet); // U19: replay base + this drain's fresh no-blocks rows

                if (++$sinceYield >= self::YIELD_EVERY) {
                    $sinceYield = 0;
                    // shell-042 (aborted-run accounting): breaking at this
                    // yield boundary abandons the rest of the streamed rows,
                    // so processed+skipped+parseErrors can fall short of the
                    // files handed to the pool. Partial report by design.
                    if ($state->isCancelled()) {
                        break;
                    }
                    $state->sampleMemory();
                    $state->debug($output, sprintf('preprocess: processed %s, %s so far [%s]', CountPhrase::files($state->processedFiles), CountPhrase::phrase(count($blocks), 'block'), MemoryDebug::getMemoryUsage()));
                    $this->listener->onFilePreprocessed(
                        $state->processedFiles, $state->reusedFiles, $state->parseErrors,
                    );
                    yield Stage::Preprocessing;
                }
            }
            if ($store !== null) {
                // sh-02 (php-dup-finder-shell-002, fixes 1 + 2): the save
                // pass used to rebuild $byFile from ALL of $blocks — which
                // on a warm run includes every cache-replayed block — so
                // every .idx in the corpus was re-persisted on every run,
                // while zero-block files contributed no blocks at all and
                // were never saved, making them permanent misses that
                // re-extracted forever. Now the block lists ride ONLY this
                // run's processed set (worker-proven files; replayed
                // entries keep their existing snapshot, inode untouched)
                // and each clean zero-block file earns a positive empty
                // snapshot — save() stamps the zero_blocks header witness
                // that IndexStore::load() requires before serving an empty
                // list (anti-DATA-005 posture: unfinished/forged empties
                // stay misses).
                $byFile = [];
                foreach ($blocks as $b) {
                    if (isset($processedFilesSet[$b->file])) {
                        $byFile[$b->file][] = $b;
                    }
                }
                foreach ($skippedFilesSet as $skippedFile => $_) {
                    $byFile[(string) $skippedFile] = [];
                }
                // Belt for buffer-and-discard (Hazard-1): PreprocessWorker
                // now flushes a file's rows only when the whole file
                // succeeded, so no file can legitimately appear here with
                // both block rows and an error row. If a future producer
                // breaks that all-or-nothing contract, drop the file from
                // cache-save rather than persist a truncated per-file block
                // list — a later cache hit on a partial list would hide the
                // rest of the file forever.
                foreach ($errorFiles as $erroredFile => $_) {
                    unset($byFile[$erroredFile], $blobsByFile[$erroredFile]);
                }
                $state->debug($output, sprintf('preprocess: saving %s to cache... [%s]', CountPhrase::files(count($byFile)), MemoryDebug::getMemoryUsage()));
                foreach ($byFile as $file => $list) {
                    if (isset($blobsByFile[$file])) {
                        // sh-27: the envelope the worker framed IS the
                        // payload — accept-validate-persist writes the
                        // received bytes, no store-side serialize.
                        $store->saveBlob($file, $blobsByFile[$file], $list);
                    } else {
                        // Zero-block files (the skipped set, empty by
                        // construction → the constant envelope) and the
                        // monster-file fallback ride the array API,
                        // which mints the very same envelope once.
                        $store->save($file, $list);
                    }
                }
                $state->debug($output, sprintf('preprocess: cache save complete [%s]', MemoryDebug::getMemoryUsage()));
            }
            unset($processedFilesSet, $skippedFilesSet, $blobsByFile);
            $this->listener->onFilePreprocessed(
                $state->processedFiles, $state->reusedFiles, $state->parseErrors,
            );
        }

        // Item 7.1: the token tier harvest — cross-file maximal window
        // matches over blanked non-PHP token streams, appended to $blocks
        // AFTER the cache-save pass (tier runs are derived across files, so
        // they are run-local: nothing about them persists in the per-file
        // IndexStore blobs) and BEFORE id assignment (they are ordinary
        // canonical-order citizens from here on: suppress pass ignores the
        // kind, assignCanonicalIds/RepoLabels/clusterer/reporters see plain
        // Blocks). Counter law joins the 0.6 census: every tier file lands
        // in exactly one bucket — a file whose runs made it past the floors
        // counts as processed, one that yielded none as without-blocks, one
        // refused by the MAX_TEXT_FILE_BYTES admission gate as
        // without-blocks too (skippedFiles, named on the note channel), an
        // unreadable one as a parse error — so the balance law
        // scanned == reused + processed + no-blocks + errors keeps holding
        // over the FULL scan including text files. The one documented
        // exception is the cancel-break: files never admitted land in no
        // bucket — the partial-report-by-design shortfall the php tier
        // already carries (shell-042 posture); the cancelledFiles counter
        // that would close it is roster-031's routed leg, owned by the
        // shell/pipeline group, NOT this step. roster-S55 adds: a cancel
        // DURING the harvest pump stops the repaints but drains silently —
        // the runs complete, so the buckets read exactly as on an
        // uncancelled harvest (the tier's output stays atomic).
        if ($tokenTier && $textFiles !== []) {
            $factoryRuns = [];
            $sinceYield  = 0;
            foreach ($textFiles as $f) {
                // roster-S54 leg 2: the cancellation poll is PER FILE —
                // worst-case lag one file, not a whole YIELD_EVERY batch
                // (the boundary check this replaces let a SIGINT admit up
                // to 32 more multi-MB tokenizations after the cancel).
                if ($state->isCancelled()) {
                    break;
                }
                // roster-S54 leg 1 (fixes roster-031): size admission on
                // the file's stat, BEFORE the read — an oversized file is
                // never slurped. A false stat (vanished mid-scan) falls
                // through to the read, which surfaces it honestly as the
                // unreadable parse error it is.
                $size = @filesize($f);
                if ($size !== false && $size > self::MAX_TEXT_FILE_BYTES) {
                    $state->skippedFiles++;
                    $state->scanNotes[] = sprintf(
                        'token tier: %s (%d bytes) exceeds the text-tier admission cap MAX_TEXT_FILE_BYTES = %d; skipped without analysis',
                        $f,
                        $size,
                        self::MAX_TEXT_FILE_BYTES,
                    );
                    continue;
                }
                $src = @file_get_contents($f);
                if ($src === false) {
                    $state->parseErrors++;
                    $state->parseFailures[] = [
                        'file'    => (string) $f,
                        'message' => 'token tier: file is unreadable',
                    ];
                    continue;
                }
                $profile      = LangProfiles::profileFor($f);
                if ($profile === null) {
                    continue; // unreachable (partition admitted by profile); belt
                }
                $factoryRuns[] = new TextFileTokens($f, $profile, TextTokenizer::tokenize($src, $profile));
                if (++$sinceYield >= self::YIELD_EVERY) {
                    $sinceYield = 0;
                    yield Stage::Preprocessing;
                }
            }

            // roster-S55 (fixes roster-068): the harvest runs behind the
            // segments() seam so the TUI repaints through the tier's long
            // legs (same YIELD_EVERY contract as the walks above), and each
            // leg's cap disclosure is watermarked into scanNotes at its
            // tick — a capped run explains itself WHILE still working, not
            // after the stall. Cancellation stops the PAINTS, not the
            // harvest: the silent drain keeps the tier's output the atomic
            // unit roster-S54's per-file poll pins (yield count frozen at
            // the admit loop's own, buckets keep the full-harvest law).
            $harvester = new TextRunHarvester(
                $config->ngramSize,
                // roster-S56 (fixes roster-062): bind the operator's max_df
                // knob onto the tier's seeding screen at the one venue that
                // knows the tier's real corpus size — count($factoryRuns),
                // the admitted text files this harvest reads. The shipped
                // default maps to null (constant posture, byte-identical).
                maxSharedFiles: self::tokenTierDfCap($config, count($factoryRuns)),
            );
            $segments  = $harvester->segments($factoryRuns, self::YIELD_EVERY);
            $flushed   = 0; // notes() watermark: every pushed row rides the next tick
            foreach ($segments as $tick) {
                foreach (array_slice($harvester->notes(), $flushed) as $note) {
                    $state->scanNotes[] = $note; // honest disclosure at the note channel
                }
                $flushed = count($harvester->notes());
                if ($state->isCancelled()) {
                    // roster-S55: drain without yields — cancel is a
                    // paint stop, never a harvest truncation. while/next
                    // (not a second foreach): the generator was already
                    // rewound by the pump loop above.
                    while ($segments->valid()) {
                        $segments->next();
                    }
                    break;
                }
                $state->sampleMemory();
                $state->debug($output, sprintf('preprocess: token tier %s progress %d/%d [%s]', $tick['phase'], $tick['done'], $tick['total'], MemoryDebug::getMemoryUsage()));
                yield Stage::Preprocessing;
            }
            $runs = $segments->getReturn();
            foreach (array_slice($harvester->notes(), $flushed) as $note) {
                $state->scanNotes[] = $note; // tail rows after the last tick
            }

            $tierFingerprinter = new NgramFingerprint(
                $config->ngramSize,
                $config->lowMemory,
                $config->fingerprintIdsUnnumbered(),
            );
            $tierFactory = new TextBlockFactory($tierFingerprinter, new SubtreeHasher());

            /** @var array<string, list<\Phpdup\Text\TextRun>> $runsByFile */
            $runsByFile = [];
            foreach ($runs as $r) {
                $runsByFile[$r->file()][] = $r;
            }
            foreach ($factoryRuns as $ft) {
                if (isset($runsByFile[$ft->file])) {
                    $state->processedFiles++;
                    foreach ($runsByFile[$ft->file] as $r) {
                        $blocks[] = $tierFactory->fromRun($r);
                    }
                } else {
                    $state->skippedFiles++;
                }
            }
            $this->listener->onFilePreprocessed(
                $state->processedFiles, $state->reusedFiles, $state->parseErrors,
            );
        }

        // Item 2.1 (§5c): corpus-side suppression of the mined runs —
        // AFTER cache-save (suppressed windows persist as maximality
        // evidence, which is what makes a warm replay see the SAME
        // dictionary as a cold run: the pass below reads Block fields
        // only, never SequenceIndex, so cache-reused files contribute
        // sites identically) and BEFORE id assignment (ranks mint over
        // the survivors clustering actually sees).
        $blocks = self::suppressNonMaximalFragments($blocks);

        // Assign IDs (after collecting from all sources). CI-85 determinism:
        // assignCanonicalIds() establishes a content-derived canonical order
        // before any id is minted, and numbers blocks by rank WITHIN their
        // hash-prefix family, so ids never depend on arrival order and
        // unrelated families coming or going never renumber a stable
        // cluster's clones. The method docblock states the exact guarantee
        // boundary: total at the mint/members[] layer up to emit-symmetry;
        // normalization-folded raw-AST projections (holes[].observed) are
        // outside it — r2 review corrected the r1 false key-uniqueness
        // comment, r3 corrects the r2 over-strong invisibility wording.
        $state->debug($output, sprintf('preprocess: assigning IDs to %s... [%s]', CountPhrase::phrase(count($blocks), 'block'), MemoryDebug::getMemoryUsage()));
        $blocks = self::assignCanonicalIds($blocks);

        // Item 5.1: repo/scope labels are run context, so they are
        // (re)computed for every block here — cache-restored and freshly
        // extracted alike — after the cache-save pass above. Nothing
        // label-shaped therefore reaches the `.idx` blobs: a stale cache
        // cannot serve a stale (or silently empty) label because the stamp
        // always overwrites the default.
        //
        // Item 5.2 (W2b): the vendored marker rides the same pass with the
        // same law — run context, master-side only (no mark crosses the
        // worker wire), overwritten from THIS run's roots before any
        // consumer reads one. Detection is always-on (inert to output by
        // default); the demotion it feeds is armed by --scope at the
        // report seam. Fail-open lock notes join the run's skip-notes
        // channel (FileScanner lineage), never a silent swallow.
        // m-2 (W2b r1 cure): the per-file stamp rides the scope arm.
        // The ONLY ->vendored consumer (VendoredSection) is armed by a
        // non-'all' --scope; a default scope=all run would pay one
        // bounded 4 KiB header peek per unique file for a mark with no
        // reader. The law-bearing funnel is ReportStage's restamp (runs
        // unconditionally, repairs cache-replay marks before its split
        // reads one), so skipping the preprocess stamp when unarmed
        // cannot leak a stale mark: nothing demotes on that path. Lock
        // notes stay honest either way — ReportStage merges the
        // marker's notes into scanNotes on every run.
        $vendorMarker = \Phpdup\Scanning\VendorMarker::forRoots($config->paths);
        // Item 5.1: one resolver instance for the run (per-directory memo —
        // a fresh labelOf() per block would re-stat the boundary chain
        // every time). Stamps repo + package + scope on every block,
        // unconditional like the legacy static call it replaces.
        $repoLabels   = RepoLabels::forRoots($config->paths);
        $vendorArmed  = $config->scope !== \Phpdup\Reporting\ClusterScope::FILTER_ALL;
        foreach ($blocks as $b) {
            $repoLabels->stampBlock($b);
            if ($vendorArmed) {
                $vendorMarker->stamp($b);
            }
        }
        foreach ($vendorMarker->notes() as $note) {
            $state->scanNotes[] = $note;
        }
        // Item 5.1: manifest fail-open notes ride the same channel.
        foreach ($repoLabels->notes() as $note) {
            $state->scanNotes[] = $note;
        }
        // roster-S23: the contained-ingest total rides the same note
        // channel as the run-truth line (S37 fold doctrine: past any
        // per-row list, the count line carries the truth). Opt-in by
        // corruption — a clean run appends nothing here, so the frozen
        // payload surfaces never see this arm.
        if ($state->malformedMinedRows > 0) {
            $state->scanNotes[] = sprintf(
                'census ingest: %s skipped this run — the run continued; determinism breaches crash loudly',
                CountPhrase::phrase($state->malformedMinedRows, 'malformed mined-row payload'),
            );
        }
        $state->debug($output, sprintf('preprocess: ID assignment complete, transitioning to next stage... [%s]', MemoryDebug::getMemoryUsage()));

        $state->blocks = $blocks;
        // Item 3.2 adoption (MINE-D-2): master-side derivation over the
        // shared substrate once the block set is final (census re-query +
        // statement-list spans; §5c one-miner law satisfied by asking,
        // never re-walking). Gated on the actual arm, not the raw knob:
        // a corpus that mined no rows armed nothing, and buildHelpers()
        // refuses over an unarmed index (Fail Fast doctrine shared with
        // recordIdiomFile()). ReportStage/display routing of the result
        // is a reported follow-on (ROLLUP's reporting train owns the
        // surfaces); the ledger is reachable meanwhile via
        // $state->sequenceIndex->helperAdoption().
        $adoptIndex = $state->sequenceIndex;
        if ($helperDemand && $adoptIndex !== null && $adoptIndex->helpersArmed()) {
            $adoptIndex->buildHelpers($state->blocks);
        }
        $state->timings['preprocess'] = microtime(true) - $tPre;

        // Counter labels are deliberate (0.6): 'files' is what the scanner
        // handed this stage; 'reused' came from the per-file index cache
        // WITH at least one block (U19: a replayed positive-empty snapshot
        // is booked below as no blocks, like its cold twin — buckets stay
        // disjoint); 'processed' produced at least one comparable block;
        // 'no blocks' parsed cleanly but yielded none (enums, interfaces,
        // const-definitions, ...), freshly extracted or served from cache;
        // 'parse errors' failed to parse. Every scanned file is in exactly
        // one bucket: reused + processed + no blocks + parse errors == files.
        $output->writeln(sprintf(
            "<info>phpdup</info> %s (%d reused · %d processed · %d no blocks · %d parse errors) → %s",
            CountPhrase::files(count($scannedFiles)), $state->reusedFiles, $state->processedFiles, $state->skippedFiles, $state->parseErrors, CountPhrase::phrase(count($blocks), 'block'),
        ));

        // once-S37 (php-dup-finder-once-080): the count above is honest but
        // anonymous. At --verbose the run names every failing file with the
        // parser's real message — the difference between '26 parse errors'
        // and being able to fix them. Both fields are raw bytes (a crafted
        // filename, a parser message quoting source) so markup-escape at the
        // sink, the shell-S34 law Markup::escape documents (once-S62).
        if ($output->getVerbosity() >= OutputInterface::VERBOSITY_VERBOSE && $state->parseFailures !== []) {
            $shown = 0;
            foreach ($state->parseFailures as $failure) {
                if ($shown >= self::PARSE_FAILURE_DISPLAY) {
                    $output->writeln(sprintf(
                        '<comment>phpdup: … and %s more.</comment>',
                        CountPhrase::phrase(count($state->parseFailures) - $shown, 'parse failure'),
                    ));
                    break;
                }
                $output->writeln(sprintf(
                    '<comment>phpdup: parse failure %s: %s</comment>',
                    Markup::escape($failure['file']),
                    Markup::escape($failure['message']),
                ));
                $shown++;
            }
        }

        if ($this->showStats) {
            $this->printStats($output, $blocks);
        }

        $this->checkMemory($output);
    }

    /**
     * shell-S13 (leg B): the stat-only lane-picker. True when at least
     * WorkerPool::MIN_PARALLEL_ITEMS files look stale by mtime against
     * their snapshots (IndexStore::mtimeSuggestsStale) — enough cold work
     * for the early-spawned children to overlap the warm replay. A false
     * keeps the historic serial walk (and a wrong 'stale' only buys the
     * probe a provable pre-blob miss); this signal never decides
     * correctness, only which lane reads first.
     *
     * @param list<string> $files
     */
    private function coldSignalPresent(IndexStore $store, array $files): bool
    {
        $staleSighted = 0;
        foreach ($files as $f) {
            if ($store->mtimeSuggestsStale((string) $f) && ++$staleSighted >= WorkerPool::MIN_PARALLEL_ITEMS) {
                return true;
            }
        }

        return false;
    }

    /**
     * Ingest one 'mined' row of the §5c one-row stream into the run's
     * SequenceIndex, keyed by flavor.
     *
     * Item 2.1 (§5c): the one generic scalar row — flavor-keyed payload,
     * v1 flavor stmtseq. Feeds the single SequenceIndex when a consumer
     * armed demand; silently ignored otherwise (rows cannot appear without
     * demand today — the walker is demand-gated — but the row stream is
     * deliberately dumb so 3.x flavors never touch this dispatch again).
     *
     * Item 3.1 ingestion (MINE-D): the 'idiom' flavor is the first 3.x
     * rider of that promise — it lands HERE, in the 'mined' dispatch,
     * keyed by flavor. The stmtseq arm is unchanged; the idiom rows were
     * already inert against it (payload entries carry sites/edges, never
     * 'hashes'), and the explicit flavor key keeps each arm honest even
     * with both demands armed on one run.
     *
     * Item 3.5 ingestion (MINE-E): the 'calls' flavor is the third rider
     * of the 2.1 promise, keyed by flavor exactly like the idiom arm. Its
     * payload entries carry names/lines/args and never 'hashes', so an
     * explicit branch is MANDATORY: without one the tolerate-unknown
     * continue in the stmtseq arm would silently swallow every calls row.
     * Item 3.3 (MINE-E) literal: same doctrine, own flavor key; the
     * 6-arity literal rows carry no 'hashes' key either, so they too need
     * the explicit branch ahead of the stmtseq arm.
     *
     * roster-S23 containment (owner ruling 2026-12-03, arm a): the
     * corrupt-DATA vocabulary of this ingest — JsonException from each
     * flavor's JSON_THROW_ON_ERROR payload decode and
     * InvalidArgumentException from the census classes' row-shape/UTF-8
     * admission screens (SubtreeCensus, CallSequenceCensus, LiteralCensus)
     * and from the SequenceIndex empty-list refusal — is caught per row:
     * the row is skipped, counted into $state->malformedMinedRows, and
     * disclosed on the scanNotes channel (the shipped summary.scan_notes
     * carrier — no new emission key, no schema event; roster-S54/S30
     * doctrine), and the run continues. The determinism vocabulary stays
     * LOUD by design: the bare \LogicException sites — the SequenceIndex
     * refusals-while-unarmed that the arm-before-record contract guards,
     * and the fold-consistency pins (SubtreeCensus::pinConsistency,
     * LiteralCensus' sample/rawLen divergence refusal) — are the PARENT
     * class of InvalidArgumentException in PHP's hierarchy, so a catch of
     * the child never admits them: the split is native to the class
     * hierarchy, no narrowing work required. A contained row may leave
     * the entries validated BEFORE its throw-point already folded — the
     * census classes' documented partial-ingest posture (roster-S14
     * bump-before-mutation); the skip note names it, and replaying the
     * same poison folds identically (deterministic loss, never a
     * silent shuffle).
     *
     * @param array<string, mixed> $row
     */
    private function ingestMinedRow(
        PipelineState $state,
        array $row,
        bool $sequenceDemand,
        bool $idiomDemand,
        bool $callDemand,
        bool $literalDemand,
        bool $helperDemand,
    ): void {
        $flavor = (string) ($row['flavor'] ?? '');
        $file   = (string) ($row['file'] ?? '');
        try {
            if ($flavor === 'idiom') {
                if ($idiomDemand) {
                    $index = $state->sequenceIndex ??= new SequenceIndex();
                    // armIdioms is idempotent; calling it per row keeps
                    // the ingest one line (the SequenceIndex refuses idiom
                    // payloads while unarmed — Fail Fast — so the arm must
                    // precede the record; that refusal LogicException is
                    // a wiring breach and stays outside this catch).
                    $index->armIdioms();
                    // Item 3.2 (MINE-D-2): adoption rides the same armed
                    // census — per-row idempotent arm, no new row flavor,
                    // nothing extra over the wire.
                    if ($helperDemand) {
                        $index->armHelpers();
                    }
                    $index->recordIdiomFile(
                        $file,
                        (string) ($row['payload'] ?? ''),
                    );
                }
            } elseif ($flavor === 'calls') {
                if ($callDemand) {
                    $index = $state->sequenceIndex ??= new SequenceIndex();
                    // armCalls is idempotent; refusing-while-unarmed
                    // lives in recordCallFile (Fail Fast, stays loud).
                    $index->armCalls();
                    $index->recordCallFile(
                        $file,
                        (string) ($row['payload'] ?? ''),
                    );
                }
            } elseif ($flavor === 'literal') {
                if ($literalDemand) {
                    $index = $state->sequenceIndex ??= new SequenceIndex();
                    $index->armLiterals();
                    $index->recordLiteralFile(
                        $file,
                        (string) ($row['payload'] ?? ''),
                    );
                }
            } elseif ($sequenceDemand) {
                // roster-S23: the stmtseq decode joins the throw-on-error
                // posture of the census decodes — a payload that fails to
                // parse is corrupt DATA and counts like its flavor
                // siblings. The per-entry tolerate-unknown continue below
                // stays documented VERSION tolerance (a future payload
                // shape), not corruption — it never counted and still
                // does not.
                $entries = json_decode((string) ($row['payload'] ?? ''), true, 512, JSON_THROW_ON_ERROR);
                if (is_array($entries)) {
                    $index = $state->sequenceIndex ??= new SequenceIndex();
                    foreach ($entries as $e) {
                        if (!is_array($e) || !isset($e['hashes']) || !is_array($e['hashes'])) {
                            continue; // tolerate future payload shape
                        }
                        $index->recordList(
                            $file,
                            array_values(array_map('strval', $e['hashes'])),
                            (int) ($e['firstLine'] ?? 0),
                            (int) ($e['lastLine'] ?? 0),
                            (string) ($e['ownerKind'] ?? ''),
                        );
                    }
                }
            }
        } catch (\JsonException | \InvalidArgumentException $e) {
            $state->malformedMinedRows++;
            // ControlText::visible keeps a payload-derived message (JSON
            // errors echo a snippet of the corrupt bytes) from forging
            // lines into the note channel — the one shared venue,
            // roster-S01 lineage. Clean text passes through byte-identical.
            $state->scanNotes[] = sprintf(
                'census ingest: malformed %s mined-row payload for %s — row skipped: %s',
                $flavor,
                ControlText::visible($file),
                ControlText::visible($e->getMessage()),
            );
        }
    }

    /**
     * E-05 (php-dup-finder-once-014): ingest one terminal 'plugin_notes'
     * row into the run's scan-notes carrier.
     *
     * The payload is a JSON list of single-line note strings — the exact
     * text Normalizer::pluginSkipNotes() renders on the in-process legs
     * ('normalization plugin <FQCN> skipped after throwing (run
     * degraded): <reason>') — so a forked run names plugin skips with the
     * same words a serial run has always named them, and the
     * once-140/once-S69 contract in docs/PLUGINS.md holds on BOTH postures
     * instead of only the in-process half.
     *
     * Two dedupe layers keep the carrier honest (the dedupe law): the
     * worker collapses identical note strings across its tooling
     * instances before minting the row, and this arm applies the
     * RefactorStage-style per-string check — chunk lanes and workers each
     * mint the same first-reason for the same plugin, so the run carries
     * one note per distinct string, never a per-file (or per-chunk) spam.
     * Genuinely different first-reasons for one plugin stay disclosed:
     * they are different facts, not duplicates.
     *
     * Containment rides the roster-S23 precedent in voice: a corrupt
     * payload is skipped with one named scan-note (ControlText::visible
     * keeps payload bytes from forging lines into the channel — the
     * roster-S01 venue). No run-level counter joins PipelineState here:
     * unlike mined rows, a lost plugin_notes row loses nothing
     * census-shaped, and the notes themselves stay disclosed by every
     * other worker that minted them.
     *
     * @param array<string, mixed> $row
     */
    private function ingestPluginNotesRow(PipelineState $state, array $row): void
    {
        try {
            $notes = json_decode((string) ($row['payload'] ?? ''), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            $state->scanNotes[] = sprintf(
                'plugin notes ingest: malformed plugin_notes payload — row skipped: %s',
                ControlText::visible($e->getMessage()),
            );

            return;
        }
        if (!is_array($notes)) {
            $state->scanNotes[] = 'plugin notes ingest: malformed plugin_notes payload (not a list) — row skipped';

            return;
        }
        foreach ($notes as $note) {
            if (!is_string($note) || $note === '') {
                continue; // tolerate future payload shape (never counted, never fatal)
            }
            if (!in_array($note, $state->scanNotes, true)) {
                $state->scanNotes[] = $note;
            }
        }
    }

    /**
     * shell-S13 (leg B): the one construction venue for the phase-2b
     * worker and pool, shared by the early-spawn arm (cold children start
     * while the parent replays its warm hits) and the classic post-walk
     * arm. engine-019 unchanged: --no-cache threads into the worker's
     * on-disk AST cache through $useCache, so a no-cache run parses fresh
     * and leaves the cache dir byte-untouched. Each call site still hands
     * the pool its own shell-S12 cancellation probe inline (the
     * WorkerPoolTest call-shape pin audits that closure text).
     *
     * @return array{0:\Closure(list<string>):\Generator<int, array<string, mixed>>, 1:WorkerPool}
     */
    private function makeParallelLane(
        \Phpdup\Cli\Config $config,
        int $workerCount,
        OutputInterface $output,
        bool $idiomDemand,
        bool $callDemand,
        bool $literalDemand,
    ): array {
        $worker = new PreprocessWorker($config, astDiskCache: $this->useCache, idiomMining: $idiomDemand, callSequence: $callDemand, literalCensus: $literalDemand);
        $pool = new WorkerPool(workers: $workerCount);
        $task = static function (array $batch) use ($worker, $output): \Generator {
            yield from $worker->processStream($batch, $output);
        };

        return [$task, $pool];
    }

    /**
     * sh-02 (php-dup-finder-shell-002) fix round 1 (finding 2): the classic
     * straggler bypass drives $task in-process — but runStreaming's ENTRY
     * arm did two cheap things the bypass must not silently drop: the
     * once-180 non-blocking reap tick (even a no-work call sweeps abandoned
     * children; the hygiene beat a long-lived serve loop leans on, whose
     * only call sites live inside runStreaming) and the shell-S12
     * pre-armed-cancel quiet abort (a cancel armed before the first pull
     * starts nothing at all). This lane mirrors BOTH in the same order and
     * with the same first-pull timing as the pooled path: the empty-items
     * leg reaches runStreaming's reap and stops at its `!$items` return
     * before any fork (the socketpair seam stays at zero), then the entry
     * cancel check, then the exact $task stream the pool's internal serial
     * fallback yields — rows and counters unchanged, entry semantics equal.
     *
     * @param \Closure(list<string>):\Generator<int, array<string, mixed>> $task
     * @param list<string> $items non-empty (the call site gates on it)
     */
    private static function serialBypassLane(
        WorkerPool $pool,
        \Closure $task,
        array $items,
        ?\Closure $cancel,
    ): \Generator {
        yield from $pool->runStreaming([], $task, $cancel);
        if ($cancel !== null && $cancel()) {
            return;
        }
        yield from $task($items);
    }

    /**
     * Build the per-file IndexStore config-key. E-20 consolidated the
     * hand-rolled field roster this method carried into the single
     * Config::cacheFingerprintExtraction() venue, which now owns the
     * shell-S16 / shell-027 / once-026 field-by-field law (and closed
     * the max_file_size / exclude / max_document_frequency bindings the
     * old list missed). The method keeps its name as the stage's
     * testable seam — iter()'s call site and the reflection mirrors in
     * tests/Unit/Persistence/IndexStoreTest.php bind to it.
     */
    private function indexStoreConfigKey(\Phpdup\Cli\Config $config): string
    {
        return $config->cacheFingerprintExtraction();
    }

    /**
     * roster-S56 (fixes roster-062): bind the operator's max_df knob onto the
     * token tier's seeding screen at the harvest venue — the one place that
     * knows the tier's real denominator. The shipped default
     * (Config::DEFAULT_MAX_DF) is a deliberate sentinel: at it we pass null
     * and the tier keeps its {@see TextRunHarvester::MAX_DF} posture verbatim,
     * so DEFAULT-OFF runs stay byte-identical on every surface. Any other
     * value maps through {@see TextRunHarvester::effectiveDfCap()}:
     * n_eff = max(2, min(MAX_DF, ceil(ratio × corpusFiles))) — ceil for
     * AST-tier parity (NgramInvertedIndex::maxDfFor), saturating at the
     * 64-file ceiling (ratio = 1 is a no-op), floored at 2 (composing with
     * roster-S48's below-window gate, untouched). corpusFiles is the ADMITTED
     * text-file count — post the roster-S54 size gate, exactly the roster the
     * harvest reads.
     */
    private static function tokenTierDfCap(\Phpdup\Cli\Config $config, int $corpusFiles): ?int
    {
        if ($config->maxDocumentFrequency === \Phpdup\Cli\Config::DEFAULT_MAX_DF) {
            return null; // unbound: the tier's constant posture (default)
        }

        return TextRunHarvester::effectiveDfCap($corpusFiles, $config->maxDocumentFrequency);
    }

    /**
     * Canonical block ordering + content-derived ids (CI-85 T2, r3 wording).
     *
     * Sort key: (file, range start, range end, kind, namespace, class,
     * name, structuralHash) — the per-member fields of the report's
     * members[] rows. (size is also emitted but content-derived, hence
     * equal under a hash tie; repo/scope are run-context off the file
     * path, equal by the file key, stamped after mint.) Ids are then
     * rank-within-hash8-prefix, which makes ids independent of arrival
     * order (distinct families that happen to collide on the 8 hash
     * chars share one rank sequence — the historic byte contract the
     * collision belt now pins honestly, alongside the once-064
     * hardening below).
     *
     * once-064 (DET-03) hardens the eight-key collision boundary this
     * mint sits on. A FULL tie — all eight keys equal, i.e. a genuine
     * redeclaration, effectively unreachable from valid sources —
     * keeps ARRIVAL order under the stable usort, and the prefix-keyed
     * counter then labels the tied members positionally (p_0, p_1,
     * ...). To make that label distinctness STRUCTURAL rather than
     * incidental, every minted byte is registered in $mintedIds and a
     * rank that would repeat (possible only if the counter or the
     * comparator's totality regresses) takes a monotonic uid suffix in
     * canonical order — scan-deterministic, arrival-independent, and
     * inert on every reachable input today. The belt
     * (PreprocessStageCanonicalIdCollisionBeltTest) constructs the
     * real redeclaration shape, pins the positional bytes it mints,
     * and pins the guard's presence so the boundary cannot be silently
     * weakened.
     *
     * DETERMINISM BOUNDARY, stated exactly (the r2 review caught my r2
     * wording overclaiming twice — "kills every OBSERVABLE tie" / "no
     * report byte can observe the permutation" / "immaterial to bytes"
     * were FALSE as written; the erratum is owned in this method's
     * successor commit message):
     *   GUARANTEED — (i) the r1 class-asymmetric tie leak is closed:
     *       members[] rows embed `class`, six keys allowed such ties to
     *       reach report bytes (reviewer reproduced the 2/4 report-md5
     *       split), and namespace+class remove exactly that exposure;
     *   (ii) for an orbit that still ties under eight keys, the minted
     *       family labels and every members[]-field projection are
     *       host-independent, because tied members' emitted fields are
     *       byte-equal and ids are positional labels within the family;
     *   (iii) once-064 — `Cluster::$medoidId` rides this boundary: the
     *       label `pickMedoid` breaks its final tie on (first member
     *       in list) is a minted id, and the rank counter plus the
     *       once-064 emit guard above make minted ids distinct for
     *       EVERY input by construction — no tie-break can exceed the
     *       boundary, and two members can never present the same
     *       label. Within a full eight-key tie the members' emitted
     *       fields are byte-equal, so the audit-md/diff medoid mark
     *       cannot observe which physical sibling holds the label;
     *       the belt constructs exactly this shape and pins it.
     *   NOT GUARANTEED — normalization-equality is the boundary, and the
     *       raw AST remains a downstream handle: default/aggressive
     *       modes fold LITERAL differences, so orbit members can have
     *       differing raw ASTs (reviewer TiedLit craft: same-line
     *       closures differing only `+1` vs `+2` share hash 33aea77f),
     *       and `holes[].observed` is projected from the raw AST in
     *       member-position order (AntiUnifier seeds and walks members;
     *       JsonReporter dumps the list unsorted). Such an orbit can
     *       permute holes[].observed ORDER bytes in the JSON/HTML/
     *       refactor-tests surfaces under --no-lazy-ast + adversarial
     *       arrival. Production default (lazy-AST) fail-fast-crashes on
     *       this exact shape in BlockAstLoader (pre-existing r1 Minor-3)
     *       — that SHIELDS the surface only as an architectural
     *       accident, not a designed guard. Residual exposure is filed
     *       as a wave-5 OWNER-DECISION backlog row (normalize observed
     *       at mint / pin arrival order / declare --no-lazy-ast
     *       best-effort). Inside-orbit physical-to-label binding also
     *       still rests on per-file emission contiguity + PHP>=8.0
     *       stable usort — true today; the pinning test
     *       (PreprocessStageIdDeterminismTest) covers the mint-label and
     *       members[]-field layer ONLY, not raw-AST projections.
     *
     * @param list<Block> $blocks
     * @return list<Block> the same blocks, canonically ordered, ids minted
     */
    private static function assignCanonicalIds(array $blocks): array
    {
        // shell-S26 (php-dup-finder-shell-027): Schwartzian transform —
        // decorate each block with its eight-key tuple ONCE, sort the
        // pairs, then undecorate. The old comparator rebuilt two
        // 8-element arrays per comparison (O(n log n) pair-mints); the
        // decorated tuple holds exactly the same values in the same
        // shape, so `$x[0] <=> $y[0]` returns what the inline pair
        // comparison returned: byte-identical ordering, and the stable
        // usort (PHP >= 8.0) still keeps ARRIVAL order for full ties.
        /** @var list<array{0: array<int|string>, 1: Block}> $decorated */
        $decorated = [];
        foreach ($blocks as $b) {
            $decorated[] = [[
                $b->file, $b->range->start, $b->range->end, $b->kind,
                $b->namespace ?? '', $b->class ?? '', $b->name ?? '', $b->structuralHash,
            ], $b];
        }
        usort($decorated, static fn (array $x, array $y): int => $x[0] <=> $y[0]);

        /** @var array<string,int> $rankByPrefix next free rank within each hash8 prefix family */
        $rankByPrefix = [];
        /** @var array<string,true> $mintedIds every id minted this call (once-064 emit guard) */
        $mintedIds = [];
        $collisionUid = 0;
        /** @var list<Block> $sorted */
        $sorted = [];
        foreach ($decorated as [, $b]) {
            $prefix = substr($b->structuralHash, 0, 8);
            $ranked = $prefix . '_' . ($rankByPrefix[$prefix] = ($rankByPrefix[$prefix] ?? -1) + 1);
            // once-064 (DET-03): structural distinctness at the eight-key
            // collision boundary — a rank byte that would repeat takes a
            // canonical-order uid suffix instead. Never fires on reachable
            // input; see the method docblock.
            $b->id = isset($mintedIds[$ranked]) ? $ranked . '_u' . ++$collisionUid : $ranked;
            $mintedIds[$b->id] = true;
            $sorted[] = $b;
        }
        return $sorted;
    }

    /**
     * Item 2.1 §5c/2.1 suppression — the doc's three rules, expressed on
     * run-local evidence every fragment carries:
     *   S-eq: the run equals a whole block ALREADY MINTED (a declaration
     *       body present in the roster, or a top-level bucket the script
     *       fold minted) — the doc's "suppress a fragment when it equals
     *       a whole block already clustered", stated on extraction
     *       evidence because clustering has not happened yet at this
     *       seam.
     *   S-floor: fewer than FRAGMENT_MIN_SITES (doc fragment_min_sites=3)
     *       sites carry the run's CONTENT — support is counted on the
     *       per-block (run-local normalized) structuralHash, which is
     *       offset-invariant: the identical 4-statement run in two
     *       functions with different surrounding bodies counts as the
     *       same run (list-relative keys are not: first-appearance
     *       variable numbering shifts with the list prefix).
     *   S-max:   a one-statement EXTENSION of the run exists in the same
     *       file — an enumerated (pos±1, size+1) window — whose support
     *       is >= this run's. The chain argument makes ONE-step lookahead
     *       exact AMONG MINTED WINDOWS: any site of an s+2 window is a
     *       site of its s+1 prefix, so non-maximality always shows a
     *       one-step witness whenever that s+1 intermediate was itself
     *       minted — a window below the node-size mint floor leaves no
     *       witness slot and a non-maximal run can survive (narrow,
     *       disclosed v1 hole; it bites only tiny-statement runs).
     *       Cross-file asymmetric containment (the longer run
     *       appears only inside ANOTHER file's body) is not suppressed
     *       in v1 — that is the §5c nested-family law shared with
     *       3.1/6.3/7.2, whose SequenceIndex substrate this pass feeds.
     * Nested chains with strictly falling support survive at every step
     * (5,4,3…) — honest "maximal at this support" findings. v1 stitches
     * GAP-FREE runs only; the doc's type-3 gap budget rides its
     * consumers.
     *
     * The pass MUST run over the union of reused and freshly processed
     * blocks and MUST NOT consult SequenceIndex (warm files emit no
     * rows) — that asymmetry is what keeps cold and warm runs identical.
     *
     * @param list<Block> $blocks
     * @return list<Block>
     */
    private static function suppressNonMaximalFragments(array $blocks): array
    {
        $support = [];
        $fragsByFile = [];
        $anyFrag = false;
        foreach ($blocks as $b) {
            if ($b->kind === BlockExtractor::FRAGMENT_KIND) {
                $anyFrag = true;
                if ($b->structuralHash !== '') {
                    $support[$b->structuralHash] = ($support[$b->structuralHash] ?? 0) + 1;
                    $fragsByFile[$b->file][] = $b;
                }
            }
        }
        if (!$anyFrag) {
            return $blocks; // default corpora: untouched, in identity order
        }

        // (pos,size) -> support lookup per file, for the extension witnesses.
        $ext = [];
        foreach ($fragsByFile as $file => $list) {
            foreach ($list as $b) {
                $ext[$file][$b->fragmentPos . ':' . $b->fragmentSize] = $b->structuralHash;
            }
        }

        $kept = [];
        foreach ($blocks as $b) {
            if ($b->kind !== BlockExtractor::FRAGMENT_KIND) {
                $kept[] = $b;
                continue;
            }
            if ($b->fragmentWhole || $b->structuralHash === '') {
                continue; // S-eq (or malformed)
            }
            $own = $support[$b->structuralHash] ?? 0;
            if ($own < self::FRAGMENT_MIN_SITES) {
                continue; // S-floor
            }
            $need = max(self::FRAGMENT_MIN_SITES, $own);
            $pos  = $b->fragmentPos;
            $size = $b->fragmentSize;
            $leftExt  = $ext[$b->file][$pos - 1 . ':' . ($size + 1)] ?? null;
            $rightExt = $ext[$b->file][$pos . ':' . ($size + 1)] ?? null;
            if (($leftExt !== null && ($support[$leftExt] ?? 0) >= $need)
                || ($rightExt !== null && ($support[$rightExt] ?? 0) >= $need)) {
                continue; // S-max: same-file one-step extension carries at least this much support
            }
            $kept[] = $b;
        }

        return $kept;
    }

    /** @param list<Block> $blocks */
    private function printStats(OutputInterface $out, array $blocks): void
    {
        $kinds = [];
        $sizes = [];
        foreach ($blocks as $b) {
            $kinds[$b->kind] = ($kinds[$b->kind] ?? 0) + 1;
            $sizes[] = $b->size;
        }
        ksort($kinds);
        $out->writeln('  block kinds:');
        foreach ($kinds as $k => $n) {
            $out->writeln(sprintf('    %-10s %d', $k, $n));
        }
        if ($sizes) {
            sort($sizes);
            $p = fn(float $q): int => $sizes[(int)floor($q * (count($sizes) - 1))];
            $out->writeln(sprintf(
                '  size: min=%d p50=%d p90=%d p99=%d max=%d',
                $sizes[0], $p(0.5), $p(0.9), $p(0.99), end($sizes)
            ));
        }
    }
}
