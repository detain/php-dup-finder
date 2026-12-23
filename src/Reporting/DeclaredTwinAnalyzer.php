<?php
declare(strict_types=1);

namespace Phpdup\Reporting;

use Phpdup\Architecture\Finding;
use Phpdup\Clustering\Cluster;
use Phpdup\Extraction\Block;
use Phpdup\Index\BlockIndex;
use Phpdup\Similarity\JaccardSimilarity;
use Phpdup\Util\Num;

/**
 * Item 4.3 — the declared-twin checker ([f11]§4.3-design).
 *
 * The repo carries intent declarations in doc-comments. A claim is one
 * of the vocabulary keywords below followed, ON THE SAME LINE, by a
 * path (a `*.php` mention) or a class/method/function reference — the
 * reference is REQUIRED (improve_logic.md:289-292), so prose that
 * merely contains a word declares no twin. Vocabulary:
 *
 *   mirror / mirrored / mirrors
 *   twin / twins
 *   ported from
 *   keep in sync (with)
 *   copy of / copied from
 *   byte-identical (to)
 *   clone of
 *
 * Intent without verification is drift waiting to happen — this
 * analyzer measures each claim against the retained content and reports
 * the gap, INCLUDING false claims (pairs that drifted apart after the
 * comment was written).
 *
 * The [f11]§4.3-trap: a file-header comment attaches to the file's
 * FIRST statement — never an extracted Block — so the scan must read
 * comments off the whole file, not off Block ranges. output-S34
 * (php-dup-finder-output-017) moved that read to the token level: PHP's
 * own tokenizer hands over the comment stream directly, so a report run
 * deserializes no cached trees and re-parses nothing, with or without a
 * disk cache — one lex pass per corpus file, and claims are strictly
 * comment-sourced (a string literal that spells a claim declares
 * nothing).
 *
 * output-S11 (php-dup-finder-output-006) gates that lex on vocabulary:
 * the raw file text is first searched with the stem-only {@see
 * self::CLAIM_PRE_GATE} regex — the same PCRE2 /iu folding engine the
 * claim regex runs on — for the harvest stems; a file that names no
 * claim word anywhere never reaches token_get_all (one exception, in the
 * FP direction: a malformed-UTF-8 file whose gate aborts fails open —
 * see {@see self::mightCarryVocabulary()}). The read rides the per-run SourceTextStore
 * when the stage wires one — single-read law shared with every other
 * report surface, confinement and skip-note posture included — while
 * library callers without a store keep the legacy direct read, itself
 * stamp-memoized per claim source since output-033 (a re-run over
 * unchanged bytes costs one stat, never a re-read). Claims
 * harvested from a file are memoized across runs keyed by the content
 * hash of the exact text lexed, so a watch/serve re-run over unchanged
 * files adds zero reads and zero lexes; the hash is self-validating (a
 * byte change re-hashes and re-lexes), so no run-boundary reset is needed
 * (store-less posture: the stamp gate precedes the hash check with the
 * same mtime/size revalidation law {@see SourceTextStore} runs on).
 *
 * Measurement rides the RETAINED ngram bags (no per-pair reload):
 * the claimant file's blocks against the referenced file's blocks,
 * pairwise Jaccard, best score wins. structuralHash equality is an
 * exact 1.0 hold. Below the run's similarity threshold the claim has
 * DRIFTED; an unresolvable reference is reported 'unresolved', never
 * silently dropped.
 *
 * Reference resolution shares two maps built ONCE per run
 * (php-dup-finder-output-028): lowercase-path-basename => files for the
 * path branch, and lowercased symbol => files (file basenames plus
 * retained block names/classes) for the symbol branch. Claims stay rare
 * without costing O(corpus) each.
 *
 * Drifted claimants that are themselves clustered receive a
 * `declared-twin-drift` warning Finding (renders through the existing
 * architectural-findings surface in CLI/TUI/JSON). The full
 * claim-vs-reality table lands on Report::$declaredTwins (JSON:
 * top-level `declared_twins`, schema 1.3).
 *
 * The ignore-directive `@phpdup-ignore` plus id (plus optional reason)
 * is harvested in the same comment pass (item 4.4's registry input).
 * Applying them needs
 * Config/Command surfaces this lane must not touch — the harvest is
 * reported (`verdict: harvested`) and application is banked in HANDOFF.
 */
