<?php
declare(strict_types=1);

namespace Phpdup\Pipeline;

use Phpdup\Cli\Config;
use Phpdup\Clustering\Cluster;
use Phpdup\Extraction\Block;
use Phpdup\Index\BlockIndex;
use Phpdup\Index\SequenceIndex;
use Phpdup\Ml\MlPairClient;
use Phpdup\Reporting\Report;
use SugarCraft\Async\CancellationSource;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Mutable pipeline state shared across stages.
 *
 * Stages read inputs from prior stages here and write their outputs.
 * The TUI reads progress fields ($stage, $stageProgress, $scannedFiles, ...) to render updates.
 */
final class PipelineState
{
    public Stage $stage = Stage::Scanning;

    /** Progress within the current stage, 0.0 .. 1.0. */
    public float $stageProgress = 0.0;

    /** @var list<string> Absolute file paths discovered by ScanningStage. */
    public array $files = [];
    public int $totalFiles = 0;
    public int $scannedFiles = 0;

    /**
     * E-25 (once-058): the scanned-LINES denominator for summary
     * `total_lines` — the sum of FileScanner's per-file line census over
     * the DEDUPED survivor set, committed only when the walk completed
     * (nested/overlapping roots count each disk file once, the same
     * ledger the file counts ride). null = no committed denominator: a
     * cancelled or errored scan (the E-07 cancel path never reaches the
     * commit tail) or a producer that never ran ScanningStage at all
     * (library API, server workers, hand-built Reports) — honestly
     * untracked, never a fabricated zero. 0 is a measured empty corpus,
     * tracked-not-fabricated like every counter above.
     */
    public ?int $scannedLines = null;

    /**
     * Files changed in the git diff range (set by ScanningStage when
     * --diff-base is provided). Used by ClusterStage to compute the
     * "clone cohort" — files sharing n-gram fingerprints with these.
     * @var list<string>|null
     */
    public ?array $diffBaseFiles = null;

    /** @var list<Block> Extracted blocks after PreprocessStage. */
    public array $blocks = [];
    public ?BlockIndex $index = null;

    /**
     * Item 2.1 §5c: the ONE sequence store built from PreprocessWorker's
     * `mined` rows (statement-hash lists per executable statement list).
     * Null unless a consumer armed the miner (v1: 'fragment' in
     * allowedKinds; 3.x census legs add their own demands).
     *
     * Partial-on-warm law: cache-reused files emit no rows, so this index
     * is corpus-complete only on cold runs. Consumers that need
     * warm-completeness must add their own demand/reprocess leg — the
     * fragment suppression deliberately does NOT read this index (it
     * reads the persisted Block fields), which is what makes cold and
     * warm cluster output identical.
     */
    public ?SequenceIndex $sequenceIndex = null;
    public int $parseErrors    = 0;
    public int $reusedFiles    = 0;
    public int $processedFiles = 0;
    /**
     * Files that yielded zero blocks (0.6) — freshly parsed, and (U19)
     * warm-leg files replayed as positive-empty IndexStore snapshots. The
     * bucket stays disjoint from $reusedFiles (replay WITH blocks), so the
     * balance law scanned == reused + processed + no-blocks + parse-errors
     * holds on cold, warm and mixed runs alike — which is exactly what
     * keeps summary files_without_blocks warm/cold faithful (the
     * WarmReplayReportParityTest byte-parity surface).
     */
    public int $skippedFiles   = 0;

    /**
     * Item 0.6 (oversized leg): blocks the extractor's max_block_size
     * ceiling gave up on during THIS run's FRESH extractions — nodes
     * above the cap from which no scan window was salvaged (with
     * window_oversized off, every oversized node). Block-level count,
     * orthogonal to the file buckets: it never enters the
     * scanned = reused + processed + no-blocks + parse-errors identity.
     * Fresh-only semantics: cache-reused files never re-extract, so their
     * historical drops are not recounted. (Unlike $skippedFiles since
     * U19: the no-blocks bucket deliberately counts replayed positive-
     * empty snapshots too — the one-bucket-per-file law demands it, and
     * the drop COUNT is a block-level run-freshness figure, not a file
     * bucket.)
     */
    public int $oversizedBlocks = 0;

