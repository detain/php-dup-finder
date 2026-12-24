<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit;

use Phpdup\Cli\Command;
use Phpdup\Server\Application;
use Phpdup\Util\ControlText;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * E-52 — "strip baked 'phpdup: ' prefixes from library strings": the law
 * is ONE house prefix per rendered surface, minted by the SURFACE. These
 * two crafts cover the CLI-analyze and SERVE legs; the audit-door leg (d)
 * rides AuditCommandTest and the TUI toast/panel leg (c) rides
 * PhpdupModelTest. A re-baked library string reddens all four.
 */
final class E52OnePrefixPerSurfaceTest extends TestCase
{
    /** The refusal grammar exactly as the door mints it at its throw site. */
    private static function mintRejectMessage(): string
    {
        try {
            ControlText::reject("evil\npath.php", 'TestSurface', 'member file path');
        } catch (\RuntimeException $e) {
            return $e->getMessage();
        }

        self::fail('the forge-byte door must refuse');
    }

    /**
     * Craft (a) — CLI analyze refusal: a reporter reject on a corpus with
     * a newline-named file reaches Command::execute() with NO catch over
     * the drive (RULING B1: the uncaught leg rides Symfony's throwable box
     * — framework chrome, never a house voice), so the propagated message
     * must be bare: strip-era proof that the bake is gone AND that the CLI
     * catch set neither swallows nor re-wears the message.
     */
    public function testCliAnalyzeReporterRejectPropagatesBareToTheFrameworkBox(): void
    {
        $dir = (string) realpath(sys_get_temp_dir()) . '/e52-cli-' . uniqid('corpus', true);
        mkdir($dir, 0o777, true);
        $body = <<<'PHP'
            <?php
            function sample_one($a, $b) {
                $x = $a + $b;
                $y = $x * 2;
                if ($y > 10) { $y -= 3; }
                return $y;
            }
            PHP;
        try {
            file_put_contents($dir . '/one.php', $body);
            file_put_contents($dir . '/two.php', str_replace('sample_one', 'sample_two', $body));
            file_put_contents($dir . "/three\nname.php", str_replace('sample_one', 'sample_three', $body));

            $command = new Command();
            $code = $command->run(new ArrayInput([
                'paths' => [$dir],
                '--plantuml' => $dir . '/out.puml',
                '--no-cache' => true,
                '--workers' => 1,
                '--min-block-size' => 4,
                '--min-impact' => 0,
            ]), new BufferedOutput());
            self::fail('the newline-named member must be refused before any write, exit=' . $code);
        } catch (\RuntimeException $e) {
            $message = $e->getMessage();
            $this->assertStringContainsString('refused to embed', $message);
            $this->assertSame(0, substr_count($message, 'phpdup: '), 'E-52/RULING B: the drive leg speaks bare into the framework box');
        } finally {
            foreach (glob($dir . '/*') ?: [] as $leftover) {
                @unlink($leftover);
            }
            @rmdir($dir);
        }
    }

    /**
     * Craft (b) — SERVE refusal: the wire error composer is the data plane
     * (Application's catch embeds the message into
     * 'internal analysis failure: …' for JSON). A CLI house prefix has
     * nothing to do on a machine surface — the pre-E-52 bake leaked it
     * mid-sentence into every served error body; post-strip the composer
     * output is prefix-free by construction.
     */
    public function testServeWireComposerNeverCarriesTheHousePrefix(): void
    {
        $redact = new \ReflectionMethod(Application::class, 'redactMessagePaths');
        $redact->setAccessible(true);

        $wire = 'internal analysis failure: ' . (string) $redact->invoke(null, self::mintRejectMessage());

        $this->assertStringContainsString('refused to embed', $wire, 'the refusal fact still rides the wire');
        $this->assertSame(0, substr_count($wire, 'phpdup: '), 'E-52: the serve data plane carries no CLI voice');
        $this->assertStringNotContainsString('phpdup: ' . 'phpdup', $wire);
    }
}