final class DeclaredTwinAnalyzer
{
    /**
     * Keyword + REQUIRED reference on the same line. Capture 1 is the
     * keyword phrase, capture 2 the reference (path | namespaced class |
     * Class::method | function()).
     */
    private const CLAIM_PATTERN = '~\b(mirror(?:ed|s|ing)?|twin(?:s|ed)?|ported\s+from|keep(?:s|ing)?\s+in\s+sync(?:\s+with)?|copy\s+of|copied\s+from|byte[\s-]identical(?:\s+to)?|clone\s+of)\b[^\n]{0,80}?((?:[A-Za-z0-9_.\-/\\\\]+\.php)|(?:\\\\?[A-Za-z][A-Za-z0-9_]*(?:\\\\[A-Za-z0-9_]+)+|[A-Za-z][A-Za-z0-9_]*::[A-Za-z0-9_]+|[a-zA-Z_][a-zA-Z0-9_]*\(\)))~iu';

    /** `@phpdup-ignore <finding-id-or-*> [reason]` — harvested for 4.4. */
    private const IGNORE_PATTERN = '/@phpdup-ignore\s+(\S+)(.*)/u';

    /**
     * Pre-gate vocabulary (output-S11): one caseless stem alternative per
     * CLAIM_PATTERN keyword phrase plus the ignore directive, each stem the
     * literal head substring shared by every inflection the regex admits —
     * mirror{ed,s,ing} -> 'mirror', twin{s,ed} -> 'twin', the keep/keeps/
     * keeping-in-sync family -> 'keep', both byte-identical spellings
     * (hyphen or space) -> 'byte', and so on. It is ONE regex riding the
     * same PCRE2 /iu folding engine as CLAIM_PATTERN, so every match the
     * claim regex can produce has its stem matched by this gate on the
     * same bytes — the gate is a superset by construction, and text no
     * stem fires on is a guaranteed zero-claim file whose lex can be
     * skipped without dropping a row. Update this list whenever
     * CLAIM_PATTERN grows a keyword whose stem is not already covered
     * (one place, one law).
     */
    private const CLAIM_PRE_GATE = '~mirror|twin|ported|keep|copy|copied|byte|clone|@phpdup-ignore~iu';

    /**
     * Content-hash memo (output-S11): path => the hash of the exact text
     * last lexed plus the claims it minted. Self-validating across runs —
     * changed bytes re-hash and re-lex, unchanged bytes replay from the
     * memo — which is why this static survives the fresh-analyzer-per-run()
     * lifecycle (the Watch/Server memo must live outside the instance)
     * without needing a ClusterScope::beginRun() style reset window.
     * A file that later loses all vocabulary returns through the
     * pre-gate without overwriting its entry: the retained claims stay
     * unreachable while the gate is shut and self-heal on the next
     * vocabulary-bearing edit.
     *
     * @var array<string, array{hash: string, claims: list<array{file: string, kind: string, keyword: string, reference: string, line: int, comment: string, finding_id: string|null}>}>
     */
    private static array $claimMemo = [];

    /**
     * Test seam (output-S11): total token_get_all passes performed by any
     * analyzer in this process. The no-vocabulary pin asserts this never
     * moves for a word-free corpus; the memo pin asserts a re-run over
     * unchanged text adds nothing to it.
     */
    private static int $lexPasses = 0;

    public static function lexPasses(): int
    {
        return self::$lexPasses;
    }

    /**
     * Store-less claim-source memo (output-033): path => the whole text
     * of the last claim-bearing direct read plus the stat stamp taken
     * BEFORE that read. Written only for files the claims memo already
     * carries — a stamped text accompanies a claim roster, never the
     * corpus — so retention rides the (rare) claim-bearing set and the
     * word-free majority keeps the historic read. A re-run whose stat
     * still matches serves the memo: one stat, zero reads, zero lexes.
     * Revalidation mirrors {@see SourceTextStore}'s law exactly (stamp
     * taken before the read, so a post-read change forces a re-read on
     * the next lookup; a vanished file fails the stat and can never be
     * served stale bytes).
     *
     * @var array<string, array{stamp: array{mtime: int, size: int}, text: string}>
     */
    private static array $textMemo = [];