    /**
     * roster-S23 (owner ruling arm a): mined-row payloads the master-side
     * census ingest contained — one count per row skipped by the corrupt-data
     * catch (JsonException from the payload decode, InvalidArgumentException
     * from the row-shape/UTF-8 screens). The run continues; every skip
     * discloses a scanNotes row and one aggregate count row rides the same
     * channel. Determinism breaches (bare \LogicException from the unarmed
     * refusals and the fold-consistency pins) never reach this counter —
     * they crash loudly by design (Fail Fast law).
     */
    public int $malformedMinedRows = 0;

    /**
     * Honest scan signals (once-S37 / php-dup-finder-once-041): every note
     * FileScanner recorded for a path the scan could not use — unreadable or
     * missing roots and files, symlink-containment refusals, undecidable
     * patterns — plus one exclude-typo warning per inert user pattern. This
     * is the shared channel plan §37 books for later consumers (S41/S66/S71
     * ride it; the JSON summary fields land with the schema-1.8 carrier
     * threading). Snapshot by ScanningStage after each logical scan.
     *
     * @var list<string>
     */
    public array $scanNotes = [];

    /**
     * Files the preprocess workers could not parse, each with the REAL
     * parser message (once-S37 / php-dup-finder-once-080): the count rides
     * $parseErrors, but a count alone laundered WHICH file and WHY.
     * PreprocessStage appends one record per worker error row; --verbose
     * lists them, and the JSON summary fields ride the same carrier leg as
     * $scanNotes above.
     *
     * @var list<array{file: string, message: string}>
     */
    public array $parseFailures = [];

    /** @var list<Cluster> Final clusters after RefactorStage. */
    public array $clusters = [];

    /**
     * True iff ClusterStage loaded the whole cluster set from the
     * persistent cluster cache. Cached Cluster objects carry the line
     * ranges they had when the snapshot was written, so this flag is the
     * ONE honest signal that member positions may be stale: a fresh
     * (non-replayed) scan mints every hash and every range from the
     * current bytes of this very run, and the refactor AST loader may
     * trust strict hits without re-proving content.
     */
    public bool $clustersReplayed = false;

    /**
     * once-S70 design, surfaced at schema 1.8: the MASTER-side ML pair
     * client's connection status after ClusterStage ('off', 'idle',
     * 'reachable', 'unreachable' — see MlPairClient::connectionStatus()),
     * or null when no client was wired at all (no ml_pair_url configured,
     * or a cluster-cache replay that never scored a pair). Worker-side
     * dials inside the fork zone build their own clients and never cross
     * the scalar row wire back, so 'idle' on a parallel run honestly
     * means "the master's client never dialled", nothing more.
     */
    public ?string $mlConnectionStatus = null;

    /**
     * shell-S19 (php-dup-finder-shell-020): the MASTER-side ML pair client
     * wired for THIS run (the instance ClusterStage's Clusterer scores
     * with), written by ClusterStage::buildClusterer() onto the run's
     * state; formClusters() ends the run by deriving
     * $mlConnectionStatus from it. Null when no client was wired (no
     * ml_pair_url), and a cluster-cache replay that never reached
     * buildClusterer leaves it untouched. Previously a ClusterStage
     * instance property — per-run connection state does not belong on
     * the stage object, which can outlive (or be reused across) runs.
     */
    public ?MlPairClient $mlPairClient = null;

    /** Total candidate pairs queued for scoring (Clustering stage). */
    public int $candidatePairs = 0;
    /** Pairs scored so far (Clustering stage). */
    public int $scoredPairs = 0;
    /** @var list<array{0: string, 1: string, 2: float, 3: string}> Scored edge pairs from clustering. */
    public array $edges = [];
    /** Clusters processed by anti-unification (Refactoring stage). */
    public int $refactoredClusters = 0;

    /** Short, human-friendly description of what the active stage is doing right now. */
    public string $currentTask = '';

    public ?Report $report = null;

