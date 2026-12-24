<?php
declare(strict_types=1);

namespace Phpdup\Parallel;

use PhpParser\Node\Stmt;
use Phpdup\Census\CallSequenceMiner;
use Phpdup\Census\LiteralMiner;
use Phpdup\Census\SubtreeMiner;
use Phpdup\Cli\Config;
use Phpdup\Extraction\Block;
use Phpdup\Extraction\BlockExtractor;
use Phpdup\Fingerprint\NgramFingerprint;
use Phpdup\Fingerprint\SubtreeHasher;
use Phpdup\Ir\IrLifter;
use Phpdup\Ir\IrPrinter;
use Phpdup\Normalization\DbOpRegistry;
use Phpdup\Normalization\Normalizer;
use Phpdup\Normalization\PluginRegistry;
use Phpdup\Normalization\ShapeFingerprint;
use Phpdup\Parsing\AstCache;
use Phpdup\Parsing\AstParser;
use Phpdup\Util\Framing;
use Phpdup\Util\Json;
use Phpdup\Util\LineRange;
use Phpdup\Util\MemoryDebug;
use Phpdup\Util\CanonicalNodePool;
use Phpdup\Util\StmtHash;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Per-worker preprocessing routine: parse → extract → normalize →
 * hash → ngram-fingerprint for a batch of files. Stateless; safe to
 * run inside a forked child.
 *
 * Two entry points, same row stream:
 *  - {@see processStream()} — the generator twin (shell-008): yields each
 *    file's rows the moment that file completes, so a forked child streams
 *    records over the socketpair progressively instead of materializing
 *    the whole chunk's Block graph before the first write.
 *  - {@see process()} — thin drain over the twin, kept as the array API
 *    for serial callers (only the unit pins consume it now; the streaming
 *    stage task calls the generator directly).
 *
 * Returns a list of arrays (not Block objects) so the master can
 * deduplicate IDs after collecting batches from all workers.
 *
 * A corrupt mined-row payload is contained master-side by PreprocessStage
 * (roster-S23, owner ruling arm a): JsonException/InvalidArgumentException
 * from the decode and admission screens skip the row into the
 * malformed_mined_rows scan-note count, and the run continues. Bare
 * \LogicException stays outside that vocabulary — an unarmed refusal or a
 * fold-consistency breach crashes loudly (Fail Fast law).
 *
 * This class's own deliberate per-file soft catch in {@see processStream()}
 * (any Throwable while processing one file yields one 'error' row) is KEPT:
 * leg (b)'s drop was declined by the same ruling, so one poison file fails
 * softly and never takes the forked run to exit 255.
 *
 * eng-07 (php-dup-finder-engine-004) narrows that envelope's blast radius
 * for ONE failure class: a >1000-condition match arm folds (in default AND
 * aggressive mode) into a left-leaning OR chain whose CANONICAL tree fails
 * the engine-017 depth pre-flight. That throw used to ride the per-file
 * envelope and drop EVERY block of an otherwise clean file. The fingerprint
 * legs (per block) and the stmtseq pass (per statement list) now contain
 * exactly the depth refusal (grammar: {@see self::isDepthRefusal()}) and
 * count the lost unit onto the existing 'oversized' row surface — the
 * run's block-level skip-note venue, so the wire vocabulary, the
 * SerializedClassAllowList admission posture, and JsonSchemaSpec's summary
 * shape all stay byte-identical. Any other throw keeps the historic
 * file-level error-row behaviour.
 *
 * E-05 (php-dup-finder-once-014) adds ONE batch-terminal row: the child's
 * normalization-plugin skip notes ride out as a scalar-JSON `plugin_notes`
 * payload ({@see \Phpdup\Util\Framing::ROW_PLUGIN_NOTES} owns the shape and
 * the Socketpair law it obeys). The serial lane drains the very same rows
 * in-process, so fork and serial runs agree on `summary.scan_notes` by
 * construction — the silence this arm closes was the forked child keeping
 * its memoised plugin throws to itself while the run exited 0.
 *
 * sh-27 (php-dup-finder-shell-029) collapses the cold path to ONE FRAME
 * PER FILE: a file's comparable blocks now leave the worker inside a
 * single scalar `blockfile` row ({@see \Phpdup\Util\Framing::ROW_BLOCK_
 * FILE}), replacing the historic per-block row stream that paid a
 * serialize in the child, an unserialize per row in the drain, and a
 * re-serialize per file on the store side. The envelope bytes are the
 * persisted bytes (IndexStore::saveBlob accept-validate-persists them
 * unscreened-reserialized), so the graph crosses the fork once and the
 * store never re-mints what the worker already minted. The historic
 * per-block shape stays the emission for the one file whose envelope
 * would breach the frame ceiling ({@see self::ENVELOPE_MAX_BYTES}) —
 * the monster path behaves exactly as before this step.
 *
 * @phpstan-type PreprocessedRow array{type: 'block', file: string, block: Block}
 *   |array{type: 'blockfile', file: string, payload: string}
 *   |array{type: 'error', file: string, message: string}
 *   |array{type: 'skipped', file: string, blocks: 0}
 *   |array{type: 'oversized', file: string, dropped: int}
 *   |array{type: 'mined', file: string, flavor: string, payload: string}
 *   |array{type: 'plugin_notes', payload: string}
 */
