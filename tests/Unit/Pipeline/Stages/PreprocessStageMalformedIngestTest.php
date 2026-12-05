<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Pipeline\Stages;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\Config;
use Phpdup\Extraction\BlockExtractor;
use Phpdup\Pipeline\PipelineState;
use Phpdup\Pipeline\Stages\PreprocessStage;
use Phpdup\Pipeline\Stages\ScanningStage;
use Symfony\Component\Console\Output\NullOutput;

/**
 * roster-S23 (owner ruling 2026-12-03, arm a): the census ingest
 * containment contract at the master arm.
 *
 * Corrupt mined-row payloads — invalid JSON, malformed UTF-8, row-shape
 * refusals, forge-byte admissions — are contained per row inside
 * PreprocessStage::ingestMinedRow(): the row is skipped, counted into
 * PipelineState::$malformedMinedRows, disclosed on the scanNotes channel,
 * and the run continues (no exit 255, no aborted stream).
 *
 * The determinism vocabulary stays loud BY CONSTRUCTION and this file
 * pins both sides of the split: the bare \LogicException throw sites
 * (fold-consistency) are the PARENT of the caught InvalidArgumentException,
 * so the catch never admits them — a corrupted row that smuggles past the
 * admission screens and contradicts established fold state crashes rather
 * than being silently counted away.
 *
 * Sibling law: rows are per-file-per-flavor, and the containment is
 * per-row — a poison idiom row for a file never costs that file's calls
 * rows, stmtseq lists, or (structurally, the drain foreach continues) its
 * block rows. No cluster is ever lost to a corrupt mined-row payload.
 *
 * The seam is driven directly (reflection, the indexStoreConfigKey
 * precedent in PreprocessStageCensusIngestTest) because the warm
 * asymmetry law (armed runs take no IndexStore; mined rows never reach
 * disk) gives no on-disk path to forge a corrupt payload through the
 * normal worker — the master-side screen is defence-in-depth over the
 * wire/cache payloads, and this is where its contract lands.
 */
final class PreprocessStageMalformedIngestTest extends TestCase
{
    /** @param array<string, mixed> $row */
    private function ingest(PipelineState $state, array $row): void
    {
        $method = new \ReflectionMethod(PreprocessStage::class, 'ingestMinedRow');
        $method->invoke(
            new PreprocessStage(useCache: false),
            $state,
            $row,
            // sequence, idiom, call, literal, helper demands — all armed
            true, true, true, true, true,
        );
    }

    private function armedState(): PipelineState
    {
        $config = new Config(
            paths: ['/tmp/roster_s23_poison'],
            exclude: [],
            allowedKinds: [BlockExtractor::FRAGMENT_KIND, 'method'],
            idiomMining: true,
            callSequence: true,
            literalCensus: true,
            helperAdoption: true,
            workers: 1,
            incremental: false,
        );
        return new PipelineState($config);
    }

    public function testInvalidJsonIdiomPayloadIsContainedCountedAndNoted(): void
    {
        $state = $this->armedState();
        $this->ingest($state, ['type' => 'mined', 'flavor' => 'idiom', 'file' => 'alpha.php', 'payload' => '{"sites": [{"oops"}']);

        $this->assertSame(1, $state->malformedMinedRows, 'the contained row counts once');
        $this->assertSame(0, $state->sequenceIndex?->idiomCensus()?->hashCount() ?? 0, 'nothing folded from the poison row');
        $this->assertCount(1, $state->scanNotes);
        $this->assertStringContainsString('census ingest: malformed idiom mined-row payload for alpha.php', $state->scanNotes[0]);
    }

    public function testMalformedUtf8PayloadIsContainedAsJsonException(): void
    {
        $state = $this->armedState();
        // Raw invalid UTF-8 inside a site key: json_decode's UTF-8 screen
        // raises JsonException BEFORE the census admission screens — both
        // corrupt-data classes land in the same containment.
        $this->ingest($state, ['type' => 'mined', 'flavor' => 'idiom', 'file' => 'beta.php', 'payload' => "{\"sites\": [[\"\xFF\xFEkey\", \"a\", 6, \"E\", 1, [3]]], \"edges\": []}"]);

        $this->assertSame(1, $state->malformedMinedRows);
        $this->assertStringContainsString('beta.php', $state->scanNotes[0]);
    }

    public function testForgeByteIdiomRowIsContainedAsInvalidArgumentException(): void
    {
        $state = $this->armedState();
        // NUL is legal JSON (escaped) but a census key-spine forge byte:
        // the roster-S01 admission screen refuses it with
        // InvalidArgumentException — the second contained class.
        $payload = json_encode(['sites' => [["a\0b", 'abstract-x', 6, 'Expression', 1, [3]]], 'edges' => []], JSON_THROW_ON_ERROR);
        $this->ingest($state, ['type' => 'mined', 'flavor' => 'idiom', 'file' => 'gamma.php', 'payload' => $payload]);

        $this->assertSame(1, $state->malformedMinedRows);
        $this->assertSame(0, $state->sequenceIndex?->idiomCensus()?->hashCount() ?? 0);
        $this->assertStringContainsString('idiom site row strings must be UTF-8-clean', $state->scanNotes[0]);
    }

    public function testShapeInvalidCallsRowIsContained(): void
    {
        $state = $this->armedState();
        // Decodes fine, but names/lines without args — the positional-trio
        // admission (CallSequenceCensus::recordList) refuses.
        $payload = json_encode([['names' => ['foo'], 'lines' => [3]]], JSON_THROW_ON_ERROR);
        $this->ingest($state, ['type' => 'mined', 'flavor' => 'calls', 'file' => 'alpha.php', 'payload' => $payload]);

        $this->assertSame(1, $state->malformedMinedRows);
        $this->assertSame(0, $state->sequenceIndex?->callCensus()?->windowCount() ?? 0);
        $this->assertStringContainsString('malformed calls mined-row payload', $state->scanNotes[0]);
    }

