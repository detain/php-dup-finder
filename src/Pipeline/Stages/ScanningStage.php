<?php
declare(strict_types=1);

namespace Phpdup\Pipeline\Stages;

use Phpdup\Cli\Config;
use Phpdup\Pipeline\CooperativeStageInterface;
use Phpdup\Pipeline\NullProgressListener;
use Phpdup\Pipeline\PipelineState;
use Phpdup\Pipeline\ProgressListener;
use Phpdup\Pipeline\Stage;
use Phpdup\Scanning\FileScanner;
use Phpdup\Text\LangProfiles;
use Phpdup\Util\ControlText;
use Phpdup\Util\CountPhrase;
use Phpdup\Util\Markup;
use Phpdup\Util\MemoryDebug;
use Phpdup\Util\PathCanonical;
use Symfony\Component\Console\Output\OutputInterface;

final class ScanningStage implements CooperativeStageInterface
{
    /** Yield to the runtime after every N files so the TUI can repaint. */
    private const YIELD_EVERY = 16;

    private readonly ProgressListener $listener;

    public function __construct(?ProgressListener $listener = null)
    {
        $this->listener = $listener ?? new NullProgressListener();
    }

    #[\Override]
    public function name(): Stage
    {
        return Stage::Scanning;
    }

    #[\Override]
    public function run(PipelineState $state, OutputInterface $output): void
    {
        foreach ($this->iter($state, $output) as $_) {
            // synchronous drain
        }
    }

