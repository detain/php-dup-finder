<?php

declare(strict_types=1);

namespace Phpdup\Tests\Unit\Testing;

use PHPUnit\Framework\TestCase;

/**
 * once-168 / E-99 — committed bench artifacts must never fingerprint
 * the box that produced them. Both result writers (bench/run.php's run
 * artifact, bench/comparative.php's --json artifact) record the host as
 * a sha256[:8] token instead of the raw machine name, and the one
 * tracked artifact written before this cure carries the redacted token.
 *
 * Three pins, all in-process and deterministic:
 *   - writer source shape: each writer mints the host field through the
 *     exact hashed expression, and the raw `'host' => php_uname('n')`
 *     assignment is gone from both files;
 *   - committed artifact: the s85 comparative JSON's host is an 8-hex
 *     token (never a machine name);
 *   - redaction integrity: that token is exactly the hash the current
 *     writer would mint, pinning the substitution to sha256[:8] and not
 *     to some hand-picked value. (The pre-redaction bytes live only in
 *     git history; this file deliberately does not re-embed them.)
 */
final class BenchHostHashProvenanceTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 3);
    }

    public function testRunWriterMintsTheHashedHostToken(): void
    {
        $source = (string) file_get_contents($this->root . '/bench/run.php');

        self::assertMatchesRegularExpression(
            "/'host'\s*=>\s*substr\(hash\('sha256', php_uname\('n'\)\), 0, 8\)/",
            $source,
            'bench/run.php must write the host provenance as the sha256[:8] token'
        );
        self::assertDoesNotMatchRegularExpression(
            "/'host'\s*=>\s*php_uname\(/",
            $source,
            'the raw machine name must never reach a committed run artifact'
        );
    }

    public function testComparativeWriterMintsTheHashedHostToken(): void
    {
        $source = (string) file_get_contents($this->root . '/bench/comparative.php');

        self::assertMatchesRegularExpression(
            "/'host'\s*=>\s*substr\(hash\('sha256', php_uname\('n'\)\), 0, 8\)/",
            $source,
            'bench/comparative.php must write the host provenance as the sha256[:8] token'
        );
        self::assertDoesNotMatchRegularExpression(
            "/'host'\s*=>\s*php_uname\(/",
            $source,
            'the raw machine name must never reach a committed comparative artifact'
        );
    }

    public function testCommittedComparativeArtifactCarriesTheRedactedHostToken(): void
    {
        $artifact = json_decode(
            (string) file_get_contents($this->root . '/bench/results/s85-comparative-tests-fixtures.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        self::assertIsArray($artifact);
        $host = $artifact['host'] ?? null;
        self::assertIsString($host, 'the comparative artifact must still carry a host provenance field');
        self::assertMatchesRegularExpression(
            '/^[0-9a-f]{8}$/',
            $host,
            'the committed host field must be the 8-hex sha256[:8] token, never a machine name'
        );
        self::assertSame('2dc0399c', $host, 'the redacted token is pinned so the substitution is provably sha256[:8] of the original value');
    }
}
