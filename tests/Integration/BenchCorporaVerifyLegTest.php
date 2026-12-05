<?php

declare(strict_types=1);

namespace Phpdup\Tests\Integration;

use PHPUnit\Framework\TestCase;

/**
 * once-S165 / PD-BENCH-03 — end-to-end belt for the `--verify-only`
 * adjudicated leg (CI job `bench-corpora-verify`).
 *
 *  1. The leg PASSES at HEAD: the moved-on home-my-refactor bytes are
 *     handled by retirement (pin deleted, figures ranged until an
 *     optional owner refresh), not a forced re-pin — so a bare
 *     `php bench/corpora.php --verify-only` is green again and the
 *     run-all.sh loop can run (the exit-1 state the ruling closes).
 *  2. A future manifest drift fails the leg LOUD: a temp-root checkout
 *     whose [synthetic-fuzz] ground-truth pin does not match the
 *     committed manifest exits 1 with the named mismatch — subprocess,
 *     exact shipped code path, fresh-checkout shape (no planted tree).
 *
 * Subprocesses run bench/corpora.php verbatim; only a throwaway root
 * (dummy autoload + copied script + doctored pins) is written, never
 * the repo's bench trees or pin file.
 */
final class BenchCorporaVerifyLegTest extends TestCase
{
    private string $root;

    /** @var list<string> */
    private array $tmpRoots = [];

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2);
    }

    protected function tearDown(): void
    {
        foreach ($this->tmpRoots as $dir) {
            exec('rm -rf ' . escapeshellarg($dir));
        }
        $this->tmpRoots = [];
    }

    public function testVerifyOnlyLegPassesAtHead(): void
    {
        [$rc, $out] = $this->runPhp($this->root, 'bench/corpora.php --verify-only');

        self::assertSame(
            0,
            $rc,
            "once-S165 adjudicated leg must be green at HEAD (--verify-only); drift outside retirement is a loud failure. Output:\n{$out}"
        );
        self::assertStringNotContainsString('[fail]', $out);
        self::assertStringNotContainsString('[FAIL]', $out);
    }

    public function testManifestDriftFailsTheLegLoudOnACleanCheckout(): void
    {
        $root = sys_get_temp_dir() . '/s165-leg-' . bin2hex(random_bytes(5));
        $this->tmpRoots[] = $root;
        mkdir("{$root}/bench/corpora/synthetic-fuzz", 0o775, true);
        mkdir("{$root}/vendor", 0o775, true);

        // dummy autoload satisfies corpora.php's unconditional require;
        // the shipped script runs verbatim against doctored pins.
        file_put_contents("{$root}/vendor/autoload.php", "<?php\n");
        copy("{$this->root}/bench/corpora.php", "{$root}/bench/corpora.php");
        copy(
            "{$this->root}/bench/corpora/synthetic-fuzz/.ground-truth.json",
            "{$root}/bench/corpora/synthetic-fuzz/.ground-truth.json"
        );

        $pins          = (string) file_get_contents("{$this->root}/bench/corpus-pins.txt");
        $realGtSha     = hash_file('sha256', "{$root}/bench/corpora/synthetic-fuzz/.ground-truth.json");
        $mutatedGtSha  = ($realGtSha[0] === '0' ? '1' : '0') . substr($realGtSha, 1);
        $mutatedPins   = str_replace($realGtSha, $mutatedGtSha, $pins);
        self::assertNotSame($pins, $mutatedPins, 'mutation target (synthetic ground-truth-sha256) must be present in the pins file');
        file_put_contents("{$root}/bench/corpus-pins.txt", $mutatedPins);

        [$rc, $out] = $this->runPhp($root, 'bench/corpora.php --verify-only');

        self::assertSame(1, $rc, "a committed manifest drifting from its pin must exit 1. Output:\n{$out}");
        self::assertStringContainsString('synthetic ground-truth digest mismatch', $out);
        self::assertStringContainsString('planter drift vs committed truth', $out);
    }

    /** @return array{0:int,1:string} */
    private function runPhp(string $cwd, string $args): array
    {
        $out = [];
        $rc  = 0;
        exec('cd ' . escapeshellarg($cwd) . ' && php ' . $args . ' 2>&1', $out, $rc);
        return [$rc, implode("\n", $out)];
    }
}