    /**
     * Test seam (output-033): total store-less direct reads performed by
     * any analyzer in this process. The memo pins assert two claims in
     * one source still mint exactly one read per run warm-up, and that a
     * re-run over unchanged bytes adds nothing to it.
     */
    private static int $directReads = 0;

    public static function directReads(): int
    {
        return self::$directReads;
    }

    public function __construct(
        private readonly BlockIndex $index,
        private readonly float $similarityThreshold = 0.8,
        private readonly ?SourceTextStore $store = null,
    ) {
    }

    /**
     * Claim-vs-reality rows, sorted by (file, line) so the table is
     * byte-stable across scan orders.
     *
     * @param list<Cluster> $clusters
     * @return list<array<string, mixed>>
     */
    public function analyze(array $clusters): array
    {
        $fileBlocks = [];
        foreach ($this->index->all() as $block) {
            $fileBlocks[$block->file][] = $block;
        }
        ksort($fileBlocks);
        $files = array_keys($fileBlocks);

        // output-028: the two resolution indexes ride the same single
        // pass over the corpus that groups the blocks by file — built
        // once, consulted per claim.
        $pathIndex = [];
        $symbolIndex = [];
        foreach ($files as $file) {
            $pathIndex[basename(strtr($file, '\\', '/'))][$file] = true;
            $symbolIndex[strtolower(basename($file, '.php'))][$file] = true;
        }
        foreach ($fileBlocks as $blocks) {
            foreach ($blocks as $block) {
                if ($block->name !== null) {
                    $symbolIndex[strtolower($block->name)][$block->file] = true;
                }
                if ($block->class !== null) {
                    $symbolIndex[strtolower($block->class)][$block->file] = true;
                }
            }
        }

        $fileCluster = $this->fileClusterMap($clusters);

        $rows = [];
        foreach ($files as $file) {
            foreach ($this->harvestClaims($file) as $claim) {
                $rows[] = $this->evaluate($claim, $fileBlocks, $fileCluster, $pathIndex, $symbolIndex);
            }
        }

        usort($rows, static fn (array $a, array $b): int => [$a['file'], $a['line']] <=> [$b['file'], $b['line']]);
        return $rows;
    }

    /**
     * Surface drift where reviewers will see it: every drifted row whose
     * claimant file is clustered appends a warning Finding to that
     * cluster (after the analyzer loop has assigned the other findings).
     *
     * @param list<Cluster>                 $clusters
     * @param list<array<string, mixed>>    $rows
     */
    public function annotateClusters(array $clusters, array $rows): void
    {
        $byId = [];
        foreach ($clusters as $cluster) {
            $byId[$cluster->id] = $cluster;
        }

        $seen = [];
        foreach ($rows as $row) {
            if ($row['verdict'] !== 'drifted' || !is_string($row['cluster_id'])) {
                continue;
            }
            $dedupeKey = $row['cluster_id'] . '|' . ($row['target_file'] ?? '');
            if (isset($seen[$dedupeKey])) {
                continue;
            }
            $seen[$dedupeKey] = true;

            $cluster = $byId[$row['cluster_id']] ?? null;
            if ($cluster === null) {
                continue;
            }
            $cluster->architecturalFindings[] = new Finding(
                analyzer: 'DeclaredTwinAnalyzer',
                code: 'declared-twin-drift',
                message: sprintf(
                    'doc-comment twin claim "%s" (line %d) drifted: best measured Jaccard %s against %s is below the %.2f threshold',
                    (string) $row['reference'],
                    (int) $row['line'],
                    (is_int($row['similarity']) || is_float($row['similarity']))
                        // Num::json collapses whole values to int at mint —
                        // accept both so a whole measured similarity still
                        // renders its number instead of 'n/a'.
                        ? number_format((float) $row['similarity'], 4) : 'n/a',
                    (string) ($row['target_file'] ?? 'the referenced file'),
                    $this->similarityThreshold,
                ),
                severity: Finding::SEVERITY_WARNING,
                suggestion: 're-sync the twin, or update/remove the doc-comment claim if the divergence is intentional',
            );
        }
    }