final class PreprocessWorker
{
    /**
     * sh-27: largest per-file block envelope this worker will frame.
     * The pool caps every record at Framing::MAX_FRAME_BYTES after the
     * row decoration (type/file keys + the 4-byte length header); the
     * envelope must fit inside that cap with room to spare for the
     * longest source path a chunk can carry. A file whose blocks
     * out-grow the envelope falls back to the historic per-block rows
     * — the same cap law those rows already obeyed one block at a time.
     */
    public const ENVELOPE_MAX_BYTES = Framing::MAX_FRAME_BYTES - 65_536;

    /**
     * @param bool $astDiskCache The run's cache policy for the on-disk AST
     *        cache (engine-019). PreprocessStage threads its useCache flag
     *        (--no-cache clears it); false collapses the worker's AstCache
     *        to its disabled ''-dir no-op form so the run neither writes
     *        parser blobs nor serves pre-planted ones. Defaults to true so
     *        every array-API caller keeps the historic behaviour.
     * @param bool $idiomMining Item 3.1 substrate demand gate: when false
     *        (the default — every current caller) the stmtseq leg is the
     *        ONLY mining done and the row stream is byte-identical to the
     *        historic one (pinned). When true, the SAME single traversal's
     *        statement lists additionally feed SubtreeMiner, emitting one
     *        extra scalar 'mined' row per file with flavor 'idiom' —
     *        §5c's "attach flavors without a second pass" promise. The
     *        Config-to-stage demand surface is a later lane; until then
     *        only tests and future armed paths set this true.
     * @param bool $callSequence Item 3.5 demand gate (MINE-E): when true the
     *        SAME single traversal's statement lists additionally feed
     *        CallSequenceMiner, emitting one extra scalar 'mined' row per
     *        file with flavor 'calls'. Default false = the row stream is
     *        byte-identical to the historic one (pinned by tests). Rides
     *        the idiom armed-posture: Config requires idiom_mining for it.
     * @param bool $literalCensus Item 3.3 demand gate (MINE-E): when true
     *        the file's already-parsed raw statements additionally feed
     *        LiteralMiner (a whole-file walk of the SAME in-memory tree —
     *        no second parse, no second file read), emitting one extra
     *        scalar 'mined' row per file with flavor 'literal'. Default
     *        false = byte-identical historic stream (pinned). Reads RAW
     *        literals, which no other leg preserves.
     */
    public function __construct(
        private readonly Config $config,
        private readonly bool $astDiskCache = true,
        private readonly bool $idiomMining = false,
        private readonly bool $callSequence = false,
        private readonly bool $literalCensus = false,
    ) {
    }

    /**
     * Lazily built when the idiom flavor is armed (item 3.1); one miner
     * instance per worker process, reused across files — it holds no
     * per-file state (mineFile() is pure over its input lists).
     */
    private ?SubtreeMiner $idiomMiner = null;

    /**
     * Item 3.5 'calls' miner — same reuse posture as the idiom miner
     * (mineFile() is pure over its input lists; no per-file state).
     */
    private ?CallSequenceMiner $callMiner = null;

    /**
     * Item 3.3 'literal' miner — pure over the file's raw statements
     * (no per-file state; the walk reads the tree the cache/parse step
     * already produced, never re-parsing).
     */
    private ?LiteralMiner $literalMiner = null;

    /**
     * Order-stable serialisation of a string→string map for use in
     * tooling-cache keys. Sorting by key keeps the hash deterministic
     * across phpdup runs even when the user's `db_symbols` map is
     * authored in a different order.
     *
     * @param array<string,string> $map
     */
    private static function serializeStringMap(array $map): string
    {
        ksort($map);
        $out = '';
        foreach ($map as $k => $v) {
            $out .= $k . '=' . $v . ',';
        }
        return $out;
    }

    /**
     * eng-07 (php-dup-finder-engine-004): marker test for the two
     * engine-017 depth refusals that can fire while a block or a whole
     * statement list is fingerprinted — {@see \Phpdup\Util\AstSerializer::tokens()}
     * (the canonical pre-flight behind every hash/fingerprint leg) and
     * {@see \Phpdup\Normalization\Normalizer::deepClone()} (the input gate)
     * both name CacheBlob::MAX_DEPTH in their refusal text. The per-block
     * and per-list catches contain EXACTLY this grammar; every other
     * RuntimeException keeps the historic per-file error envelope
     * (Fail-Fast law: unrelated throws stay loud).
     */
    private static function isDepthRefusal(\RuntimeException $e): bool
    {
        return \str_contains($e->getMessage(), 'nesting deeper than CacheBlob::MAX_DEPTH');
    }

