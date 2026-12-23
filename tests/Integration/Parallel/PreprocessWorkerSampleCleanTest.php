<?php
declare(strict_types=1);

namespace Phpdup\Tests\Integration\Parallel;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\Config;
use Phpdup\Extraction\BlockExtractor;
use Phpdup\Parallel\PreprocessWorker;
use Phpdup\Util\ControlText;
use Phpdup\Util\Framing;

/**
 * roster-S01 (fixes roster-001/-013), worker half: the census miners
 * clip on character boundaries and scrub control bytes, so a valid
 * multibyte literal at ANY of the three caps (SAMPLE_MAX_BYTES 120,
 * the cap-40 scalarText leg, TOKEN_MAX_BYTES 80) no longer poisons the
 * JSON_THROW_ON_ERROR payload encodes — the mined-row path never
 * reaches the per-file catch-all (which used to discard the WHOLE file:
 * silent detection loss, cache poisoning included). The catch-all
 * itself stays live: a genuinely invalid-UTF-8 file still fails softly
 * there, exactly one error row, and its clean neighbours still flow
 * (buffer-and-discard staging untouched — the fix is upstream at the
 * miner clip, the fallback is not weakened).
 */
final class PreprocessWorkerSampleCleanTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/phpdup_wclip_' . uniqid('w', true);
        mkdir($this->tmpDir . '/cache', 0o775, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tmpDir . '/*.php') ?: [] as $f) {
            @unlink($f);
        }
        foreach (glob($this->tmpDir . '/cache/*/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->tmpDir . '/cache');
        @rmdir($this->tmpDir);
    }

    private function config(): Config
    {
        return new Config(
            paths: [$this->tmpDir],
            exclude: [],
            minBlockSize: 1,
            allowedKinds: [BlockExtractor::FRAGMENT_KIND],
            cacheDir: $this->tmpDir . '/cache',
        );
    }

    /**
     * Non-vacuity oracle for the mutation proof: with the historic raw-
     * substr clips these three rows come back type 'error' (payload
     * encode throw -> whole-file discard). Pinned here so the green
     * below means "the clip fixed it", not "the flavor never ran".
     *
     * @param list<array{type:string,file:string,flavor?:string,payload?:string}> $rows
     * @return list<array{type:string,file:string,flavor?:string,payload?:string}>
     */
    private function minedRows(array $rows, string $flavor): array
    {
        $out = [];
        foreach ($rows as $r) {
            if (($r['type'] ?? '') === 'mined' && ($r['flavor'] ?? '') === $flavor) {
                $out[] = $r;
            }
        }
        return $out;
    }

    /** @return list<array{type:string,file:string,flavor?:string,payload?:string}> */
    private function armedStream(array $files): array
    {
        return (new PreprocessWorker(
            $this->config(),
            astDiskCache: false,
            idiomMining: true,
            callSequence: true,
            literalCensus: true,
        ))->process($files);
    }

    /**
     * Recursive sweep: every string that leaves a miner onto the wire is
     * UTF-8-clean and control-free ("no raw ESC/NUL/CR/LF byte in any
     * emitted token" at the batch level, all flavors at once).
     */
    private function assertWireStringsClean(mixed $value, string $where): void
    {
        if (is_array($value)) {
            foreach ($value as $k => $v) {
                $this->assertWireStringsClean($v, $where);
                if (is_string($k)) {
                    self::assertFalse(ControlText::containsForgeBytes($k), "wire key $where carries a forge byte");
                }
            }
            return;
        }
        if (!is_string($value)) {
            return;
        }
        self::assertFalse(
            ControlText::containsForgeBytes($value),
            "wire sample ($where) carries a raw forge byte: " . ControlText::visible($value),
        );
        self::assertTrue(mb_check_encoding($value, 'UTF-8'), "wire sample ($where) is not valid UTF-8");
    }

    public function testMultibyteStraddleAtEveryCapNeverReachesTheErrorArm(): void
    {
        $lit = "<?php \$v = '" . str_repeat('a', 118) . "\xC3\xA9" . str_repeat('x', 10) . "';\n"; // 120-cap straddle
        $arr = "<?php \$m = ['alpha' => '" . str_repeat('b', 38) . "\xC3\xA9c" . "', 'beta' => 'y', 'gamma' => 'z'];\n"; // cap-40 leg
        $cal = "<?php wide('" . str_repeat('c', 78) . "\xC3\xA9" . str_repeat('d', 5) . "');\n"; // 80-cap straddle
        file_put_contents($this->tmpDir . '/lit.php', $lit);
        file_put_contents($this->tmpDir . '/arr.php', $arr);
        file_put_contents($this->tmpDir . '/call.php', $cal);

        $rows = $this->armedStream([
            $this->tmpDir . '/lit.php',
            $this->tmpDir . '/arr.php',
            $this->tmpDir . '/call.php',
        ]);

        foreach ($rows as $row) {
            self::assertNotSame(
                'error',
                $row['type'],
                'a valid multibyte straddle must never land in parse_errors (caught at: '
                    . basename($row['file']) . ': ' . ($row['message'] ?? '') . ')',
            );
        }

        $literalRows = $this->minedRows($rows, 'literal');
        $callRows    = $this->minedRows($rows, 'calls');
        self::assertNotEmpty($literalRows, 'the literal flavor flowed for the straddling files');
        self::assertNotEmpty($callRows, 'the calls flavor flowed for the straddling call');

        foreach ([['literal', $literalRows], ['calls', $callRows], ['idiom', $this->minedRows($rows, 'idiom')]] as [$flavor, $set]) {
            foreach ($set as $row) {
                /** @var string $payload */
                $payload = $row['payload'];
                // The encode itself is already proven (no error row);
                // decode + sweep keeps the PRODUCED text clean too,
                // the way the master-side recordFileJson sees it.
                $this->assertWireStringsClean(json_decode($payload, true, 512, JSON_THROW_ON_ERROR), $flavor);
            }
        }

        $samples = [];
        foreach ($literalRows as $row) {
            foreach (json_decode($row['payload'], true, 512, JSON_THROW_ON_ERROR) as $r) {
                $samples[$r[0]][] = $r[2];
            }
        }
        self::assertNotEmpty(array_filter($samples['string'] ?? [], static fn(string $s): bool => str_ends_with($s, "\u{2026}")),
            'the straddling literal is censused WITH the boundary-backed-off ellipsis, not dropped');
        self::assertNotEmpty(array_filter($samples['array'] ?? [], static fn(string $s): bool => str_contains($s, "\u{2026}")),
            'the cap-40 scalarText leg clipped mid-straddle and stayed clean');
    }

    public function testGenuinelyInvalidRowStillHitsTheCatchAll(): void
    {
        // Defense in depth: the miner clip fixes the SELF-INFLICTED
        // invalidity (raw-cut samples); a file whose literal bytes were
        // never valid UTF-8 keeps its historic fate — the payload
        // encode throws, the catch-all yields the one error row, the
        // file is discarded whole. Do not weaken this fallback.
        $garbage = "<?php \$q = '" . "\xFF\xFE" . str_repeat('Z', 40) . "';\n";
        file_put_contents($this->tmpDir . '/garbage.php', $garbage);
        file_put_contents($this->tmpDir . '/clean.php', "<?php \$k = 'clean_literal_copy';\n");

        $rows = $this->armedStream([
            $this->tmpDir . '/garbage.php',
            $this->tmpDir . '/clean.php',
        ]);

        $errors = array_values(array_filter($rows, static fn(array $r): bool => $r['type'] === 'error'));
        self::assertCount(1, $errors, 'the poison file still fails softly at the catch-all');
        self::assertSame($this->tmpDir . '/garbage.php', $errors[0]['file']);
        self::assertStringContainsString('Malformed UTF-8', $errors[0]['message'],
            'the refusal rides the JSON_THROW_ON_ERROR payload encode (catch-all still live)');

        foreach ($rows as $row) {
            // sh-27: the per-file envelope row is subject to the same
            // no-leak law as every other per-file row type.
            if (in_array($row['type'], ['mined', 'block', 'skipped', 'oversized', Framing::ROW_BLOCK_FILE], true)) {
                self::assertNotSame($this->tmpDir . '/garbage.php', $row['file'],
                    'buffer-and-discard: a discarded file leaks NO row');
            }
        }

        $cleanFile = $this->tmpDir . '/clean.php';
        $cleanLiteral = $this->minedRows(
            array_values(array_filter($rows, static fn(array $r): bool => ($r['file'] ?? '') === $cleanFile)),
            'literal',
        );
        self::assertNotEmpty($cleanLiteral, 'the clean neighbour still flows (per-file staging isolates the poison)');
    }

    public function testDefaultOffStreamStaysByteIdenticalUnderTheClipRewrite(): void
    {
        // The clip() bodies only run under armed flavors; a default run
        // must not notice this step at all — no demand-gated mined rows,
        // no new error arm (the MINE-E posture of every sibling test;
        // the unconditional 'stmtseq' base flavor may flow).
        file_put_contents($this->tmpDir . '/lit.php', "<?php \$v = '" . str_repeat('a', 118) . "\xC3\xA9x';\n");

        $rows = (new PreprocessWorker($this->config(), astDiskCache: false))
            ->process([$this->tmpDir . '/lit.php']);
        foreach ($rows as $row) {
            if ($row['type'] === 'mined') {
                self::assertSame('stmtseq', $row['flavor'],
                    'unarmed worker never enumerates the demand-gated flavors (belt)');
            }
            self::assertNotSame('error', $row['type'], 'the straddle file is healthy when unmined');
        }
    }
}