    #[\Override]
    public function iter(PipelineState $state, OutputInterface $output): \Generator
    {
        $config = $state->config;

        // shell-S23 (php-dup-finder-shell-003 + shell-040): the --diff-base
        // git probe now runs FIRST — before any file discovery — through a
        // shell-less argv invocation, per configured root, with stderr kept
        // out of the filename list. A git failure sets $state->scanError
        // and aborts the stage here with $state->files still empty; the CLI
        // driver (Command::dispatch) abandons the pipeline generator when
        // scanError appears, so extraction never starts and the run ends
        // at the exit-2 render (same exit code as before, early timing).
        //
        // argv-safety: the array form of proc_open() hands argv straight to
        // execvp, and `--end-of-options` pins everything after it in rev
        // position — a hostile `--output=/tmp/x` value then arrives at the
        // revision parser as `--output=/tmp/x..HEAD`, which git refuses
        // with "bad revision" (exit 128, nothing written to disk). The old
        // escapeshellarg() framing was worthless: one single-quoted token
        // is still one argv entry, and git parses a leading-`-` token as an
        // option, silently absorbing the appended `..HEAD` into its value.
        // once-S68 (once-139): the stage no longer frames this argv itself —
        // the probe IS FileScanner::resolveDiffCohort's, every guarantee
        // above (and the quotePath/toplevel/unmatched hardening with it)
        // arriving through the one shared named-root implementation.
        $diffBaseFiles = null;
        if ($config->diffBase !== null) {
            $diffBaseFiles = $this->collectDiffBaseFiles($state, $config);
            if ($state->scanError !== null) {
                return;
            }
        }

        // once-S28 (php-dup-finder-once-032): the exclude/exclude_reset of
        // discovered per-directory `.phpdup.json` files are now applied at
        // scan time, not just at knob time. The layers ride into FileScanner
        // as a subtree-scoped overlay (dir-anchored globs, append/reset
        // chain — see the class docblock there), so a nested config's
        // excluded subtree never enters the scan census below, and a
        // resetting subtree re-roots. Configs without either key produce no
        // layer and cannot change the walk.
        $scanner = new FileScanner(
            $config->exclude,
            perDirExcludes: self::excludeLayers($config),
            honorGitignore: $config->honorGitignore,
            // Item 7.1: the token tier's second gate, armed only by an
            // explicit 'text' kind selection — an unarmed run passes []
            // and the walk is the historical one, byte for byte.
            textExtensions: $config->tokenTierArmed() ? LangProfiles::extensions() : [],
            // shell-S45 (FUZZ-out[scanner-admission]): the admission
            // ceiling rides the root Config only — the key is refused
            // per-directory, so no subtree layer can widen (or poison) the
            // size gate that governs its own discovery. A file above the
            // cap is stat-refused here, before its bytes ever reach
            // AstParser/TokenCache territory.
            maxFileBytes: $config->maxFileSize,
        );

        // once-S37 (php-dup-finder-once-041): arm the exclude-typo census
        // with the globs the USER owns (see userExcludeGlobs) — a misspelled
        // exclude used to hide its own failure forever: the paths it should
        // have caught stayed in the scan and nothing said a word. The scan
        // walk witnesses which watched patterns matched real paths; drained
        // into $state->scanNotes after the walk below.
        $scanner->watchExcludePatterns(self::userExcludeGlobs($config));

        // once-S87 (php-dup-finder-once-109 DET-04): `analyze src src`
        // walked the same disk path twice — every block extracted twice,
        // the per-file index layer accumulated duplicate rows, and the
        // refactor stage crashed relocating the second twin. Roots that
        // name one disk location (identical spelling, trailing slash, or
        // two spellings through a symlink) collapse to their first
        // appearance here, before any file is discovered. Distinct roots
        // that merely OVERLAP (a nested `corp corp/Clustering` pair) are
        // not collapsed: per S28 each root binds its own per-directory
        // exclude layer, so the nested root legitimately re-scans under
        // rules its ancestor frame may have pruned — their shared files
        // are deduped by disk identity after the walk instead.
        $rootSpellings = [];
        foreach ($config->paths as $root) {
            $rootSpellings[PathCanonical::diskKey($root)][] = $root;
        }
        $scanRoots = [];
        $collapsedRoots = 0;
        foreach ($rootSpellings as $spellings) {
            $collapsedRoots += count($spellings) - 1;
            // Deterministic representative: the lexicographically-smallest
            // spelling of the disk location, so shuffled argument orders
            // (`src ./src` vs `./src src`) scan identical bytes. Group
            // order follows first appearance; scan order cannot move any
            // output byte anyway — the file list is sorted and file
            // representatives re-chosen post-sort below.
            sort($spellings);
            $scanRoots[] = $spellings[0];
        }

        // Overlap census for the warning line: unordered root pairs where
        // one folded literal is a path-prefix of the other (equal keys
        // cannot survive the collapse above). n is the configured-path
        // count — a handful — so the quadratic scan is free.
        $foldedRoots = [];
        foreach ($scanRoots as $root) {
            $foldedRoots[] = rtrim(PathCanonical::fold($root), '/');
        }
        $overlappingPairs = 0;
        for ($i = 0, $n = count($foldedRoots); $i < $n; $i++) {
            for ($j = $i + 1; $j < $n; $j++) {
                if ($foldedRoots[$i] === $foldedRoots[$j]) {
                    continue;
                }
                [$shorter, $longer] = strlen($foldedRoots[$i]) < strlen($foldedRoots[$j])
                    ? [$foldedRoots[$i], $foldedRoots[$j]]
                    : [$foldedRoots[$j], $foldedRoots[$i]];
                if (str_starts_with($longer . '/', $shorter . '/')) {
                    $overlappingPairs++;
                }
            }
        }

        $files = [];
        $sinceYield = 0;
        $state->stageStartTime = microtime(true);
        foreach ($scanRoots as $root) {
            foreach ($scanner->scan($root) as $path) {
                $files[] = $path;
                $state->totalFiles++;
                if ($output->getVerbosity() >= OutputInterface::VERBOSITY_DEBUG && $state->totalFiles % 100 === 0) {
                    // shell-S34 (php-dup-finder-shell-025): $path is raw
                    // filesystem bytes — markup escape it before it enters
                    // a writeln line, so `<info>`-shaped names arrive as
                    // literal text instead of steering the formatter (the
                    // OutputInterface::escape convention this step makes
                    // law for path bytes).
                    // shell-S10 (php-dup-finder-shell-045): the formatter
                    // arm only binds `<`/`>` — a crafted ESC ]0;…BEL name
                    // sailed through it as a live OSC title-hijack. The
                    // display sweep runs INSIDE the escape (composition
                    // order adjudicated on ControlText::displayable()).
                    $msg = sprintf('scanning: discovered file %s [%s]', Markup::escape(ControlText::displayable($path)), MemoryDebug::getMemoryUsage());
                    $output->writeln($msg);
                    $state->pushDebugMessage($msg);
                }
                if (++$sinceYield >= self::YIELD_EVERY) {
                    $sinceYield = 0;
                    // E-07 (php-dup-finder-once-026): the soft-cancel
                    // contract (CooperativeStageInterface docblock,
                    // PipelineState::isCancelled — "MUST consult between
                    // yields") is now polled HERE. ScanningStage was the
                    // only cooperative stage with zero poll sites, so a
                    // first-press cancel waited out EVERY remaining root
                    // and the sort/dedupe tail before Pipeline's
                    // between-stage checkpoint noticed it. Break out of
                    // both loops at the interval boundary (RefactorStage's
                    // arm idiom: reset, poll, break) — worst-case lag one
                    // YIELD_EVERY batch, and the walk stops mid-root.
                    if ($state->isCancelled()) {
                        break 2;
                    }
                    $state->sampleMemory();
                    $state->debug($output, sprintf('scanning: %s scanned so far [%s]', CountPhrase::files($state->totalFiles), MemoryDebug::getMemoryUsage()));
                    // Update scannedFiles only at yield intervals so the TUI
                    // sees real progress (not 100 % after every single file).
                    $state->scannedFiles = $state->totalFiles;
                    $this->listener->onFileScanned($state->scannedFiles, $state->totalFiles);
                    yield Stage::Scanning;
                }
            }
        }
        // E-07 (php-dup-finder-once-026): re-check before the tail. The
        // walk can finish all roots with the flag set only armed between
        // the last yield-boundary and the loop end (no further boundary
        // to notice it); either way a cancelled run must not pay for
        // sorting/deduping a list the abandoned pipeline never consumes
        // (Pipeline.php skips every stage but Reporting once cancelled),
        // and the early return matches the sibling idiom (RefactorStage/
        // ClusterStage bail before their phase tails). The stage's
        // summary lines stay the completion path's — an aborted scan
        // says nothing, exactly like an aborted refactor.
        if ($state->isCancelled()) {
            return;
        }
        sort($files);

        // once-S87 (php-dup-finder-once-109 DET-04): the walk can still
        // hand the same disk file to the pipeline twice when two
        // DISTINCT roots legitimately overlap (the nested `corp
        // corp/Clustering` shape, kept both scans for their per-directory
        // layers). After sort() the survivors are chosen by disk
        // identity: the lexicographically-smallest literal representative
        // wins, so the surviving spelling never depends on root order —
        // reordered root spellings yield byte-identical file lists,
        // extraction input, and therefore byte-identical downstream
        // reports (the DET-07 determinism property, pinned in
        // AstSerializerTest).
        $seenFileKeys = [];
        $uniqueFiles = [];
        $duplicateFiles = 0;
        foreach ($files as $path) {
            $fileKey = PathCanonical::diskKey($path);
            if (isset($seenFileKeys[$fileKey])) {
                $duplicateFiles++;
                continue;
            }
            $seenFileKeys[$fileKey] = true;
            $uniqueFiles[] = $path;
        }
        $files = $uniqueFiles;

        $state->files = $files;
        $state->totalFiles = count($files);
        $state->scannedFiles = count($files);
        // E-25 (once-058): the scanned-lines denominator commits in the
        // same ledger as the file counts, summed over the SAME deduped
        // survivors (overlap counted once). The walk-through-to-the-tail
        // condition is the truthfulness gate: the E-07 cancel paths above
        // return before this line, so an abandoned scan leaves
        // $state->scannedLines null — summary.total_lines reports the
        // honest absence instead of a partial-scan figure presented as a
        // denominator. Paths whose census read failed contribute 0 and
        // are disclosed through the scanner's own skipNotes channel
        // (drained into scan_notes below).
        $lineDenominator = 0;
        foreach ($files as $path) {
            $lineDenominator += $scanner->linesFor($path) ?? 0;
        }
        $state->scannedLines = $lineDenominator;

        // When --diff-base is set, hand ClusterStage the changed-file list
        // so it can expand the processing scope to the clone cohort (all
        // files sharing n-gram fingerprints with the changed files). The
        // probe itself ran before discovery above; only the reporting of
        // its (already collected) result happens here, in the original
        // position so happy-path output order is unchanged.
        if ($diffBaseFiles !== null) {
            $state->diffBaseFiles = $diffBaseFiles;
            // shell-S34 (php-dup-finder-shell-025): the ref is a raw argv
            // value — SEC's repro fed it `<error>`-shaped bytes and the
            // formatter swallowed them mid-line. Escape at the echo.
            // shell-S10 (php-dup-finder-shell-045): the same argv byte
            // stream can carry control/Cf bytes too — display sweep
            // inside the escape at both ref interpolations.
            $output->writeln(sprintf(
                "<info>phpdup</info> diff-base %s: %d changed file(s) from git diff --name-only %s..HEAD",
                Markup::escape(ControlText::displayable($config->diffBase)),
                count($diffBaseFiles),
                Markup::escape(ControlText::displayable($config->diffBase)),
            ));
        }

        // once-S87: the dedupe census, warned ONLY when it actually
        // collapsed something — a clean single-root (or disjoint-roots)
        // run never emits these lines, so ScanningStageTest's output
        // order pins (diff-base line immediately above the summary) hold
        // untouched. Kept below the diff-base report so the summary
        // line stays the stage's final word.
        if ($collapsedRoots > 0) {
            $output->writeln(sprintf(
                "<comment>phpdup</comment> %d duplicate root path(s) collapsed: %d configured → %d distinct disk path(s) scanned",
                $collapsedRoots, count($config->paths), count($scanRoots)
            ));
        }
        if ($overlappingPairs > 0) {
            $output->writeln(sprintf(
                "<comment>phpdup</comment> %d overlapping root pair(s) kept both scans (per-directory exclude layers bind per root); shared files counted once",
                $overlappingPairs
            ));
        }
        if ($duplicateFiles > 0) {
            $output->writeln(sprintf(
                "<comment>phpdup</comment> %d duplicate file path(s) collapsed by disk identity",
                $duplicateFiles
            ));
        }

        // once-S37 (php-dup-finder-once-041): drain the honest-scan channel.
        // skipNotes() had zero consumers program-wide; every note this class
        // mints now rides $state->scanNotes for the report layer, and the
        // census line names the totals at DEFAULT verbosity where the plan
        // promises visibility (the per-path detail already went out one
        // 'phpdup: warning:' stderr note each). Conditional-only, S87
        // posture: a clean run emits nothing here, and the final summary
        // line below stays the stage's last word (the output-order pins
        // hold byte-exact for every pre-existing fixture).
        $inertNotes = $scanner->inertWatchPatterns();
        // once-S68 (shell-005): the diff probe's drop-notes (minted before
        // discovery, so they lead the channel chronologically) merge into
        // the same honest-scan census the walk writes — a shared fact (a
        // missing root is seen by both legs) is stated once, and every
        // dropped cohort line makes the pathSkips count honest instead of
        // silent. A clean run merges nothing: the pre-existing notes shape
        // is byte-identical.
        $state->scanNotes = array_values(array_unique(
            [...$state->scanNotes, ...$scanner->skipNotes()],
            SORT_REGULAR,
        ));
        if ($state->scanNotes !== []) {
            $pathSkips = count($state->scanNotes) - count($inertNotes);
            $parts = [];
            if ($pathSkips > 0) {
                $parts[] = sprintf('%d path(s) skipped (unreadable, missing, or symlink containment)', $pathSkips);
            }
            if ($inertNotes !== []) {
                $parts[] = sprintf('%d exclude pattern(s) matched no path — see warnings above', count($inertNotes));
            }
            $output->writeln('<comment>phpdup</comment> ' . implode(' · ', $parts));
        }

        // Cover any remaining files that didn't fill a full yield-interval
        // batch (the listener was only called at yield boundaries above).
        $this->listener->onFileScanned($state->scannedFiles, $state->totalFiles);

        $output->writeln(sprintf(
            // once-S21b: the files-side rides the CountPhrase seam; the
            // path(s) side stays as-is (out-of-lock green literals).
            "<info>phpdup</info> scanning %d path(s) → %s",
            count($scanRoots), CountPhrase::files(count($files))
        ));
    }