    /**
     * E-05 (php-dup-finder-once-014): gather the plugin skip notes minted
     * across every Normalizer this worker's tooling cache built.
     *
     * The Normalizer memo is per instance, keyed by FQCN with the first
     * reason kept; per-directory config layers mint several instances in
     * one worker, so the same plugin can surface once per instance —
     * identical texts collapse into one row entry here, genuinely
     * different first-reasons stay disclosed (honest, not spammed), and
     * the master-side ingest dedupe collapses across chunk rows.
     *
     * @param array<string, array<string, mixed>> $tooling
     * @return list<string>
     */
    private static function pluginSkipNotesFromTooling(array $tooling): array
    {
        $seen = [];
        foreach ($tooling as $entry) {
            $normalizer = $entry['normalizer'] ?? null;
            if (!$normalizer instanceof Normalizer) {
                continue; // defensive: the tooling builder always sets it
            }
            foreach ($normalizer->pluginSkipNotes() as $note) {
                $seen[$note] = true;
            }
        }

        return array_keys($seen);
    }

    /**
     * Fold a flat token list into a `token → count` multiset.
     *
     * Used by the option-5 IR-tier preprocessing path to produce a
     * shape compatible with {@see \Phpdup\Similarity\JaccardSimilarity}.
     *
     * @param list<string> $tokens
     * @return array<string,int>
     */
    private static function tokenMultiset(array $tokens): array
    {
        $bag = [];
        foreach ($tokens as $t) {
            $bag[$t] = ($bag[$t] ?? 0) + 1;
        }
        return $bag;
    }

    /**
     * Array API (serial callers): drain the whole batch into a list.
     *
     * Content-identical to collecting {@see processStream()} — this is only
     * the eager wrapper; the streaming behaviour lives in the twin.
     *
     * @param list<string> $files
     * @return list<array{type: 'block'|'error'|'skipped'|'oversized'|'mined'|'plugin_notes', file?: string, block?: Block, message?: string, blocks?: 0, dropped?: int, flavor?: string, payload?: string}>
     */
    public function process(array $files, ?OutputInterface $output = null): array
    {
        $out = [];
        foreach ($this->processStream($files, $output) as $row) {
            $out[] = $row;
        }
        return $out;
    }