    /**
     * Cooperative-cancellation contract (once-S166 / UP-10). This is the
     * fleet's cancellation vocabulary — sugar-async's {@see CancellationSource}
     * — replacing the raw public bool the pipeline used to poll. Set by
     * SignalHandler when the user presses ^C during a long run; cooperative
     * stages MUST consult {@see isCancelled()} between yields and break out
     * cleanly so the pipeline can produce a partial report instead of dropping
     * out via SIGINT. cancel() is idempotent (double-press is a no-op), so the
     * second SIGINT that hard-exits 130 never races this flag into an
     * inconsistent state. Consumers may subscribe via
     * {@see $cancellation}->onCancel() for the moment of cancellation; the
     * pipeline's own poll sites keep their bool shape through isCancelled().
     */
    public CancellationSource $cancellation;

    /**
     * Bool-shaped read seam for the poll sites (stages, the pool cancel
     * probe, the CLI verdict) — the flag itself lives in the shared
     * source's token, so this can never disagree with cancel() callers.
     */
    public function isCancelled(): bool
    {
        return $this->cancellation->isCancelled();
    }

    /** Ring buffer of recent debug messages. */
    public const DEBUG_BUFFER_SIZE = 100;
    /** @var list<string> */
    public array $debugMessages = [];
    public int $debugIndex = 0;

    /** Current and peak emalloc-arena usage in bytes (updated on each stage yield). NOT OS RSS: `memory_get_usage(false)` / `memory_get_peak_usage(true)` speak PHP's allocator, not kernel-resident pages (sh-16 / MM 45). */
    public int $rssBytes = 0;
    public int $peakBytes = 0;

    /** Per-stage elapsed time tracking for TUI display. */
    public float $stageStartTime = 0.0;

    /**
     * Epoch seconds (microtime(true)) stamped by Pipeline::iter() when a
     * run first starts pumping this state; null for a state no Pipeline
     * has ever driven. ReportStage turns (runStartedAt, build instant)
     * into the Report's ScanWindow — the once-S59 metadata source that
     * lets reporters emit real run timestamps without reading the clock
     * themselves.
     */
    public ?float $runStartedAt = null;

    /**
     * Error message set by ScanningStage when git diff --diff-base fails.
     * When non-null, dispatch() in Command.php returns exit code 2.
     */
    public ?string $scanError = null;

    /** @var array<string,float> stage-name → seconds */
    public array $timings = [
        'preprocess' => 0.0,
        'cluster'    => 0.0,
        'refactor'   => 0.0,
    ];

    private ?DebugLogger $debugLogger = null;

    public function __construct(public readonly Config $config)
    {
        // One cancellation source per run: the SignalHandler sink, the
        // TUI/watch abort paths, and every stage poll share this object
        // (once-S166 / UP-10 — the sugar-async vocabulary replaces the
        // old raw bool, so onCancel subscribers can join the contract).
        $this->cancellation = new CancellationSource();
    }

    public function setDebugLogger(DebugLogger $logger): void
    {
        $this->debugLogger = $logger;
    }

    /**
     * Push a debug message to the ring buffer and optionally to the debug log file.
     */
    public function pushDebugMessage(string $message): void
    {
        $this->debugMessages[$this->debugIndex % self::DEBUG_BUFFER_SIZE] = $message;
        $this->debugIndex++;
        $this->debugLogger?->append($message);
    }

    /**
     * Sample the emalloc gauges into the state fields: current managed
     * usage (false-argument family) and peak allocated arena (true-argument
     * family). Neither number is OS RSS (sh-16).
     */
    public function sampleMemory(): void
    {
        $this->rssBytes = memory_get_usage(false);
        $this->peakBytes = memory_get_peak_usage(true);
    }

    /**
     * Emit a debug message to output and the ring buffer when verbosity is DEBUG.
     *
     * @param OutputInterface $output
     * @param string          $message
     */
    public function debug(OutputInterface $output, string $message): void
    {
        if ($output->getVerbosity() >= OutputInterface::VERBOSITY_DEBUG) {
            $output->writeln($message);
            $this->pushDebugMessage($message);
        }
    }
}
