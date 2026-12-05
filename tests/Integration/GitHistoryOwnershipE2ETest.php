<?php
declare(strict_types=1);

namespace Phpdup\Tests\Integration;

use PHPUnit\Framework\TestCase;

/**
 * once-S190 acceptance pin — the blame DATA the --history pass already
 * computes becomes VISIBLE on the user routes over a fixture repo with
 * TWO AUTHORS:
 *
 *  - the CLI detail block names each member's last committed author;
 *  - the HTML cluster card carries the same Ownership section (escaped);
 *  - the JSON payload stays byte-faithful to the frozen cluster_history
 *    member shape (file/last_sha/last_date/lone): the authorship rides
 *    the human-side sidecar, NEVER the emitted rows — widening what is
 *    EMITTED for an existing key is a schema version event, and this
 *    step must not be one (output-S30 owns the 1.9 window).
 *
 * Harness laws mirrored from GitHistoryCorrelationE2ETest (the program's
 * proven git-fixture idiom): -C-anchored git calls with an explicit
 * scrubbed environment, GIT_*_DATE stamps for deterministic dates, fresh
 * cache_dir per run, stdin closed, wall-clock deadline, tmp tree removed.
 */
final class GitHistoryOwnershipE2ETest extends TestCase
{
    private const TIMEOUT_S = 120;

    private string $tmp;
    private string $repo;
    private int $base;

