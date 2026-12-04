<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Cli;

use Phpdup\Cli\Command;
use Phpdup\Cli\ServeCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * once-S26 (php-dup-finder-once-049).
 *
 * The CLI help surface used to carry internal roadmap jargon —
 * 'item 8.1'-style tracker references that point a --help reader at a
 * document they do not have. All of it is rephrased into the feature's
 * own words; this belt keeps it out:
 *
 * 1. The two help-surface sources (src/Cli/Command.php and
 *    src/Cli/ServeCommand.php) must contain zero /\bitem\s+\d+\.\d+/i
 *    matches over RAW bytes — no comment stripping, so descriptions
 *    AND internal comments are both held to the ban (the jargon was
 *    equally dead weight in either seat).
 * 2. The rendered `analyze --help` and `serve --help` output must
 *    carry no tracker reference either — the rendered leg guards the
 *    jargon sneaking back in through a concatenated constant — and
 *    doubles as the smoke pin that both help screens render.
 */
final class RoadmapJargonBeltTest extends TestCase
{
    /** @var list<string> */
    private const HELP_SURFACE_SOURCES = [
        __DIR__ . '/../../../src/Cli/Command.php',
        __DIR__ . '/../../../src/Cli/ServeCommand.php',
    ];

    /**
     * Broader than the once-049 acceptance grep (that one was lowercase
     * + single space): any case, any whitespace between the word and the
     * dotted number.
     */
    private const JARGON = '/\bitem\s+\d+\.\d+/i';

    public function testHelpSurfaceSourcesCarryNoTrackerReferences(): void
    {
        foreach (self::HELP_SURFACE_SOURCES as $path) {
            $bytes = @file_get_contents($path);
            self::assertIsString(
                $bytes,
                'the help-surface source ' . $path . ' must exist for the ban to mean anything',
            );
            $hits = self::jargonHits($bytes, $path);
            self::assertSame(
                [],
                $hits,
                'roadmap jargon (\'item N.N\' tracker reference) is banned from the CLI help surface; '
                    . 'rephrase the prose into the feature\'s own words. Offenders: '
                    . implode(' | ', $hits),
            );
        }
    }

    public function testRenderedAnalyzeHelpIsJargonFreeAndRenders(): void
    {
        $help = $this->renderHelp('analyze');
        self::assertStringContainsString('--symbols', $help, 'analyze help must still render its option table');
        self::assertSame(
            [],
            self::jargonHits($help, 'rendered `analyze --help`'),
            'no tracker reference may reach the rendered analyze help, from any source',
        );
    }

    public function testRenderedServeHelpIsJargonFreeAndRenders(): void
    {
        $help = $this->renderHelp('serve');
        self::assertStringContainsString('--mcp', $help, 'serve help must still render its option table');
        self::assertSame(
            [],
            self::jargonHits($help, 'rendered `serve --help`'),
            'no tracker reference may reach the rendered serve help, from any source',
        );
    }

    /**
     * Every 'item N.N' hit rendered as '<where>:<line>: <trimmed text>' —
     * a failure should name its offender, not just count it.
     *
     * @return list<string>
     */
    private static function jargonHits(string $content, string $where): array
    {
        if (preg_match_all(self::JARGON, $content) === 0) {
            return [];
        }
        $hits = [];
        foreach (preg_split('/\R/', $content) ?: [] as $number => $line) {
            if (preg_match(self::JARGON, $line) === 1) {
                $hits[] = $where . ':' . ($number + 1) . ': ' . trim($line);
            }
        }
        return $hits;
    }

    /**
     * In-process `phpdup <command> --help` through the real argv
     * tokenizer (auto-exit off) — same shape as SortHelpBeltTest's
     * runArgv, so the pin exercises the console renderer, not just the
     * option Definition.
     */
    private function renderHelp(string $command): string
    {
        $app = new Application('phpdup', '0.1.0');
        $app->setAutoExit(false);
        $app->add(new Command());
        $app->add(new ServeCommand());

        $output = new BufferedOutput();
        $exit = $app->run(new ArgvInput(['phpdup', $command, '--help']), $output);
        self::assertSame(0, $exit, '`' . $command . ' --help` must exit 0');

        return $output->fetch();
    }
}