    /**
     * @param list<Cluster> $clusters
     * @return array<string, string> claimant file => first cluster id
     */
    private function fileClusterMap(array $clusters): array
    {
        $map = [];
        foreach ($clusters as $cluster) {
            foreach ($cluster->members as $block) {
                if (!isset($map[$block->file])) {
                    $map[$block->file] = $cluster->id;
                }
            }
        }
        return $map;
    }

    /**
     * Token-level comment harvest (php-dup-finder-output-017): the
     * analyzer reads every comment the tokenizer yields — file headers,
     * declarations, and body comments alike — never a statement tree.
     * Multi-line comments keep occurrence-aware line numbering
     * (output-055): the row line is the comment's start line plus the
     * newlines before the match's byte offset inside it.
     *
     * output-S11 wraps that pass in three cheap doors: the text arrives
     * through {@see self::sourceText()} (the run's shared store when one
     * is wired, stamp-memoized legacy read otherwise — output-033), the
     * {@see self::mightCarryVocabulary()} pre-gate skips
     * the lex entirely for word-free files, and the content-hash memo
     * replays a re-run's claims without re-reading or re-lexing.
     *
     * @return list<array{file: string, kind: string, keyword: string, reference: string, line: int, comment: string, finding_id: string|null}>
     */
    private function harvestClaims(string $file): array
    {
        $code = $this->sourceText($file);
        if ($code === null || !self::mightCarryVocabulary($code)) {
            // no text, or no claim word anywhere in it — nothing to lex
            return [];
        }

        $hash = md5($code);
        $memo = self::$claimMemo[$file] ?? null;
        if ($memo !== null && $memo['hash'] === $hash) {
            return $memo['claims'];
        }

        $claims = [];
        foreach ($this->commentTokens($code) as [$line0, $text]) {
            if (preg_match_all(self::IGNORE_PATTERN, $text, $ignores, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
                foreach ($ignores as $match) {
                    // Occurrence-aware, mirroring the claim branch below
                    // (output-055): strpos() always reports the FIRST
                    // occurrence, so duplicate directive lines inside
                    // one comment all minted rows at the first line.
                    $claims[] = [
                        'file' => $file,
                        'kind' => 'directive',
                        'keyword' => '@phpdup-ignore',
                        'reference' => trim($match[2][0]),
                        'line' => $line0 + substr_count(substr($text, 0, (int) $match[0][1]), "\n"),
                        'comment' => $this->firstLine($text),
                        'finding_id' => $match[1][0],
                    ];
                }
            }

            if (preg_match_all(self::CLAIM_PATTERN, $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
                foreach ($matches as $match) {
                    $claims[] = [
                        'file' => $file,
                        'kind' => 'claim',
                        'keyword' => strtolower(preg_replace('/\s+/u', ' ', $match[1][0]) ?? $match[1][0]),
                        'reference' => $match[2][0],
                        'line' => $line0 + substr_count(substr($text, 0, (int) $match[2][1]), "\n"),
                        'comment' => $this->firstLine($text),
                        'finding_id' => null,
                    ];
                }
            }
        }
        self::$claimMemo[$file] = ['hash' => $hash, 'claims' => $claims];
        return $claims;
    }

    /**
     * The file's whole text. With a store wired (the stage path) the read
     * rides the per-run SourceTextStore — single read across all report
     * surfaces, mtime/size revalidation and root confinement included;
     * the store's null (vanished, unreadable, refused) is the same honest
     * claim-free answer the legacy guard gave. Without one (library
     * callers) the historic direct read stands — memoized per file since
     * output-033: a claim source the process already carries replays from
     * the stamp memo while its stat is unchanged, so watch/serve re-runs
     * cost one stat, never a re-read of the same bytes.
     */
    private function sourceText(string $file): ?string
    {
        if ($this->store !== null) {
            $lines = $this->store->lines($file);
            return $lines === null ? null : implode("\n", $lines);
        }

        // The stamp is taken before any decision, and only for files the
        // claims memo already carries (bounded retention, see $textMemo).
        $stamp = isset(self::$claimMemo[$file]) ? self::stampOf($file) : null;
        $held = $stamp === null ? null : (self::$textMemo[$file] ?? null);
        if ($held !== null && $held['stamp'] === $stamp) {
            return $held['text'];
        }

        if (!is_file($file) || !is_readable($file)) {
            unset(self::$textMemo[$file]);
            return null; // vanished/raced file — the pipeline already reports it
        }
        self::$directReads++;
        $code = @file_get_contents($file);
        if ($code === false) {
            unset(self::$textMemo[$file]);
            return null;
        }
        if ($stamp !== null) {
            self::$textMemo[$file] = ['stamp' => $stamp, 'text' => $code];
        }
        return $code;
    }

    /**
     * The revalidation stamp (mtime + size) of $file, or null when the
     * stat itself fails (vanished, unresolvable).
     *
     * @return ?array{mtime: int, size: int}
     */
    private static function stampOf(string $file): ?array
    {
        // The stat cache would happily serve the stamp the previous lookup
        // recorded — which is exactly the staleness this revalidate exists
        // to catch. Clear before each decision (the SourceTextStore law).
        clearstatcache(true, $file);
        $mtime = @filemtime($file);
        $size  = @filesize($file);
        if ($mtime === false || $size === false) {
            return null;
        }
        return ['mtime' => $mtime, 'size' => $size];
    }

    /**
     * The vocabulary pre-gate (output-S11): does the raw text carry any
     * harvest stem? CLAIM_PRE_GATE is caseless PCRE2 — the same folding
     * engine as the claim regex — so on a VALID-UTF-8 subject every
     * pattern alternative's stem is matched on the same bytes the regex
     * would match it on, folds and all (a Kelvin-spelled U+212A 'keeps'
     * head fires the 'keep' stem exactly as it fires the claim pattern):
     * a DEFINITE miss there can never drop a row. But the subject here is
     * the whole raw file, and real corpora carry mojibake — a lone latin-1
     * 0xE9 before the first stem aborts the /iu scan with
     * PREG_BAD_UTF8_ERROR (preg_match answers false), and an abort says
     * nothing about the text's vocabulary. The contract is therefore
     * MATCH ADMITS, GATE-ERROR ADMITS, DEFINITE MISS REFUSES: invalid
     * UTF-8 files fail open and pay one extra lex (the FP direction the
     * design already admits), while the claim regex — run per comment
     * token on clean byte slices, unaffected by the whole-file abort —
     * decides the row there.
     */
    private static function mightCarryVocabulary(string $code): bool
    {
        if (preg_match(self::CLAIM_PRE_GATE, $code) === 1) {
            return true;
        }
        // Fail-open arm (M2): a BAD_UTF8 abort is not a vocabulary
        // verdict — admit and let the per-comment claim pass decide.
        return preg_last_error() === PREG_BAD_UTF8_ERROR;
    }

    /**
     * The comment stream of one file as [startLine, text] pairs. The
     * tokenizer itself never throws on syntactically broken code (it
     * only classifies bytes); the catch is a belt for hostile inputs,
     * and "no claims" is its honest degradation — parsing is the
     * pipeline's job, reported elsewhere.
     *
     * @return list<array{0: int, 1: string}>
     */
    private function commentTokens(string $code): array
    {
        self::$lexPasses++;
        try {
            $tokens = @token_get_all($code);
        } catch (\Throwable) {
            return [];
        }

        $comments = [];
        foreach ($tokens as $token) {
            if (!is_array($token)) {
                continue;
            }
            if ($token[0] !== T_COMMENT && $token[0] !== T_DOC_COMMENT) {
                continue;
            }
            $comments[] = [(int) $token[2], (string) $token[1]];
        }
        return $comments;
    }

    /**
     * @param array{file: string, kind: string, keyword: string, reference: string, line: int, comment: string, finding_id: string|null} $claim
     * @param array<string, list<Block>>               $fileBlocks
     * @param array<string, string>                    $fileCluster
     * @param array<string, array<string, true>>       $pathIndex
     * @param array<string, array<string, true>>       $symbolIndex
     * @return array<string, mixed>
     */
    private function evaluate(array $claim, array $fileBlocks, array $fileCluster, array $pathIndex, array $symbolIndex): array
    {
        $row = [
            'file' => $claim['file'],
            'keyword' => $claim['keyword'],
            'reference' => $claim['reference'],
            'kind' => $claim['kind'],
            'line' => $claim['line'],
            'comment' => $claim['comment'],
            'finding_id' => $claim['finding_id'],
            'target_file' => null,
            'target_blocks' => 0,
            'similarity' => null,
            'cluster_id' => $fileCluster[$claim['file']] ?? null,
            'verdict' => 'unresolved',
        ];

        if ($claim['kind'] === 'directive') {
            $row['verdict'] = 'harvested'; // application is banked (HANDOFF): never silently applied
            return $row;
        }

        $targetFile = $this->resolveReference($claim['reference'], $pathIndex, $symbolIndex);
        if ($targetFile === null) {
            return $row;
        }
        $row['target_file'] = $targetFile;
        $row['target_blocks'] = count($fileBlocks[$targetFile]);

        [$similarity, $verdict] = $this->measure($fileBlocks[$claim['file']], $fileBlocks[$targetFile]);
        $row['similarity'] = is_float($similarity) ? Num::json($similarity) : null;
        $row['verdict'] = $verdict;
        return $row;
    }

    /**
     * Path references match corpus files exactly or by (unique) suffix;
     * symbol references match block names / class names / file basenames
     * through the same unique-hit rule. Ambiguity stays honest as
     * 'unresolved'. Both branches are map lookups over the shared
     * per-run indexes (php-dup-finder-output-028) — the path branch only
     * touches same-basename candidates, never the whole corpus.
     *
     * @param array<string, array<string, true>> $pathIndex
     * @param array<string, array<string, true>> $symbolIndex
     */
    private function resolveReference(string $reference, array $pathIndex, array $symbolIndex): ?string
    {
        if (str_ends_with($reference, '.php')) {
            $needle = ltrim(strtr($reference, '\\', '/'), '/');
            $candidates = $pathIndex[basename($needle)] ?? [];
            $suffixHits = [];
            foreach (array_keys($candidates) as $file) {
                $normalized = strtr($file, '\\', '/');
                if ($normalized === $needle || str_ends_with($normalized, '/' . $needle)) {
                    return $file;
                }
                $suffixHits[$file] = true;
            }
            // A bare "X.php" mention: unique basename hit resolves; a
            // pathed mention whose directories differ does not.
            if (count($suffixHits) === 1 && !str_contains($needle, '/')) {
                return (string) array_key_first($suffixHits);
            }
            return null;
        }

        $symbol = $reference;
        $symbol = rtrim($symbol, '()');
        $symbol = str_contains($symbol, '::') ? substr($symbol, (int) strpos($symbol, '::') + 2) : $symbol;
        $needle = strtolower(ltrim($symbol, '\\'));

        $lastSlash = strrpos($needle, '\\');
        $lastSegment = $lastSlash === false ? $needle : substr($needle, $lastSlash + 1);
        $hits = $symbolIndex[$lastSegment] ?? [];
        return count($hits) === 1 ? (string) array_key_first($hits) : null;
    }

    /**
     * @param list<Block> $subject
     * @param list<Block> $target
     * @return array{0: ?float, 1: string}
     */
    private function measure(array $subject, array $target): array
    {
        $scorer = new JaccardSimilarity();
        $best = null;
        $comparable = false;

        foreach ($subject as $a) {
            foreach ($target as $b) {
                if ($a === $b) {
                    continue;
                }
                if ($a->structuralHash !== '' && $a->structuralHash === $b->structuralHash) {
                    return [1.0, 'holds']; // exact structural twins
                }
                $bagA = $a->ngramBag ?? [];
                $bagB = $b->ngramBag ?? [];
                if ($bagA === [] || $bagB === []) {
                    continue; // not comparable — never a fake zero
                }
                $comparable = true;
                $sim = $scorer->similarity($bagA, $bagB);
                if ($best === null || $sim > $best) {
                    $best = $sim;
                }
            }
        }

        if (!$comparable && $best === null) {
            return [null, 'unmeasurable'];
        }
        $similarity = round((float) $best, 4);
        return [$similarity, $similarity >= $this->similarityThreshold ? 'holds' : 'drifted'];
    }

    private function firstLine(string $comment): string
    {
        $raw = trim(explode("\n", $comment)[0] ?? '');
        $stripped = preg_replace('/^(?:\/\/|#|\/\*+\*?|#+)\s*/u', '', $raw) ?? $raw;
        return mb_substr(trim($stripped), 0, 200);
    }
}
