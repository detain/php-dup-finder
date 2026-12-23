<?php
declare(strict_types=1);

namespace Phpdup\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Phpdup\Census\CallProtocolRow;
use Phpdup\Census\CallSequenceCensus;
use Phpdup\Census\LiteralCensus;
use Phpdup\Cli\Config;
use Phpdup\Extraction\BlockExtractor;
use Phpdup\Pipeline\PipelineState;
use Phpdup\Pipeline\Stages\PreprocessStage;
use Phpdup\Pipeline\Stages\ScanningStage;
use Symfony\Component\Console\Output\NullOutput;

/**
 * E-06 (once-003 + once-035): the armed census ledger is invariant
 * under ingest order — serial AND forked worker-pool transport included.
 *
 * Two order leaks lived in the substrate the §5c shared-miner law says
 * must render byte-identical under permuted ingest:
 *
 *  1. LiteralCensus merged the per-(kind,hash) ROLE tables in arrival
 *     order (:261 insert / :309 mint) — the miner's own ksort is
 *     per-file, so one worker carrying only 'use' rows ahead of the
 *     declaring file spelled the rendered table [use, decl] instead of
 *     [decl, use]. Cure: rows() ksorts each table (SORT_STRING) at mint.
 *  2. CallSequenceCensus' arg_diff comparator broke its total order on
 *     mixed int/string token keys: array-key normalisation stores the
 *     miner's decimal-integer spellings as INT keys, and the tie leg
 *     compared spellings with PHP's smart comparison — "10" and "10.0"
 *     (or a forged "01" and "1") compare NUMERICALLY equal, so a
 *     same-count pair kept insertion order and forked ingest permuted
 *     the table (while an int token could also reach the JSON block as
 *     a NUMBER where the row contract says token: string). Cure:
 *     strval'd keys ordered count desc, then strcmp — never a tie.
 *
 * The permuted-ingest leg is the deterministic mutation pin: reverting
 * either sort flips it at a stable offset. The serial-vs-fork leg runs
 * the real pool over a tmp corpus (10 files — above the pool's
 * MIN_PARALLEL_ITEMS floor, so the fork transport is genuinely walked)
 * and asserts the whole rendered ledger — role tables AND arg_diff key
 * order — byte-for-byte.
 */
final class CensusArmSerialForkParityTest extends TestCase
{
    // ---- leg 1: the real pipeline, serial vs fork ----------------------

    public function testArmedCensusLedgerIsByteIdenticalSerialVsFork(): void
    {
        $dir = $this->writeCorpus();
        try {
            $serial = $this->ledger($this->runArmed($dir, 1));
            $fork   = $this->ledger($this->runArmed($dir, 2));

            // Non-vacuity: the corpus really armed both censuses and
            // really minted the tie seeds the finding classes named.
            $this->assertStringContainsString('"decl"', $serial, 'the role table must carry the const decl role');
            $this->assertStringContainsString('"use"', $serial, 'the role table must carry the const use role');
            $this->assertStringContainsString('send', $serial, 'the tied-window protocol must be in the ledger');
            $this->assertStringContainsString('10.0', $serial, 'the float spelling must ride the arg_diff table');

            $this->assertSame($serial, $fork,
                'the armed census ledger drifted between serial and forked ingest (E-06 determinism law)');
        } finally {
            $this->removeDirectory($dir);
        }
    }

    // ---- leg 2: deterministic permutation pins (mutation carriers) ----

