<?php
declare(strict_types=1);

namespace Phpdup\Tests\Integration\Parallel;

use PhpParser\Node;
use Phpdup\Cli\Config;
use Phpdup\Normalization\NormalizationPlugin;
use Phpdup\Parallel\PreprocessWorker;
use Phpdup\Parallel\WorkerPool;
use Phpdup\Pipeline\PipelineState;
use Phpdup\Pipeline\Stages\PreprocessStage;
use Phpdup\Pipeline\Stages\ScanningStage;
use Phpdup\Util\Framing;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\NullOutput;

/**
 * E-05 (php-dup-finder-once-014): a throwing normalization plugin inside a
 * worker used to be contained AND forgotten — the child's Normalizer
 * memoised the skip perfectly, the note died with the child, and the run
 * exited 0 with zero words about the degraded normalization.
 *
 * The pins here hold the whole closing contract:
 *  - the worker mints ONE batch-terminal `plugin_notes` row whose payload
 *    is scalar-JSON only (the Socketpair law — no object ever rides it,
 *    so the SerializedClassAllowList and the shell-S11/S12 envelope gates
 *    stay untouched);
 *  - the dedupe law: a plugin throwing on SOME files only is named once,
 *    never spammed per file;
 *  - contained failures stay contained: a stream abandoned before the
 *    batch's end mints NO note claim (terminal placement is the contract);
 *  - a run without plugin throws emits ZERO extra rows (default and
 *    golden postures byte-identical);
 *  - the stage ingests the rows onto $state->scanNotes with the
 *    RefactorStage-style dedupe, and the SERIAL lane and the FORK lane
 *    agree on the exact scan_notes arrays (same generator, same arm);
 *  - corrupt payloads are contained roster-S23-style: skipped with one
 *    named scan-note, stream continues, no exception escapes.
 */
final class PreprocessWorkerPluginNotesTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/phpdup_e05_' . uniqid('w', true);
        mkdir($this->tmpDir . '/cache', 0o775, true);
        // The fixtures must be loaded classes BEFORE any fork: the child
        // inherits the parent's class table, and plugin admission is a
        // class_exists gate (docs/PLUGINS.md §1).
        $this->assertTrue(class_exists(E05ThrowingPlugin::class));
        $this->assertTrue(class_exists(E05BadUtf8Plugin::class));
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tmpDir);
    }

    public function testWorkerMintsTerminalPluginNotesRowWithScalarJsonOnly(): void
    {
        $files = [$this->writePhp('a.php', 1), $this->writePhp('b.php', 2)];

        $rows = (new PreprocessWorker($this->config([E05ThrowingPlugin::class]), astDiskCache: false))->process($files);

        $noteRows = array_values(array_filter($rows, static fn (array $r): bool => $r['type'] === Framing::ROW_PLUGIN_NOTES));
        $this->assertCount(1, $noteRows, 'one terminal row per drained batch');
        $this->assertSame(Framing::ROW_PLUGIN_NOTES, $noteRows[0]['type']);

        // Scalar-JSON payload law (Socketpair): the record carries exactly
        // two keys, both plain strings; the payload decodes to a list of
        // note strings. serialize() of a conforming row has zero class
        // headers for the envelope gates to weigh.
        $this->assertSame(['type', 'payload'], array_keys($noteRows[0]));
        $this->assertIsString($noteRows[0]['payload']);
        $decoded = json_decode($noteRows[0]['payload'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);
        $this->assertCount(1, $decoded);
        $this->assertIsString($decoded[0]);
        $this->assertStringContainsString(E05ThrowingPlugin::class, $decoded[0]);
        $this->assertStringContainsString('skipped after throwing (run degraded)', $decoded[0]);
        $this->assertStringContainsString('poison: refuses every node (E-05)', $decoded[0]);
        $this->assertStringNotContainsString("\n", $decoded[0], 'single-line note (scan-notes carrier law)');
        $this->assertStringNotContainsString('O:', serialize($noteRows[0]), 'no object may ride the wire');

        // Terminal: the row is the LAST record of the stream.
        $last = $rows[count($rows) - 1];
        $this->assertSame(Framing::ROW_PLUGIN_NOTES, $last['type']);
    }

    public function testThrowerOnEveryFileIsNamedOnceNotSpamPerFile(): void
    {
        $files = [];
        for ($i = 1; $i <= 4; $i++) {
            $files[] = $this->writePhp("d$i.php", $i);
        }

        $rows = (new PreprocessWorker($this->config([E05ThrowingPlugin::class]), astDiskCache: false))->process($files);

        $noteRows = array_values(array_filter($rows, static fn (array $r): bool => $r['type'] === Framing::ROW_PLUGIN_NOTES));
        $this->assertCount(1, $noteRows, 'the dedupe law: one row regardless of file count');
        $decoded = json_decode((string) $noteRows[0]['payload'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertCount(1, $decoded, 'one note per plugin, not one per file');

        // Blocks still stream (containment unchanged from once-S69): the
        // thrower is inert-by-shape, so the file's rows are complete.
        $blockRows = array_values(array_filter($rows, static fn (array $r): bool => $r['type'] === 'block'));
        $this->assertNotEmpty($blockRows);
        $errorRows = array_values(array_filter($rows, static fn (array $r): bool => $r['type'] === 'error'));
        $this->assertSame([], $errorRows, 'a contained plugin throw never degrades the file to an error row');
    }

    public function testNoThrowerMintsNoPluginNotesRow(): void
    {
        $files = [$this->writePhp('c1.php', 1)];

        // Plain run (no plugins configured) and a configured BENIGN
        // plugin: both streams stay byte-identical to the historic row
        // vocabulary — the terminal row is opt-in by corruption only,
        // which is what keeps every frozen golden untouched.
        foreach ([[], [E05BenignPlugin::class]] as $plugins) {
            $rows = (new PreprocessWorker($this->config($plugins), astDiskCache: false))->process($files);
            $this->assertSame(
                [],
                array_filter($rows, static fn (array $r): bool => $r['type'] === Framing::ROW_PLUGIN_NOTES),
                'no throw, no row (inert posture)',
            );
        }
    }

    public function testStreamAbandonedMidBatchMintsNoPhantomNoteClaim(): void
    {
        $files = [$this->writePhp('x1.php', 1), $this->writePhp('x2.php', 2)];

        // The killed-worker shape: consume two records (mid-file) and
        // abandon the generator, as a child cut down before its batch
        // end would. The terminal row lives after the whole file loop,
        // so an abandoned stream NEVER exposes it — a contained failure
        // stays contained, the master can only ingest notes a worker
        // actually minted.
        $seen = [];
        $gen = (new PreprocessWorker($this->config([E05ThrowingPlugin::class]), astDiskCache: false))->processStream($files);
        foreach ($gen as $row) {
            $seen[] = $row;
            if (count($seen) === 2) {
                break;
            }
        }
        unset($gen); // abandon mid-batch — the killed-child shape

        $this->assertNotEmpty($seen);
        $this->assertSame(
            [],
            array_filter($seen, static fn (array $r): bool => $r['type'] === Framing::ROW_PLUGIN_NOTES),
            'no note claim can be minted by a stream that never reached the batch end',
        );
    }

    public function testSerialStageLaneSurfacesTheSkipOnScanNotes(): void
    {
        $corpus = $this->makeCorpusDir(3);

        $state = $this->runStage($corpus, workers: 1);

        $this->assertSame([self::expectedNote()], $state->scanNotes, 'serial in-process drain names the skip exactly once');
    }

    public function testForkAndSerialLanesAgreeOnScanNotes(): void
    {
        if (!WorkerPool::isAvailable()) {
            $this->markTestSkipped('pcntl fork transport unavailable on this host');
        }

        $corpus = $this->makeCorpusDir(10); // >= WorkerPool::MIN_PARALLEL_ITEMS: real children

        $fork   = $this->runStage($corpus, workers: 4);
        $serial = $this->runStage($corpus, workers: 1);

        $this->assertSame([self::expectedNote()], $fork->scanNotes, 'the fork leg must no longer swallow the note');
        $this->assertSame($serial->scanNotes, $fork->scanNotes, 'fork-vs-serial agreement: same rows, same arm, same dedupe');
    }

    /**
     * Fix round 1 (reviewer r1 §1, MAJOR): a plugin whose throw message
     * carries invalid-UTF-8 bytes (the common poison: quoted path/content
     * bytes) must NOT turn the contained plugin into a run-level death.
     * Pre-fix-flag the terminal json_encode raised JsonException inside
     * the mint leg — rc=1 on the fork lane (worker death), rc=5 on the
     * serial lane (raw escape through the drain) — re-introducing the
     * once-S69 (ba1f7b8) eliminated class and diverging fork from serial.
     * With JSON_INVALID_UTF8_SUBSTITUTE the encode can never fail: the
     * note lands with U+FFFD replacements, the run completes (the
     * no-throw assertion is the unit face of rc=0), and both lanes agree
     * byte-identically. Without the flag BOTH legs below redden (cp -a
     * scratch proof in reviews/exec/E-05.impl.md 'Fix round 1').
     */
    public function testInvalidUtf8ThrowReasonEncodesWithSubstitutionNotFatally(): void
    {
        $files = [$this->writePhp('bad1.php', 1), $this->writePhp('bad2.php', 2)];

        // Pre-fix the process() drain itself exploded (JsonException from
        // the terminal encode); completing at all is the contained-half.
        $rows = (new PreprocessWorker($this->config([E05BadUtf8Plugin::class]), astDiskCache: false))->process($files);

        $noteRows = array_values(array_filter($rows, static fn (array $r): bool => $r['type'] === Framing::ROW_PLUGIN_NOTES));
        $this->assertCount(1, $noteRows, 'the hostile-bytes batch still mints its terminal row');

        $payload = (string) $noteRows[0]['payload'];
        $this->assertTrue(mb_check_encoding($payload, 'UTF-8'), 'the substituted payload is valid UTF-8 end to end');
        $decoded = json_decode($payload, true, 512, JSON_THROW_ON_ERROR); // the master-side decode, replayed
        $this->assertCount(1, $decoded);
        // \xFF\xFE each fold to one U+FFFD: the reason leg survives shaped, the
        // byte class the encoder refused is exactly the byte class now replaced.
        $this->assertStringContainsString('bad ' . "\u{FFFD}\u{FFFD}" . ' bytes poison', $decoded[0]);
        $this->assertStringContainsString(E05BadUtf8Plugin::class, $decoded[0]);
    }

    public function testInvalidUtf8ForkAndSerialLanesBothCompleteAndAgree(): void
    {
        if (!WorkerPool::isAvailable()) {
            $this->markTestSkipped('pcntl fork transport unavailable on this host');
        }

        $corpus = $this->makeCorpusDir(10);

        // Both lanes drain to completion (no exception escapes the stage —
        // the unit face of the reviewer's fork rc=1 / serial rc=5 crafts
        // both returning 0) and land the SAME substituted note.
        $fork   = $this->runStage($corpus, workers: 4, plugin: E05BadUtf8Plugin::class);
        $serial = $this->runStage($corpus, workers: 1, plugin: E05BadUtf8Plugin::class);

        $expected = 'normalization plugin ' . E05BadUtf8Plugin::class
            . ' skipped after throwing (run degraded): bad ' . "\u{FFFD}\u{FFFD}" . ' bytes poison';
        $this->assertSame([$expected], $fork->scanNotes, 'fork lane names the substituted skip');
        $this->assertSame($serial->scanNotes, $fork->scanNotes, 'invalid-UTF-8 class keeps fork==serial byte identity');
    }

    public function testDuplicateNotesAcrossRowsCollapseAndDistinctReasonsSurvive(): void
    {
        $state = new PipelineState($this->config([E05ThrowingPlugin::class]));
        $other = 'normalization plugin ' . E05ThrowingPlugin::class . ' skipped after throwing (run degraded): a different first poison';

        $this->ingest($state, [json_encode([self::expectedNote()], JSON_THROW_ON_ERROR)]);
        $this->ingest($state, [json_encode([self::expectedNote(), $other], JSON_THROW_ON_ERROR)]);

        $this->assertSame([self::expectedNote(), $other], $state->scanNotes, 'per-string dedupe: identical collapses, genuinely different reasons stay disclosed');
    }

    public function testMalformedPluginNotesPayloadIsContainedRosterS23Style(): void
    {
        $state = new PipelineState($this->config([E05ThrowingPlugin::class]));

        // Invalid JSON — JsonException arm.
        $this->ingest($state, ['{"note": ']);
        $this->assertCount(1, $state->scanNotes);
        $this->assertStringContainsString('plugin notes ingest: malformed plugin_notes payload — row skipped:', $state->scanNotes[0]);

        // Decodes but is not a list — refusal arm.
        $this->ingest($state, [json_encode('hello', JSON_THROW_ON_ERROR)]);
        $this->assertCount(2, $state->scanNotes);
        $this->assertStringContainsString('(not a list) — row skipped', $state->scanNotes[1]);

        // Decodes to a list with non-string entries — tolerated entries,
        // the string siblings still land; nothing throws, the stream
        // (the drain foreach) continues past every poison row.
        $this->ingest($state, [json_encode([123, self::expectedNote(), '', null], JSON_THROW_ON_ERROR)]);
        $this->assertSame([self::expectedNote()], array_slice($state->scanNotes, 2), 'valid note landed after two contained rows; the stream never aborted');
    }

    private static function expectedNote(): string
    {
        return 'normalization plugin ' . E05ThrowingPlugin::class
            . ' skipped after throwing (run degraded): poison: refuses every node (E-05)';
    }

    /** @param list<string> $payloads */
    private function ingest(PipelineState $state, array $payloads): void
    {
        $method = new \ReflectionMethod(PreprocessStage::class, 'ingestPluginNotesRow');
        $stage  = new PreprocessStage(useCache: false);
        foreach ($payloads as $payload) {
            $method->invoke($stage, $state, ['type' => Framing::ROW_PLUGIN_NOTES, 'payload' => $payload]);
        }
    }

    private function runStage(string $corpus, int $workers, string $plugin = E05ThrowingPlugin::class): PipelineState
    {
        $config = new Config(
            paths: [$corpus],
            exclude: [],
            minBlockSize: 1,
            incremental: false,
            workers: $workers,
            cacheDir: $this->tmpDir . '/cache',
            normalizationPlugins: [$plugin],
        );
        $state = new PipelineState($config);
        (new ScanningStage())->run($state, new NullOutput());
        (new PreprocessStage(useCache: false))->run($state, new NullOutput());

        return $state;
    }

    /** @param list<string> $plugins */
    private function config(array $plugins): Config
    {
        return new Config(
            paths: [$this->tmpDir],
            exclude: [],
            minBlockSize: 1,
            maxBlockSize: 100000,
            cacheDir: $this->tmpDir . '/cache',
            normalizationPlugins: $plugins,
        );
    }

    private function writePhp(string $name, int $seed): string
    {
        $path = $this->tmpDir . '/' . $name;
        file_put_contents($path, <<<PHP
            <?php
            function alpha_{$seed}(\$x) { \$y = \$x + {$seed}; if (\$y > 2) { return 'a'; } return 'b'; }
            function beta_{$seed}(\$x) { \$f = function (\$z) use (\$x) { return \$x * \$z + {$seed}; }; return \$f(3); }
            PHP);

        return $path;
    }

    /** @return string the corpus directory (files a.php..: N of them) */
    private function makeCorpusDir(int $count): string
    {
        $corpus = $this->tmpDir . '/corpus';
        mkdir($corpus, 0o775, true);
        for ($i = 1; $i <= $count; $i++) {
            $this->writePhpTo($corpus . "/f$i.php", $i);
        }

        return $corpus;
    }

    private function writePhpTo(string $path, int $seed): void
    {
        file_put_contents($path, <<<PHP
            <?php
            function alpha_{$seed}(\$x) { \$y = \$x + {$seed}; if (\$y > 2) { return 'a'; } return 'b'; }
            function beta_{$seed}(\$x) { \$f = function (\$z) use (\$x) { return \$x * \$z + {$seed}; }; return \$f(3); }
            PHP);
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }
}

/**
 * @internal test fixture — pure thrower; content-keyed, never instance
 * state, so every leg (fork or serial) replays the refusal identically.
 */
final class E05ThrowingPlugin implements NormalizationPlugin
{
    public function visit(Node $node, string $mode): void
    {
        throw new \RuntimeException('poison: refuses every node (E-05)');
    }
}

/**
 * @internal test fixture — thrower whose message carries INVALID-UTF-8
 * bytes (\xFF\xFE, the reviewer r1 §1 craft): the hostile class the
 * terminal encoder must substitute through instead of exploding the run.
 */
final class E05BadUtf8Plugin implements NormalizationPlugin
{
    public function visit(Node $node, string $mode): void
    {
        throw new \RuntimeException("bad \xFF\xFE bytes poison");
    }
}

/**
 * @internal test fixture — registered and harmless: the benign-plugin arm
 * pins that the terminal row is minted by corruption ONLY.
 */
final class E05BenignPlugin implements NormalizationPlugin
{
    public function visit(Node $node, string $mode): void
    {
    }
}
