<?php
declare(strict_types=1);

namespace Phpdup\Tests\Integration\Parallel;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\Config;
use Phpdup\Extraction\Block;
use Phpdup\Extraction\BlockExtractor;
use Phpdup\Parallel\PreprocessWorker;

/**
 * eng-07 (php-dup-finder-engine-004) — match-arm depth blow-up containment.
 *
 * A >1000-condition match arm is legal PHP whose RAW tree is shallow (the
 * conditions sit in one flat array), but the default/aggressive
 * match→switch fold turns the arm's guard into a left-leaning OR chain of
 * linear depth. The chain then fails the engine-017 depth pre-flight inside
 * AstSerializer::tokens() at the FINGERPRINT legs — historically a throw
 * through PreprocessWorker's per-file Throwable envelope, which labelled
 * the whole (valid-PHP) file a parse error and dropped every one of its
 * blocks, siblings included.
 *
 * The pins below hold the containment contract: the deep block costs ONE
 * block, not the file — the sibling clean block from the same file still
 * yields hashed output, no error row exists, and the lost unit is disclosed
 * on the existing block-level skip-note surface (the 'oversized' row, whose
 * master-side consumer aggregates it into oversizedBlocks — no new row
 * type, no new summary key).
 */
final class PreprocessWorkerDepthContainmentTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/phpdup_e07_' . uniqid('w', true);
        mkdir($this->tmpDir . '/cache', 0o775, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tmpDir);
    }

    /**
     * The acceptance pair of the finding: one file carries BOTH a clean
     * block and the >1000-cond match arm block. Post-fix the clean sibling
     * streams hashed, the deep arm is contained per block, the drop rides
     * the 'oversized' note row, and no error row exists at all.
     */
    public function testDeepMatchArmBlockIsContainedAndTheSiblingBlockStillStreamsHashed(): void
    {
        $conds = implode(', ', array_map(strval(...), range(1, 1500)));
        $path  = $this->writePhp('with_match_a.php', <<<PHP
            <?php
            function alpha(\$db) { \$r = \$db->find(1); if (\$r) { echo 'a'; } return \$r; }
            function wide(\$x) { return match (\$x) { {$conds} => 'deep', default => 'shallow' }; }
            PHP);

        $rows = (new PreprocessWorker($this->config(['function']), astDiskCache: false))->process([$path]);

        $errorRows = array_values(array_filter($rows, static fn (array $r): bool => $r['type'] === 'error'));
        $this->assertSame([], $errorRows, 'the depth refusal must never reach the per-file error envelope (eng-07)');

        $blockRows = array_values(array_filter($rows, static fn (array $r): bool => $r['type'] === 'block'));
        $names     = array_map(static fn (array $r): string => (string) $r['block']->name, $blockRows);
        $this->assertSame(['alpha'], $names, 'only the deep arm block is dropped — the sibling survives');

        /** @var Block $alpha */
        $alpha = $blockRows[0]['block'];
        $this->assertNotSame('', $alpha->structuralHash, 'the surviving sibling carries a live structural hash');
        $this->assertNotEmpty($alpha->ngramBag, 'the surviving sibling carries a live n-gram bag');

        $oversized = array_values(array_filter($rows, static fn (array $r): bool => $r['type'] === 'oversized'));
        $this->assertCount(1, $oversized, 'exactly one oversized row names the drop for this file');
        $this->assertSame($path, $oversized[0]['file']);
        $this->assertGreaterThanOrEqual(1, (int) $oversized[0]['dropped'], 'the contained deep block is counted');

        foreach ($oversized[0] as $key => $value) {
            $this->assertIsScalar($value, "oversized row field '{$key}' must stay scalar for the worker wire");
        }
        $this->assertSame($oversized[0], unserialize(serialize($oversized[0])), 'the note row is wire-round-trip safe');

        // No 'mined' row in this posture: statement lists are a
        // fragment-window product (lastStatementLists fills only when the
        // FRAGMENT kind is admitted) — the list-arm containment is pinned
        // separately below.
        $this->assertSame([], array_filter($rows, static fn (array $r): bool => $r['type'] === 'mined'));
    }

    /**
     * The stmtseq arm: under the fragment posture the SAME file's
     * whole-list normalize + per-statement fold hashes meet the depth
     * refusal for every list hosting the wide match (the top-level bucket
     * and the deep body alike). Contained per list, the file's clean list
     * still ships a 'mined' stmtseq row — pre-fix this leg threw through
     * the per-file envelope and erased the whole file's blocks anyway.
     */
    public function testFragmentPostureStatementListIsContainedAndCleanListsStillMine(): void
    {
        $conds = implode(', ', array_map(strval(...), range(1, 1500)));
        $path  = $this->writePhp('with_match_frag.php', <<<PHP
            <?php
            function alpha(\$db) { \$r = \$db->find(1); if (\$r) { echo 'a'; } return \$r; }
            function wide(\$x) { return match (\$x) { {$conds} => 'deep', default => 'shallow' }; }
            PHP);

        $rows = (new PreprocessWorker(
            $this->config(['function', BlockExtractor::FRAGMENT_KIND]),
            astDiskCache: false,
        ))->process([$path]);

        $this->assertSame([], array_filter($rows, static fn (array $r): bool => $r['type'] === 'error'),
            'the depth refusal must never reach the per-file error envelope (eng-07)');

        $functionBlocks = array_values(array_filter(
            $rows,
            static fn (array $r): bool => $r['type'] === 'block' && $r['block']->kind === 'function',
        ));
        $names = array_map(static fn (array $r): string => (string) $r['block']->name, $functionBlocks);
        $this->assertContains('alpha', $names, 'the clean function block survives the fragment posture too');
        $this->assertNotContains('wide', $names, 'the deep block stays contained per block');

        $mined = array_values(array_filter(
            $rows,
            static fn (array $r): bool => $r['type'] === 'mined' && $r['flavor'] === 'stmtseq',
        ));
        $this->assertCount(1, $mined, 'the file still contributes its surviving statement lists');
        $entries = json_decode($mined[0]['payload'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($entries);
        $this->assertNotSame([], $entries, 'non-vacuity: at least one clean list rode the mined row');

        $oversized = array_values(array_filter($rows, static fn (array $r): bool => $r['type'] === 'oversized'));
        $this->assertCount(1, $oversized);
        $this->assertGreaterThanOrEqual(2, (int) $oversized[0]['dropped'],
            'block + list arms both count onto the one note row');
    }

    /**
     * Bucket balance when the deep arm is the file's ONLY extractable block:
     * the file lands in exactly one bucket — 'skipped' (zero surviving
     * blocks) — plus its 'oversized' note row, and never an error row.
     */
    public function testFileWhoseOnlyBlockIsDeepLandsInNoBlocksBucketNotError(): void
    {
        $conds = implode(', ', array_map(strval(...), range(1, 1500)));
        $path  = $this->writePhp('only_deep.php', <<<PHP
            <?php
            function wide(\$x) { return match (\$x) { {$conds} => 'deep', default => 'shallow' }; }
            PHP);

        $rows = (new PreprocessWorker($this->config(['function']), astDiskCache: false))->process([$path]);

        $types = array_map(static fn (array $r): string => (string) $r['type'], $rows);
        sort($types);
        $this->assertSame(['oversized', 'skipped'], $types, 'zero surviving blocks: skipped bucket + oversized note, no error row');
    }

    /**
     * Control: an honest file (no deep fold) under the SAME raised-knob
     * config emits no oversized row at all — the note surface stays silent
     * for clean input, so the contained posture cannot inflate the
     * oversized count on default corpora.
     */
    public function testCleanFileUnderTheSameConfigEmitsNoOversizedNote(): void
    {
        $path = $this->writePhp('clean.php', "<?php\nfunction one() { x(); }\nfunction two() { y(); }\n");

        $rows = (new PreprocessWorker($this->config(['function']), astDiskCache: false))->process([$path]);

        $this->assertCount(2, array_filter($rows, static fn (array $r): bool => $r['type'] === 'block'), 'non-vacuity: both blocks stream');
        $this->assertSame([], array_filter($rows, static fn (array $r): bool => $r['type'] === 'oversized'), 'honest input must not touch the note');
        $this->assertSame([], array_filter($rows, static fn (array $r): bool => $r['type'] === 'error'));
    }

    // ------------------------------------------------------------------

    /**
     * The finding's arm needs max_block_size above ~1000 nodes to admit the
     * wide-match block at all (the shipped default drops it as oversized
     * BEFORE any fold happens) — the untrusted-repo per-directory posture.
     * minBlockSize 1 keeps the small sibling extractable.
     *
     * @param list<string> $kinds
     */
    private function config(array $kinds): Config
    {
        return new Config(
            paths: [$this->tmpDir],
            exclude: [],
            minBlockSize: 1,
            maxBlockSize: 100000,
            allowedKinds: $kinds,
            cacheDir: $this->tmpDir . '/cache',
        );
    }

    private function writePhp(string $name, string $source): string
    {
        $path = $this->tmpDir . '/' . $name;
        file_put_contents($path, $source);
        return $path;
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $full = $dir . '/' . $entry;
            is_dir($full) ? $this->removeDir($full) : @unlink($full);
        }
        rmdir($dir);
    }
}