    public function testInvalidJsonStmtseqRowIsContainedLikeItsFlavorSiblings(): void
    {
        $state = $this->armedState();
        $this->ingest($state, ['type' => 'mined', 'flavor' => 'stmtseq', 'file' => 'alpha.php', 'payload' => 'not json at all']);

        $this->assertSame(1, $state->malformedMinedRows);
        $this->assertSame(0, $state->sequenceIndex?->listCount() ?? 0);
    }

    public function testSiblingRowsOfThePoisonedFileStillLand(): void
    {
        $state = $this->armedState();
        // Poison the file's idiom row…
        $this->ingest($state, ['type' => 'mined', 'flavor' => 'idiom', 'file' => 'alpha.php', 'payload' => '{bogus']);
        // …then its GOOD calls and stmtseq rows. The per-row containment
        // must not have cost the file any other contribution — the same
        // posture the live drain foreach keeps for block rows: cluster
        // loss from a corrupt mined-row payload is impossible by design.
        $calls = json_encode([['names' => ['doThing', 'finish'], 'lines' => [10, 11], 'args' => [['$x'], []]]], JSON_THROW_ON_ERROR);
        $this->ingest($state, ['type' => 'mined', 'flavor' => 'calls', 'file' => 'alpha.php', 'payload' => $calls]);
        $lists = json_encode([['hashes' => ['h1', 'h2', 'h3'], 'firstLine' => 10, 'lastLine' => 11, 'ownerKind' => 'method']], JSON_THROW_ON_ERROR);
        $this->ingest($state, ['type' => 'mined', 'flavor' => 'stmtseq', 'file' => 'alpha.php', 'payload' => $lists]);

        $this->assertSame(1, $state->malformedMinedRows, 'exactly the poison row counted');
        $this->assertGreaterThanOrEqual(1, $state->sequenceIndex?->callCensus()?->windowCount() ?? 0, 'the calls sibling landed');
        $this->assertGreaterThanOrEqual(1, $state->sequenceIndex?->listCount() ?? 0, 'the stmtseq sibling landed');
        $this->assertNotEmpty($state->sequenceIndex?->listsFor('alpha.php'), 'the file is not exiled');
    }

    public function testFoldConsistencyLogicExceptionStaysLoudAndUncounted(): void
    {
        $state = $this->armedState();
        $good = json_encode(['sites' => [['hash-A', 'abstract-one', 6, 'Expression', 1, [3]]], 'edges' => []], JSON_THROW_ON_ERROR);
        $this->ingest($state, ['type' => 'mined', 'flavor' => 'idiom', 'file' => 'alpha.php', 'payload' => $good]);

        // Shape-valid, but the SAME exact hash now claims a different
        // abstract: a fold-determinism breach (pinConsistency), NOT
        // corrupt-data admission. It must escape the catch uncounted.
        $contradiction = json_encode(['sites' => [['hash-A', 'abstract-TWO', 6, 'Expression', 1, [4]]], 'edges' => []], JSON_THROW_ON_ERROR);
        try {
            $this->ingest($state, ['type' => 'mined', 'flavor' => 'idiom', 'file' => 'beta.php', 'payload' => $contradiction]);
            $this->fail('the determinism pin must crash loudly, never be contained');
        } catch (\LogicException $e) {
            $this->assertSame(
                \LogicException::class,
                get_class($e),
                'the loud side throws the BARE parent — a catch of the child '
                . '(InvalidArgumentException) can never swallow it (roster-S23 split)',
            );
            $this->assertStringContainsString('fold determinism broken', $e->getMessage());
        }
        $this->assertSame(0, $state->malformedMinedRows, 'the breach was never counted away');
        $this->assertSame([], $state->scanNotes, 'and never laundered into a skip-note');
    }

    public function testCleanArmedRunAppendsNoIngestNotesAndCountsNothing(): void
    {
        $dir = sys_get_temp_dir() . '/phpdup_s23_clean_' . uniqid('', true);
        mkdir($dir, 0o775, true);
        file_put_contents($dir . '/alpha.php', "<?php\nclass Alpha {\n    public function left(string \$key): string {\n        \$slug = strtolower(trim(\$key));\n        return \$slug;\n    }\n}\n");
        try {
            $config = new Config(
                paths: [$dir],
                exclude: [],
                allowedKinds: [BlockExtractor::FRAGMENT_KIND, 'method'],
                idiomMining: true,
                callSequence: true,
                literalCensus: true,
                workers: 1,
                cacheDir: $dir . '/cache',
                incremental: false,
            );
            $state = new PipelineState($config);
            (new ScanningStage())->run($state, new NullOutput());
            (new PreprocessStage(useCache: false))->run($state, new NullOutput());

            // The opt-in posture the frozen goldens depend on: zero
            // corruption -> zero counter, zero 'census ingest' notes.
            $this->assertSame(0, $state->malformedMinedRows);
            foreach ($state->scanNotes as $note) {
                $this->assertStringNotContainsString('census ingest:', $note, 'clean runs never touch the containment channel');
            }
            $this->assertGreaterThan(0, $state->sequenceIndex?->idiomCensus()?->hashCount() ?? 0, 'real rows still fold');
        } finally {
            $this->removeDirectory($dir);
        }
    }

    private function removeDirectory(string $dir): void
    {
        foreach (array_diff(scandir($dir), ['.', '..']) as $entry) {
            $path = $dir . '/' . $entry;
            is_dir($path) ? $this->removeDirectory($path) : unlink($path);
        }
        rmdir($dir);
    }
}