    /**
     * Streaming twin (shell-008): yield each file's rows as soon as that
     * file completes.
     *
     * The fork-zone contract that makes this matter: WorkerPool::runStreaming
     * drives the child task with `foreach ($task($chunk) as $record)` and
     * writes every yielded record to the socketpair immediately. An
     * array-returning task therefore forces the child to materialize the
     * whole chunk (every Block with its canonical AST) before the parent
     * observes ANY record — peak child RSS of one full chunk and repaint
     * stalls at chunk granularity. A generator task streams per file:
     * first record observable while the chunk's later files are still
     * untouched. The pair-score path already proved this shape
     * (ClusterStage::scorePairs task).
     *
     * Buffer-and-discard is preserved at FILE granularity: rows are staged
     * in $fileRows and only yielded once the WHOLE file completed, so a
     * mid-file throw still never leaks partial rows for that file.
     *
     * @param list<string> $files
     * @return \Generator<int, array{type: 'block'|'error'|'skipped'|'oversized'|'mined'|'plugin_notes', file?: string, block?: Block, message?: string, blocks?: 0, dropped?: int, flavor?: string, payload?: string}>
     */
    public function processStream(array $files, ?OutputInterface $output = null): \Generator
    {
        $debug = $output !== null && $output->getVerbosity() >= OutputInterface::VERBOSITY_DEBUG;
        if ($debug) {
            $output->writeln(sprintf('worker: processing %d files in batch [%s]', count($files), MemoryDebug::getMemoryUsage()));
        }

        // engine-019: honour the run's cache policy here, not just at the
        // stage's IndexStore gate. Historically this line passed
        // config->cacheDir unconditionally, so a --no-cache run still wrote
        // fresh parser blobs AND still fingerprinted from pre-planted ones
        // (SEC-02's escape hatch). '' makes AstCache::isEnabled() false, so
        // get()/put() no-op and every file parses fresh — the same policy
        // shape RefactorStage applies to its BlockAstLoader's AstCache.
        $cache  = new AstCache($this->astDiskCache ? $this->config->cacheDir : '');
        $parser = new AstParser();
        $hasher = new SubtreeHasher();

        // Cache per-config tooling so paths sharing the same effective
        // config don't pay reconstruction cost. Keyed by a small fingerprint
        // of the fields the extractor / normalizer / fingerprinter read.
        $tooling = [];
        // shell-035: identity last-hit ahead of the fingerprint key. Config's
        // per-group memo hands every file of one matched group the SAME
        // derived instance, so consecutive same-group files no longer need
        // the sprintf key rebuilt at all (the 14-token key costs two
        // serializeStringMap ksort passes per call when db symbols are
        // configured). A different instance falls through to the keyed
        // cache unchanged — tooling is a pure function of the config's
        // fields, so serving by object identity is value-identical.
        $lastCfg   = null;
        $lastTools = null;
        // Build the plugin registry once per worker (plugin classes are
        // typically cheap to instantiate; we pass the same registry into
        // every Normalizer below).
        $pluginRegistry = $this->config->normalizationPlugins !== []
            ? PluginRegistry::fromClassNames($this->config->normalizationPlugins)
            : null;
        // shell-027: the canonical-node pool is per-WORKER shared (its whole
        // point is corpus-wide dedup), but whether it exists at all is now
        // decided by the EFFECTIVE config, not the root's — a per-directory
        // low_memory:true must get pool-backed normalization for its subtree.
        // Lazily minted inside $toolFor on the first lowMemory entry.
        $nodePool = null;
        $toolFor = static function (Config $cfg) use (&$tooling, &$lastCfg, &$lastTools, $pluginRegistry, &$nodePool): array {
            if ($cfg === $lastCfg && $lastTools !== null) {
                return $lastTools;
            }
            $key = sprintf(
                '%d|%d|%s|%d|%s|%s|%d|%d|%s|%s|%s|%s|%d|%d',
                $cfg->minBlockSize, $cfg->maxBlockSize,
                $cfg->normalizationMode, $cfg->ngramSize,
                implode(',', $cfg->allowedKinds),
                implode(',', $cfg->normalizationPlugins),
                $cfg->dbAware ? 1 : 0,
                $cfg->trinityCollapse ? 1 : 0,
                self::serializeStringMap($cfg->dbSymbolsMethods),
                self::serializeStringMap($cfg->dbSymbolsFunctions),
                $cfg->scorer,
                // Item 1.1 (§5a): the mode rewrites every n-gram key, so
                // two modes must never share one tooling entry inside a
                // worker. Belt + braces: the same value also rides the
                // IndexStore and ClusterCache config keys (cross-process
                // misfeed refusal) — one forgotten key = silently
                // mixed-mode bags in a warm cache.
                $cfg->fingerprintIdMode,
                // shell-027: exactly the Item-1.1 argument one knob over.
                // low_memory swaps the bag to CompactNgramBag's int-keyed
                // 63-bit form (and Normalizer's node-pool path), so a
                // per-directory low_memory subtree must never share one
                // tooling entry with the root's default. Key-namespace
                // route only: no PARSER_VERSION bump (fingerprintIdMode
                // precedent).
                $cfg->lowMemory ? 1 : 0,
                // Item 1.2 (three-key law, worker leg): the window posture
                // decides whether an oversized body yields 'window' blocks
                // or vanishes counted — different block SPECIES from the
                // same bytes, so two postures must never share one tooling
                // entry inside a worker. The same value rides the
                // IndexStore and ClusterCache config keys; one forgotten
                // key = silently mixed postures in a warm cache.
                // Key-namespace change only: no PARSER_VERSION bump
                // (fingerprintIdMode precedent).
                $cfg->windowOversized ? 1 : 0,
            );
            if (!isset($tooling[$key])) {
                // Build the DbOpRegistry with the user's symbol overlay
                // once per config-key so every block in this worker
                // batch shares the same lookup tables.
                $dbRegistry = ($cfg->dbSymbolsMethods === [] && $cfg->dbSymbolsFunctions === [])
                    ? null
                    : new DbOpRegistry(
                        customMethodOps: $cfg->dbSymbolsMethods,
                        customFunctionOps: $cfg->dbSymbolsFunctions,
                    );
                // shell-027: low_memory is read from the EFFECTIVE per-file
                // config, never the root capture the old closure made —
                // that capture is the bug that made per-dir low_memory a
                // silent no-op in the fork zone. The pool itself stays one
                // per worker (dedup is corpus-wide): minted on the first
                // lowMemory entry, shared by every later one.
                $lowMemory = $cfg->lowMemory;
                if ($lowMemory && $nodePool === null) {
                    $nodePool = new CanonicalNodePool();
                }
                $tooling[$key] = [
                    'extractor'  => new BlockExtractor($cfg->minBlockSize, $cfg->maxBlockSize, $cfg->allowedKinds, $cfg->windowOversized),
                    'normalizer' => new Normalizer(
                        mode: $cfg->normalizationMode,
                        plugins: $pluginRegistry,
                        dbAware: $cfg->dbAware,
                        dbOpRegistry: $dbRegistry,
                        trinityCollapse: $cfg->trinityCollapse,
                        lowMemory: $lowMemory,
                        nodePool: $nodePool,
                    ),
                    'fp'         => new NgramFingerprint($cfg->ngramSize, $lowMemory, $cfg->fingerprintIdsUnnumbered()),
                    // IR machinery is constructed lazily — only present
                    // when scorer=ir to keep the default path's startup
                    // cost unchanged.
                    'irLifter'   => $cfg->scorer === 'ir' ? new IrLifter($dbRegistry ?? new DbOpRegistry()) : null,
                    'irPrinter'  => $cfg->scorer === 'ir' ? new IrPrinter() : null,
                ];
            }
            $lastCfg   = $cfg;
            $lastTools = $tooling[$key];
            return $lastTools;
        };

        $fileIdx = 0;
        // Debug-run totals for the closing summary line. Tracked only when
        // DEBUG: the generator cannot materialize $out anymore, so the old
        // end-of-run array_filter over every row becomes these counters.
        $debugBlockRows  = 0;
        $debugBlockFiles = [];
        foreach ($files as $path) {
            ++$fileIdx;
            if ($debug) {
                $output->writeln(sprintf('worker: parsing file %d/%d: %s [%s]', $fileIdx, count($files), $path, MemoryDebug::getMemoryUsage()));
            }
            $stmts = $cache->get($path);
            if ($stmts === null) {
                if ($debug) {
                    $output->writeln(sprintf('worker: cache miss, parsing: %s', $path));
                }
                $stmts = $parser->parseFile($path);
                if ($stmts === null) {
                    if ($debug) {
                        $output->writeln(sprintf('worker: parse error for %s: %s', $path, $parser->lastError?->getMessage() ?? 'unknown'));
                    }
                    yield ['type' => 'error', 'file' => $path, 'message' => $parser->lastError?->getMessage() ?? 'parse error'];
                    continue;
                }
                $cache->put($path, $stmts);
            } else {
                if ($debug) {
                    $output->writeln(sprintf('worker: cache hit for: %s', $path));
                }
            }
            // Buffer-and-discard (Hazard-1): this file's rows are staged in
            // $fileRows and only reach the consumer once the WHOLE file
            // completed. A mid-file throw (unexpected AST shape, broken
            // normalization plugin, ...) must never leave a partial block
            // list in the stream — the master counts processed files by row
            // and caches exactly the rows it receives (PreprocessStage
            // cache-save), so a truncated list would be persisted as the
            // file's complete row set and silently hide the rest of the
            // file on every later incremental run.
            $fileRows   = [];
            $blockCount = 0;
            $fileBlocks = [];
            // eng-07: this file's depth-contained units (blocks whose
            // canonical fold or whole-list stmtseq pass failed the
            // engine-017 depth pre-flight), counted onto the 'oversized'
            // row below.
            $depthDrops = 0;
            try {
                $cfg   = $this->config->effectiveFor($path);
                $tools = $toolFor($cfg);
                foreach ($tools['extractor']->extract($path, $stmts) as $block) {
                    if ($debug) {
                        $output->writeln(sprintf('worker:   extracted block kind=%s size=%d from %s', $block->kind, $block->size, $path));
                    }
                    try {
                        $tools['normalizer']->normalize($block);
                        // Item 2.3: a class block's whole-unit identity IS its
                        // name-blanked SHAPE skeleton (the doc's same-shape-
                        // different-name law, realized on the existing fold
                        // chain per f08's groundwork note) — the regular
                        // structuralHash/ngramBag are minted over the skeleton
                        // instead of the named tree. Shape tokens ride the
                        // sidecar fields ($shapeMembers: the doc's literal
                        // member table; $shapeMethods: the skeleton-family
                        // verdict fuel). Opt-in posture: the arm is inert for
                        // every default run (the extractor never mints the
                        // kind without an explicit roster).
                        if ($block->kind === BlockExtractor::CLASS_KIND
                            && $block->ast instanceof Stmt\ClassLike
                        ) {
                            $skeleton = ShapeFingerprint::skeleton($block->canonical);
                            $block->structuralHash = $hasher->hash($skeleton);
                            $block->ngramBag = $tools['fp']->fingerprint($skeleton);
                            $block->shapeMembers = ShapeFingerprint::memberSignatures($block->ast);
                            $block->shapeMethods = ShapeFingerprint::methodHashes(
                                $block->ast,
                                $tools['normalizer'],
                                $hasher,
                            );
                        } else {
                            $block->structuralHash = $hasher->hash($block->canonical);
                            $block->ngramBag = $tools['fp']->fingerprint($block->canonical);
                        }
                        // Option-5 IR-tier preprocessing: lift the block's
                        // *original* AST (pre-canonicalisation, so library
                        // surface still informs the lifter's pattern matchers)
                        // and store the printed-token multiset on the block.
                        // A null lift result leaves $irBag null, which the
                        // Clusterer treats as "skip the IR tier for this pair".
                        if ($tools['irLifter'] !== null && $block->ast !== null) {
                            $ir = $tools['irLifter']->lift($block->ast);
                            if ($ir !== null) {
                                $block->irBag = self::tokenMultiset($tools['irPrinter']->tokens($ir));
                            }
                        }
                        // Drop the original AST now that canonicalization + all
                        // downstream consumers (hashing, fingerprinting, IR) are
                        // done.  AntiUnifier reloads via BlockAstLoader on demand.
                        // Only unload when lazyAst is enabled; otherwise keep the
                        // AST in memory for RefactorStage (which has no loader when
                        // lazyAst=false).
                        // Fix-review M-1: 'script' folds are exempt — synthetic,
                        // non-relocatable, and their AST is the only copy. This
                        // site is the DEFAULT-run unload (workers always process);
                        // ClusterStage::unloadAsts carries the matching guard for
                        // replayed/serial-sourced blocks. Item 1.2: 'window' cuts
                        // join the exemption on the identical argument — never
                        // unload what can never be reloaded. Item 2.1:
                        // 'fragment' runs join the exemption on the identical
                        // argument — the loader REFUSES relocating them
                        // (FragmentApplyRefusal), so an unloaded fragment AST
                        // would be unrecoverable; their wrapper keeps live
                        // statement refs anyway (cheap), and the kind is
                        // opt-in cost by posture.
                        if ($cfg->lazyAst
                            && $block->kind !== 'script'
                            && $block->kind !== BlockExtractor::WINDOW_KIND
                            && $block->kind !== BlockExtractor::FRAGMENT_KIND
                        ) {
                            $block->unloadAst();
                        }
                    } catch (\RuntimeException $e) {
                        if (!self::isDepthRefusal($e)) {
                            throw $e;
                        }
                        ++$depthDrops;
                        if ($debug) {
                            $output->writeln(sprintf('worker:   depth-contained block kind=%s size=%d dropped from %s', $block->kind, $block->size, $path));
                        }
                        continue;
                    }
                    ++$blockCount;
                    $fileBlocks[] = $block;
                }
                // sh-27 (php-dup-finder-shell-029): ONE FRAME PER FILE —
                // the envelope is minted BELOW (after the §5c miners and
                // the fragment decoration have finished mutating the live
                // blocks; the historic per-block rows reached the wire at
                // the same end-of-file point, so snapshot-after-decorate
                // is the byte-faithful position). See the mint block above
                // the oversized-note section.
                // Item 2.1 (§5c shared miner, the master-side half of the
                // ONE-walker contract): for every statement list the
                // extractor's single traversal collected, normalize the
                // WHOLE list once — per-block numbering is by first
                // appearance inside the block, so a list-level pass gives
                // every run in the list consistent, position-independent
                // fold keys — then hash each canonical statement
                // (Util\StmtHash, the one shared formula) and decorate the
                // fragments minted from that list with their list-relative
                // run key plus prev/next witnesses. The sequences then
                // leave the process as ONE scalar 'mined' row per file
                // (flavor stmtseq; 3.x adds flavors without a second pass,
                // never a second row type) — objects never ride the wire,
                // the SOCKETPAIR law the row-shape union documents.
                $minedLists = [];
                $idiomLists = [];
                $callLists  = [];
                foreach ($tools['extractor']->lastStatementLists() as $listEntry) {
                    $lstmts = $listEntry['stmts'];
                    if ($lstmts === []) {
                        continue; // the extractor never collects empty lists; belt for the offset arithmetic
                    }
                    $first  = $lstmts[0]->getStartLine();
                    $last   = $lstmts[count($lstmts) - 1]->getEndLine();
                    if ($first <= 0 || $last <= 0 || $last < $first) {
                        continue; // same line-guard every mint leg applies
                    }
                    try {
                        $wrapper   = new Stmt\Block(array_values($lstmts), ['startLine' => $first, 'endLine' => $last]);
                        $listBlock = new Block(
                            file: $path,
                            range: new LineRange($first, $last),
                            kind: 'stmtseq',
                            namespace: $listEntry['namespace'],
                            class: $listEntry['class'],
                            name: null,
                            ast: $wrapper,
                        );
                        $tools['normalizer']->normalize($listBlock);
                        $canonical = $listBlock->canonical;
                        if (!$canonical instanceof Stmt\Block) {
                            continue; // defensive: the wrapper shape promise
                        }
                        $seq = [];
                        foreach ($canonical->stmts as $cs) {
                            $seq[] = StmtHash::hash($cs);
                        }
                        foreach ($listEntry['fragments'] as $frag) {
                            $frag->fragmentKey  = implode('~', array_slice($seq, $frag->fragmentPos, $frag->fragmentSize));
                            $frag->fragmentPrev = $frag->fragmentPos > 0 ? (string) $seq[$frag->fragmentPos - 1] : '';
                            $nxt                = $frag->fragmentPos + $frag->fragmentSize;
                            $frag->fragmentNext = isset($seq[$nxt]) ? (string) $seq[$nxt] : '';
                        }
                        $minedLists[] = [
                            'hashes'    => $seq,
                            'firstLine' => $first,
                            'lastLine'  => $last,
                            'ownerKind' => $listEntry['ownerKind'],
                        ];
                        if ($this->idiomMining) {
                            // Same entry, same live AST, no second traversal:
                            // the lists that survived the stmtseq line-guard
                            // are exactly the ones fit to feed the census
                            // (garbage-line lists are skipped for both
                            // flavors — one guard, one truth).
                            $idiomLists[] = $listEntry;
                        }
                        if ($this->callSequence) {
                            // Item 3.5: same entry, same guard, same truth —
                            // the ordered callee capture rides the lists the
                            // stmtseq leg already validated.
                            $callLists[] = $listEntry;
                        }
                    } catch (\RuntimeException $e) {
                        if (!self::isDepthRefusal($e)) {
                            throw $e;
                        }
                        ++$depthDrops;
                        if ($debug) {
                            $output->writeln(sprintf('worker:   depth-contained statement list %d-%d dropped from %s', $first, $last, $path));
                        }
                        continue;
                    }
                }
                if ($minedLists !== []) {
                    // sh-34 (sh-34: routed from a hand-rolled native encode): these
                    // mined rows ride the WIRE voice — their exact bytes ARE
                    // their identity (the master-side censuses fold and
                    // fingerprint them, and the per-file error-row grammar
                    // above stays byte-identical because encodeWire passes
                    // the native refusal reason through unwrapped). The
                    // venue's WIRE_FLAGS compose with the caller's flag to
                    // the retired hand-roll's set byte-for-byte.
                    $fileRows[] = [
                        'type'    => 'mined',
                        'file'    => $path,
                        'flavor'  => 'stmtseq',
                        'payload' => Json::encodeWire($minedLists, JSON_UNESCAPED_SLASHES),
                    ];
                }
                if ($this->idiomMining) {
                    $idiomPayload = ($this->idiomMiner ??= new SubtreeMiner())->mineFile($idiomLists);
                    if ($idiomPayload['sites'] !== []) {
                        $fileRows[] = [
                            'type'    => 'mined',
                            'file'    => $path,
                            'flavor'  => 'idiom',
                            'payload' => Json::encodeWire($idiomPayload, JSON_UNESCAPED_SLASHES),
                        ];
                    }
                }
                if ($this->callSequence) {
                    $callPayload = ($this->callMiner ??= new CallSequenceMiner())->mineFile($callLists);
                    if ($callPayload !== []) {
                        $fileRows[] = [
                            'type'    => 'mined',
                            'file'    => $path,
                            'flavor'  => 'calls',
                            'payload' => Json::encodeWire($callPayload, JSON_UNESCAPED_SLASHES),
                        ];
                    }
                }
                if ($this->literalCensus) {
                    // Whole-file walk of the tree THIS iteration already
                    // holds ($stmts from cache or parse): item 3.3 sees
                    // class members and top-level statements the block
                    // extractor's lists deliberately skip — still the one
                    // parsed artifact, never a re-read or re-parse.
                    $literalPayload = ($this->literalMiner ??= new LiteralMiner())->mineFile($stmts);
                    if ($literalPayload !== []) {
                        $fileRows[] = [
                            'type'    => 'mined',
                            'file'    => $path,
                            'flavor'  => 'literal',
                            'payload' => Json::encodeWire($literalPayload, JSON_UNESCAPED_SLASHES),
                        ];
                    }
                }
                // sh-27 (php-dup-finder-shell-029): the cold path's frame.
                // The historic route serialized every block as its own
                // wire row, the stage re-materialized each, and the store-
                // side save re-serialized per file — churn ×2 per block.
                // The blocks of this file now leave the process inside ONE
                // scalar envelope (Framing::BLOCK_FILE_PREFIX; disk payload
                // = wire payload), minted AFTER the §5c decoration above so
                // the bytes snapshot the fully-decorated blocks — exactly
                // what the per-block rows carried at yield time. IndexStore
                // ::saveBlob persists the received bytes behind the accept
                // screen, so the graph serializes once per file, and the
                // SOCKETPAIR law tightens: the row is scalars only, the
                // objects ride inside a byte string the pool frame layer
                // never unserializes.
                // The one deviation from the cap law stays on the historic
                // road: a file whose envelope would breach the frame
                // ceiling (Framing::MAX_FRAME_BYTES minus the record head-
                // room) falls back to the per-block rows verbatim, so the
                // monster path behaves EXACTLY as before this step —
                // disclosed, not silently capped.
                if ($fileBlocks !== []) {
                    try {
                        $blob = Framing::encodeBlockFilePayload($fileBlocks);
                    } catch (\Throwable) {
                        $blob = null; // unserializable twin of the old store-side bail
                    }
                    if ($blob !== null && strlen($blob) <= self::ENVELOPE_MAX_BYTES) {
                        $fileRows[] = [
                            'type'    => Framing::ROW_BLOCK_FILE,
                            'file'    => $path,
                            'payload' => $blob,
                        ];
                    } else {
                        foreach ($fileBlocks as $block) {
                            $fileRows[] = ['type' => 'block', 'file' => $path, 'block' => $block];
                        }
                    }
                }
                // eng-07 (php-dup-finder-engine-004): depth-contained units
                // join the oversized count — the run's existing block-level
                // skip-note surface (the 'oversized' row shape and its
                // $state->oversizedBlocks consumer are untouched; no new
                // row type, no new summary key, no schema event). See the
                // per-block and per-list catches above for what feeds it.
                $oversizedDrops = $tools['extractor']->oversizedDrops() + $depthDrops;
                if ($debug) {
                    if ($blockCount === 0) {
                        $output->writeln(sprintf('worker:   no blocks extracted from %s (kind=%s, minBlockSize=%d)', $path, $cfg->allowedKinds === [] ? 'all' : implode(',', $cfg->allowedKinds), $cfg->minBlockSize));
                    } else {
                        $output->writeln(sprintf('worker:   extracted %d blocks from %s', $blockCount, $path));
                    }
                }
                if ($blockCount === 0) {
                    // 0.6 skipped-file reporting: a file that parsed cleanly
                    // but yielded no comparable blocks used to vanish from
                    // every count. The 'skipped' row shape was pre-declared
                    // in this method's contract (and in PreprocessStage's
                    // consumer) but never emitted until now. Payload is
                    // scalar-only (string path + literal 0) so it rides the
                    // SOCKETPAIR worker wire unchanged. Staged in $fileRows
                    // so the buffer-and-discard rule above still applies: a
                    // file that throws never leaks a row of any type.
                    $fileRows[] = ['type' => 'skipped', 'file' => $path, 'blocks' => 0];
                }
                if ($oversizedDrops > 0) {
                    // Item 0.6 (oversized leg): blocks the size ceiling gave
                    // up on for THIS file — unwindowable kinds, or windowing
                    // off, or windows that all fell under the minSize floor
                    // (PreprocessWorker's extractor runs with the run's
                    // `window_oversized` posture; salvaged parents emit
                    // 'window' block rows instead and are NOT counted).
                    // eng-07 adds one more counted species: blocks and
                    // statement lists contained per unit after the
                    // engine-017 depth pre-flight refused their canonical
                    // fold (a >1000-condition match arm), so the file's
                    // other blocks survive instead of the historic whole-
                    // file error-row loss.
                    // Scalar-only payload, same SOCKETPAIR law and the same
                    // buffer-and-discard staging as the 'skipped' row above.
                    $fileRows[] = ['type' => 'oversized', 'file' => $path, 'dropped' => $oversizedDrops];
                }
            } catch (\Throwable $e) {
                // Same error-row contract as the parse-error path above:
                // PreprocessStage turns this into parseErrors++ (and now
                // excludes the file from cache-save), so one poison file fails
                // softly instead of taking the whole forked run to exit 255.
                yield ['type' => 'error', 'file' => $path, 'message' => $e->getMessage()];
                continue;
            }
            foreach ($fileRows as $row) {
                yield $row;
                if ($debug && ($row['type'] === 'block' || $row['type'] === Framing::ROW_BLOCK_FILE)) {
                    // sh-27: the blockfile row is one frame for the
                    // whole file's block count — the debug census keeps
                    // counting BLOCKS and FILES, never frames.
                    $debugBlockRows += $row['type'] === Framing::ROW_BLOCK_FILE ? $blockCount : 1;
                    $debugBlockFiles[$row['file']] = true;
                }
            }
            // Trigger PHP's cyclic GC and clear per-cycle memory caches
            // every 10 files to prevent memory buildup from serialize/
            // unserialize operations in Normalizer::deepClone().
            if ($fileIdx % 10 === 0) {
                gc_collect_cycles();
                gc_mem_caches();
            }
        }
        if ($debug) {
            $output->writeln(sprintf('worker: normalized %d blocks from %d files [%s]', $debugBlockRows, count($debugBlockFiles), MemoryDebug::getMemoryUsage()));
        }

        // E-05 (php-dup-finder-once-014): the terminal plugin_notes row —
        // the ONLY wire leg that carries a child's normalization-plugin
        // skip notes to the master (Framing::ROW_PLUGIN_NOTES documents
        // the scalar-JSON shape and the Socketpair law it obeys). Before
        // this arm the worker's Normalizer contained and memoised throws
        // perfectly, the notes died with the child, and a forked run
        // degraded to exit 0 in total silence. Terminal placement is
        // the contract: it comes after every file of this batch, so a
        // child killed mid-plugin emits no row and a contained failure
        // stays contained (never a phantom note claim). A clean batch
        // (no thrower, or a thrower that never fired) yields ZERO extra
        // rows — default and golden postures are byte-identical.
        $pluginNotes = self::pluginSkipNotesFromTooling($tooling);
        if ($pluginNotes !== []) {
            yield [
                'type'    => Framing::ROW_PLUGIN_NOTES,
                // sh-34: routed through the venue's RECORD voice — Json::encode
                // forces exactly the E-05 flags below (THROW_ON_ERROR +
                // INVALID_UTF8_SUBSTITUTE added to the caller's), byte-for-byte.
                // E-05 fix round 1 (reviewer r1 §1): SUBSTITUTE, never throw,
                // on invalid UTF-8 in a plugin's message bytes — the mining
                // leg's encoder is the ONE asymmetric point that must not
                // turn the contained plugin into a run-level death (once-S69's
                // eliminated class; docs/PLUGINS.md §1 "never fatal… exit 0
                // with its notes", fork==serial agreement alike). The note
                // lands with U+FFFD replacements; the master-side ingest
                // (PreprocessStage::ingestPluginNotesRow) still contains any
                // further trouble through its roster-S23 arm. Mined-row
                // encoders stay byte-faithful (census payloads are UTF-8-
                // screened upstream, own containment grammar).
                'payload' => Json::encode($pluginNotes, JSON_UNESCAPED_SLASHES),
            ];
        }
    }
}