    protected function setUp(): void
    {
        if (!self::gitAvailable()) {
            self::markTestSkipped('git binary required for the ownership E2E');
        }
        $this->tmp  = sys_get_temp_dir() . '/phpdup_own_e2e_' . uniqid('', true);
        $this->repo = $this->tmp . '/repo';
        $this->base = time();
        mkdir($this->repo, 0o775, true);
        $this->buildFixture();
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tmp);
    }

    public function testTwoAuthorOwnershipSurfacesOnCliHtmlAndStaysOutOfJson(): void
    {
        $json = $this->tmp . '/armed.json';
        $html = $this->tmp . '/html';
        mkdir($html, 0o775, true);

        $run = $this->cli(['analyze', $this->repo, '--history', '--json', $json, '--html', $html], cacheTag: 'own');
        self::assertSame(0, $run['exit'], 'armed run must never fatal: ' . $run['combined']);

        // --- (1) CLI route: the detail block names both authors ---------
        self::assertStringContainsString('ownership — last committed author per member (git blame)', $run['out']);
        // Blame porcelain carries the author NAME on its `author` field
        // (the address rides `author-mail`, which BlameIndex correctly
        // does not fold in) — the surface shows the name, honestly.
        self::assertStringContainsString("a.php  Ann — {$this->day(40)}", $run['out']);
        self::assertStringContainsString("b.php  Bob — {$this->day(20)}", $run['out']);

        // --- (2) HTML route: the card carries the same, escaped ----------
        $pages = glob($html . '/cluster-*.html') ?: [];
        self::assertNotSame([], $pages);
        $owned = null;
        foreach ($pages as $page) {
            $bytes = (string)file_get_contents($page);
            if (strpos($bytes, '<h2>Ownership</h2>') !== false) {
                $owned = $bytes;
                break;
            }
        }
        self::assertNotNull($owned, 'some cluster card must carry the Ownership section');
        self::assertStringContainsString('<code>a.php</code> — Ann', $owned);
        self::assertStringContainsString('<code>b.php</code> — Bob', $owned);
        self::assertStringContainsString($this->day(40), $owned);
        self::assertStringContainsString('commit attribution, not provenance', $owned);

        // --- (3) JSON law: the emitted member shape did NOT widen --------
        $raw    = (string)file_get_contents($json);
        $report = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($report);
        $block = $report['summary']['cluster_history'] ?? null;
        self::assertIsArray($block, 'armed payload keeps its conditional summary key');

        $pair = null;
        foreach ($block['rows'] as $row) {
            $files = array_map(static fn(array $m): string => $m['file'], $row['members']);
            sort($files);
            if ($files === ['a.php', 'b.php']) {
                $pair = $row;
            }
        }
        self::assertNotNull($pair, 'the twin pair must be among the correlated rows');
        foreach ($pair['members'] as $member) {
            self::assertSame(
                ['file', 'last_sha', 'last_date', 'lone'],
                array_keys($member),
                'the frozen historyRowTypeName member shape must not gain an author key',
            );
        }

        self::assertFalse(strpos($raw, 'ownership'), 'the sidecar word itself never enters the payload');
        self::assertFalse(strpos($raw, 'Ann'), 'author names never enter the payload');
        self::assertFalse(strpos($raw, 'bob@example.com'), 'nor any author identity');
    }

    public function testUnarmedRouteStaysSilentAboutOwnership(): void
    {
        $run = $this->cli(['analyze', $this->repo, '--json', $this->tmp . '/plain.json'], cacheTag: 'plain');
        self::assertSame(0, $run['exit'], $run['combined']);

        self::assertStringNotContainsString('ownership', $run['out']);
        self::assertStringNotContainsString('Ann', $run['out']);
        $raw = (string)file_get_contents($this->tmp . '/plain.json');
        self::assertFalse(strpos($raw, 'cluster_history'), 'unarmed payload carries no history block at all');
        self::assertFalse(strpos($raw, 'Ann'));
    }

    // ------------------------------------------------------------------ fixture

    private function buildFixture(): void
    {
        $body = $this->arithBody();

        $this->git(['-c', 'init.defaultBranch=main', 'init', '-q', $this->repo]);
        $this->git(['config', 'commit.gpgsign', 'false']);

        // a.php last touched by Ann 40 days ago, b.php by Bob 20 days ago —
        // the LAST COMMIT per file is what the ownership surface shows.
        file_put_contents("{$this->repo}/a.php", $body);
        $this->git(['add', '-A'], daysAgo: 40, author: ['Ann', 'ann@example.com']);
        $this->git(['commit', '-q', '-m', 'Add compute_total'], daysAgo: 40, author: ['Ann', 'ann@example.com']);

        file_put_contents("{$this->repo}/b.php", $body);
        $this->git(['add', '-A'], daysAgo: 20, author: ['Bob', 'bob@example.com']);
        $this->git(['commit', '-q', '-m', 'Add the same total helper again'], daysAgo: 20, author: ['Bob', 'bob@example.com']);
    }

    private function arithBody(): string
    {
        return <<<'PHP'
            <?php
            function compute_total($items, $tax_rate) {
                $count = 0;
                $subtotal = 0.0;
                foreach ($items as $item) {
                    $count = $count + 1;
                    $price = $item['price'];
                    $qty = $item['qty'];
                    $line = $price * $qty;
                    $subtotal = $subtotal + $line;
                    if ($line > 50) {
                        $subtotal = $subtotal - ($line * 0.05);
                    }
                }
                $tax = $subtotal * $tax_rate;
                $total = $subtotal + $tax;
                if ($total > 100) {
                    $total = $total - 5;
                }
                if ($count > 10) {
                    $total = $total * 0.98;
                }
                return round($total, 2);
            }
            PHP . "\n";
    }

    private function day(int $daysAgo): string
    {
        return gmdate('Y-m-d', $this->base - $daysAgo * 86400);
    }

    /** @param list<string> $argv @param array{0:string,1:string}|null $author */
    private function git(array $argv, ?int $daysAgo = null, ?array $author = null): string
    {
        $env = $this->scrubGit(getenv());
        if ($daysAgo !== null) {
            $stamp = '@' . ($this->base - $daysAgo * 86400);
            $env['GIT_AUTHOR_DATE']    = $stamp;
            $env['GIT_COMMITTER_DATE'] = $stamp;
        }
        if ($author !== null) {
            // Name AND email for both roles: the blame author line renders
            // "Name <email>", and the committer identity must not leak a
            // parent-shell default into the fixture's second author.
            $env['GIT_AUTHOR_NAME']     = $author[0];
            $env['GIT_AUTHOR_EMAIL']    = $author[1];
            $env['GIT_COMMITTER_NAME']  = $author[0];
            $env['GIT_COMMITTER_EMAIL'] = $author[1];
        }
        // Belt law (E2T): every git call is -C-anchored — cwd is never
        // load-bearing.
        $proc = proc_open(
            array_merge(['git', '-C', $this->repo], $argv),
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->tmp,
            $env,
        );
        self::assertIsResource($proc, 'git child refused: ' . implode(' ', $argv));
        $out = (string)stream_get_contents($pipes[1]);
        $err = (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        self::assertSame(0, $code, 'git ' . implode(' ', $argv) . " => $code: $err");
        return trim($out);
    }

    /** @param array<string,string|false> $env @return array<string,string|false> */
    private function scrubGit(array $env): array
    {
        foreach (array_keys($env) as $key) {
            if (is_string($key) && strpos($key, 'GIT_') === 0) {
                unset($env[$key]);
            }
        }
        return $env;
    }

    // ------------------------------------------------------------------ CLI harness (E2T laws)

    /** @param list<string> $args */
    private function cli(array $args, string $cacheTag, float $timeout = self::TIMEOUT_S): array
    {
        $cfgPath  = $this->tmp . '/cfg-' . $cacheTag . '.json';
        $cacheDir = $this->tmp . '/cache-' . $cacheTag;
        mkdir($cacheDir, 0o775, true);
        // Fresh cache dir per phase (E2T law): a shared blame cache could
        // silently serve the previous run's answers to this pin.
        file_put_contents($cfgPath, (string)json_encode(['cache_dir' => $cacheDir]));

        $cmd  = array_merge([PHP_BINARY, self::repoRoot() . '/bin/phpdup'], $args, ['-c', $cfgPath]);
        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->tmp, $this->scrubGit(getenv()));

        self::assertIsResource($proc, 'proc_open refused ' . implode(' ', $cmd));
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $out      = '';
        $err      = '';
        $deadline = microtime(true) + $timeout;
        $outOpen  = true;
        $errOpen  = true;
        while ($outOpen || $errOpen) {
            $read = array_filter([$outOpen ? $pipes[1] : null, $errOpen ? $pipes[2] : null]);
            $w = $e = null;
            if ($read !== [] && stream_select($read, $w, $e, 1) > 0) {
                foreach ($read as $stream) {
                    $chunk = fread($stream, 65536);
                    if ($stream === $pipes[1]) {
                        $out .= $chunk === false ? '' : $chunk;
                    } else {
                        $err .= $chunk === false ? '' : $chunk;
                    }
                }
            }
            if (microtime(true) > $deadline) {
                proc_terminate($proc, 9);
                self::fail(sprintf('phpdup child timed out after %.0fs: %s', $timeout, implode(' ', $args)));
            }
            if (@feof($pipes[1])) {
                $outOpen = false;
            }
            if (@feof($pipes[2])) {
                $errOpen = false;
            }
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($proc);

        return ['exit' => $exit, 'out' => $out, 'err' => $err, 'combined' => $out . $err];
    }

    private static function gitAvailable(): bool
    {
        $proc = @proc_open(['git', '--version'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $p);
        if (!is_resource($proc)) {
            return false;
        }
        $out = (string)stream_get_contents($p[1]);
        fclose($p[1]);
        fclose($p[2]);

        return proc_close($proc) === 0 && strpos($out, 'git version') === 0;
    }

    private static function repoRoot(): string
    {
        $dir = __DIR__;
        for ($i = 0; $i < 8; $i++) {
            if (is_file($dir . '/bin/phpdup')) {
                return $dir;
            }
            $dir = dirname($dir);
        }
        throw new \RuntimeException('cannot locate repo root from ' . __DIR__);
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::CURRENT_AS_PATHNAME),
            \RecursiveIteratorIterator::CHILD_FIRST,
        ) as $entry) {
            if (is_link($entry) || is_file($entry)) {
                @unlink($entry);
            } elseif (is_dir($entry)) {
                @rmdir($entry);
            }
        }
        @rmdir($dir);
    }
}