    /**
     * The per-directory exclude overlay ScanningStage feeds FileScanner
     * (once-S28): only discovered configs carrying `exclude` and/or
     * `exclude_reset` become layers; the values arrive already validated
     * (non-empty-string list / boolean) by ConfigLoader. Configs that tune
     * other keys stay out, so the walk's fast path is untouched for them.
     *
     * @return array<string, array{exclude: list<string>, reset: bool}>
     */
    private static function excludeLayers(Config $config): array
    {
        $layers = [];
        foreach ($config->perDirectoryOverrides as $dir => $dict) {
            $hasList = array_key_exists('exclude', $dict);
            $hasReset = array_key_exists('exclude_reset', $dict);
            if (!$hasList && !$hasReset) {
                continue;
            }
            $layers[(string) $dir] = [
                'exclude' => $hasList ? array_values(array_map('strval', (array) $dict['exclude'])) : [],
                'reset' => $hasReset && (bool) $dict['exclude_reset'],
            ];
        }
        return $layers;
    }

    /**
     * The exclude globs the USER owns (once-S37): the merged root list minus
     * the stock defaults every run ships. The remainder spans the
     * config-file layer, the framework-profile layer and the CLI override
     * dict alike — ConfigLoader::load merges all three on top of
     * Config::defaults, so the subtraction leaves only user-intent globs,
     * and an `exclude_reset` run is by definition all-user. Profile globs
     * are counted as user globs; the note wording stays true either way
     * ('matched no path in this scan' is exactly what a tuned profile rule
     * does on a tree with nothing to tune, and the scan census is the honest
     * place to say it). Per-directory `.phpdup.json` layers are NOT
     * censused: subtree configs answer to their own owners (once-S28
     * layering keeps that story separate).
     *
     * @return list<string>
     */
    private static function userExcludeGlobs(Config $config): array
    {
        return array_values(array_diff($config->exclude, Config::defaults($config->paths)->exclude));
    }