    public function testPermutedIngestKeepsLiteralRoleTablesByteIdentical(): void
    {
        $render = static function (array $fileOrder): string {
            $census = new LiteralCensus();
            foreach ($fileOrder as $file) {
                $role  = $file === 'p.php' ? 'use' : 'decl';
                $line  = $file === 'p.php' ? 9 : 3;
                $rows  = [['const', sha1("NAME\1" . 'SPEED'), 'SPEED', $role, 1, [$line], 5]];
                $census->recordFileJson($file, json_encode($rows, JSON_THROW_ON_ERROR));
            }
            return json_encode(array_map(
                static fn($r): array => [$r->kind, $r->roles, $r->sites, $r->files], $census->rows(),
            ), JSON_THROW_ON_ERROR);
        };

        $forward = $render(['p.php', 'q.php']);
        $reverse = $render(['q.php', 'p.php']);
        self::assertSame($forward, $reverse,
            'role tables must not depend on which file ingested first (once-003)');

        // The canonical spelling itself: byte-ascending role keys.
        $decoded = json_decode($forward, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(
            [['const', ['decl' => 1, 'use' => 1], 2, 2]],
            $decoded,
        );
    }

    public function testPermutedIngestKeepsArgDiffTieByteIdentical(): void
    {
        $render = static function (array $fileOrder): string {
            $census = new CallSequenceCensus();
            foreach ($fileOrder as $file) {
                $token = $file === 'ten.php' ? '10' : '10.0';
                $payload = json_encode([[
                    'names'     => ['send', 'finish'],
                    'lines'     => [2, 3],
                    'args'      => [[$token], []],
                    'firstLine' => 2,
                    'lastLine'  => 3,
                ]], JSON_THROW_ON_ERROR);
                $census->recordFileJson($file, $payload);
            }
            return json_encode(array_map(
                static fn(CallProtocolRow $r): array => [$r->names, $r->sites, $r->files, $r->argDiff],
                $census->maximalRows(),
            ), JSON_THROW_ON_ERROR);
        };

        $forward = $render(['ten.php', 'float.php']);
        $reverse = $render(['float.php', 'ten.php']);
        self::assertSame($forward, $reverse,
            'the tied arg_diff value list must not depend on ingest order (once-035)');

        // The total order itself: equal counts (4 pins elsewhere, 1/1
        // here) break on the strcmp byte order of the SPELLINGS — "10"
        // is a strict prefix of "10.0", and both land as strings, never
        // as a JSON number riding a normalised int key.
        $decoded = json_decode($forward, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(
            [[['send', 'finish'], 2, 2, [[
                'slot'   => 0,
                'call'   => 'send',
                'values' => [['token' => '10', 'sites' => 1], ['token' => '10.0', 'sites' => 1]],
                'none'   => 0,
            ]]]],
            $decoded,
        );
    }

    // ---- corpus + harness ---------------------------------------------

    /**
     * Ten corpus files — above the WorkerPool MIN_PARALLEL_ITEMS floor,
     * so the workers:2 run genuinely forks (a sub-floor run would
     * silently serial-fall-back and vacuate the parity claim).
     */
    private function writeCorpus(): string
    {
        $dir = sys_get_temp_dir() . '/phpdup_e06_parity_' . uniqid('', true);
        mkdir($dir, 0o775, true);

        // Eight mining bodies: four mint send(10), four mint send(10.0)
        // at window slot 0 — equal support, tie on the spelling. Every
        // body also uses Throttle::SPEED so the const role table grows
        // across nine files while the decl only exists in the LAST one
        // in sorted order (the serial arrival spells [use, decl] before
        // the fix; a forked interleave can spell it [decl, use]).
        for ($i = 1; $i <= 8; $i++) {
            $value = $i % 2 === 1 ? '10' : '10.0';
            file_put_contents(sprintf('%s/a%02d.php', $dir, $i), <<<PHP
                <?php
                class Worker$i {
                    public function handle(string \$key): string {
                        \$r = send($value);
                        \$r = finish(\$r, Throttle::SPEED);
                        return strtolower(trim((string) \$r));
                    }
                }
                PHP);
        }
        file_put_contents($dir . '/a09.php', <<<'PHP'
            <?php
            class Throttle {
                const SPEED = 7;
                public function idle(): string {
                    return strtolower(trim(Throttle::SPEED));
                }
            }
            PHP);
        file_put_contents($dir . '/a10.php', <<<'PHP'
            <?php
            class Watcher {
                public function poll(): string {
                    return strtolower(trim(Throttle::SPEED));
                }
            }
            PHP);
        return $dir;
    }

    private function runArmed(string $dir, int $workers): PipelineState
    {
        $config = new Config(
            paths: [$dir],
            exclude: [],
            allowedKinds: [BlockExtractor::FRAGMENT_KIND, 'method'],
            idiomMining: true, // the 3.5 door requires the idiom leg; mint its lists too
            callSequence: true,
            literalCensus: true,
            workers: $workers,
            cacheDir: $dir . '/cache',
            incremental: false,
        );
        $state = new PipelineState($config);
        (new ScanningStage())->run($state, new NullOutput());
        (new PreprocessStage(useCache: false))->run($state, new NullOutput());
        return $state;
    }

    /**
     * The rendered answer the reporting lane consumes: JsonReporter
     * routes the call census through maximalRows() and the literal
     * census through rows(), so the ledger is exactly those two lists
     * with every order-sensitive field (roles, argDiff, locations).
     */
    private function ledger(PipelineState $state): string
    {
        $calls    = $state->sequenceIndex?->callCensus();
        $literals = $state->sequenceIndex?->literalCensus();
        $this->assertNotNull($calls, 'armed run must carry the call census');
        $this->assertNotNull($literals, 'armed run must carry the literal census');

        return json_encode([
            'calls' => array_map(
                static fn(CallProtocolRow $r): array =>
                    [$r->names, $r->length, $r->sites, $r->files, $r->locations, $r->argDiff],
                $calls->maximalRows(),
            ),
            'literal' => array_map(
                static fn($r): array =>
                    [$r->kind, $r->hash, $r->sample, $r->roles, $r->sites, $r->files, $r->locations],
                $literals->rows(),
            ),
            'gauge' => [$calls->sitesTotal(), $calls->windowCount(), $literals->sitesTotal(), $literals->entryCount()],
        ], JSON_THROW_ON_ERROR);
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