    /**
     * Resolve the `--diff-base` cohort for the programmatic legs (serve/TUI
     * drive the stage directly; the CLI admission already resolved its own
     * and nulls diff_base before dispatch — once-S34). once-S68 (once-139):
     * this leg IS {@see FileScanner::resolveDiffCohort} now — the single
     * hardened named-root implementation riding the single git transport
     * (once-S16). The bespoke join it replaces ran its own argv without
     * `-c core.quotePath=false` and mapped repo-relative git paths under
     * the scan root instead of the repo toplevel, so a non-ASCII changed
     * path came back octal-quoted and a path under a subdir/file root
     * joined to nothing: both vanished from the cohort WITHOUT A WORD
     * (shell-005's silent under-count). QuotePath, the toplevel mapping
     * (renames included — git's `--name-only` rename view answers with the
     * destination path, which the shared toplevel mapping lands on disk)
     * and the unmatched census all arrive via sharing, never a second
     * hand-rolled argv (f37 precedent law: one transport implementation).
     *
     * Honesty legs, each surfaced never guessed at:
     *  • a git failure on ANY root aborts the stage: git's real stderr
     *    (never merged into the filename list) rides $state->scanError in
     *    the shared refusal wording ('--diff-base git diff failed in'),
     *    and the stage stops before discovery;
     *  • every line the probe could not place on disk (changed in range
     *    but deleted/renamed away under a named root, or a named root
     *    that no longer exists) is minted into $state->scanNotes — the honest
     *    drop census merged with the walk's notes after discovery, so a
     *    dropped line never silently shrinks the count.
     *
     * @return list<string> cohort realpaths
     */
    private function collectDiffBaseFiles(PipelineState $state, Config $config): array
    {
        $cohort = FileScanner::resolveDiffCohort($config->paths, (string) $config->diffBase);
        if ($cohort['error'] !== null) {
            $state->scanError = $cohort['error'];
            return [];
        }

        $namedRoots = CountPhrase::noun(count($config->paths), 'root');
        foreach ($cohort['unmatched'] as $dropped) {
            // resolveDiffCohort speaks two unmatched dialects: a missing
            // scan root (already phrased as a skip-note, and the walk
            // states the same fact — deduped at the merge below) and a
            // git-relative path that changed in range but is gone now.
            $state->scanNotes[] = str_starts_with($dropped, 'scan root ')
                ? $dropped
                : '--diff-base path ' . $dropped . ' changed in ' . (string) $config->diffBase
                    . '..HEAD but is no longer on disk under the named ' . $namedRoots . ' (deleted or renamed away); excluded from the cohort';
        }

        return $cohort['paths'];
    }
}
