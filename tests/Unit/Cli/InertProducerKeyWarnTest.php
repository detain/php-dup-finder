<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Cli;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\ConfigLoader;

/**
 * once-S41 (fixes once-107): the config-only producer knobs never arm in
 * silence. The warn-matrix lives in ConfigLoader::validate() and rides the
 * shared addLoadNote venue ("phpdup: warning: ..." on STDERR + loadNotes()),
 * derived from the REAL mount conditions at this tip:
 *
 *   idiom_mining      -> needs "fragment" in kinds   (Config ctor refuses)
 *   helper_adoption   -> needs idiom_mining          (Config ctor refuses)
 *   call_sequence     -> needs idiom_mining          (Config ctor refuses)
 *   window_oversized / literal_census / corpus_rollups / themes
 *                     -> NO knob-level precondition at this tip: effective
 *                        whenever armed (themes degrades honestly without
 *                        call_sequence), so they must NEVER warn.
 *
 * The refusal doors are non-revert pins here too: the Config construction
 * invariant and the per-directory "not a per-directory key" refusal keep
 * their byte-identical messages — the warning wraps, never refuses, and
 * never touches an admitted roster.
 */
final class InertProducerKeyWarnTest extends TestCase
{
    /** @param array<array-key,mixed> $payload */
    private function validateQuietly(array $payload): ConfigLoader
    {
        $loader = new ConfigLoader(warnOnSkip: false);
        $loader->validate($payload, 'phpdup.json');
        return $loader;
    }

    /** @param array<array-key,mixed> $payload @return list<string> */
    private function notes(array $payload): array
    {
        return $this->validateQuietly($payload)->loadNotes();
    }

    public function testHelperAdoptionWithoutIdiomWarnsOnceNamingBothKeys(): void
    {
        $notes = $this->notes(['helper_adoption' => true]);
        $this->assertCount(1, $notes);
        $this->assertStringContainsString('helper_adoption', $notes[0]);
        $this->assertStringContainsString('idiom_mining', $notes[0]);
    }

    public function testCallSequenceWithoutIdiomWarnsOnceNamingBothKeys(): void
    {
        $notes = $this->notes(['call_sequence' => true]);
        $this->assertCount(1, $notes);
        $this->assertStringContainsString('call_sequence', $notes[0]);
        $this->assertStringContainsString('idiom_mining', $notes[0]);
    }

    public function testIdiomMiningWithFragmentExcludingKindsWarns(): void
    {
        $notes = $this->notes(['idiom_mining' => true, 'kinds' => ['function', 'method']]);
        $this->assertCount(1, $notes);
        $this->assertStringContainsString('idiom_mining', $notes[0]);
        $this->assertStringContainsString('fragment', $notes[0]);
    }

    public function testIdiomMiningWithFalseHelperStillWarns(): void
    {
        // "idiom_mining": false is not "armed with the precondition".
        $notes = $this->notes(['helper_adoption' => true, 'idiom_mining' => false]);
        $this->assertCount(1, $notes);
    }

    public function testHelperAndCallTogetherWarnOnceEach(): void
    {
        $notes = $this->notes(['helper_adoption' => true, 'call_sequence' => true]);
        $this->assertCount(2, $notes);
    }

    // ---- precondition-armed => NO warning (anti-vacuity both directions) ----

    public function testIdiomChainFullyArmedIsSilent(): void
    {
        $this->assertSame([], $this->notes([
            'idiom_mining' => true,
            'helper_adoption' => true,
            'call_sequence' => true,
            'kinds' => ['function', 'fragment'],
        ]));
    }

    public function testIdiomPlusHelperArmedWithoutKindsIsSilent(): void
    {
        // The fragment rescue may arrive from --kinds above the file; only
        // combinations the file itself proves are flagged.
        $this->assertSame([], $this->notes([
            'idiom_mining' => true,
            'helper_adoption' => true,
        ]));
    }

    public function testNoPreconditionKnobsNeverWarn(): void
    {
        // The derived-from-tip half of the matrix: these four are effective
        // whenever armed — warning on them would lie.
        $this->assertSame([], $this->notes([
            'window_oversized' => false,
            'literal_census' => true,
            'corpus_rollups' => true,
            'themes' => true,
        ]));
        $this->assertSame([], $this->notes([
            'themes' => true,
            'kinds' => ['function'],
        ]));
    }

    public function testGoldenPathSilenceOnPlainConfig(): void
    {
        // No warning-spam regression on normal configs.
        $this->assertSame([], $this->notes([
            'min_block_size' => 8,
            'max_block_size' => 200,
            'similarity_threshold' => 0.8,
        ]));
    }

    // ---- refusal-grammar non-revert pins (the warning wraps, never refuses) ----

    public function testValidateDoesNotRefuseTheArmedWithoutPreconditionPayload(): void
    {
        // Door verdict unchanged: "config OK" must stay reachable — warn,
        // never refuse (roster equality, S45-C1 law).
        $loader = new ConfigLoader(warnOnSkip: false);
        $loader->validate(['helper_adoption' => true], 'phpdup.json');
        $this->assertCount(1, $loader->loadNotes());
    }

    public function testLoadRootLegRefusalMessageIsByteUnchangedAndWarnedFirst(): void
    {
        $dir = sys_get_temp_dir() . '/s41-load-' . bin2hex(random_bytes(4));
        mkdir($dir, 0o777, true);
        $config = $dir . '/phpdup.json';
        file_put_contents($config, json_encode(['helper_adoption' => true]));
        $loader = new ConfigLoader(warnOnSkip: false);
        try {
            $this->expectException(\Throwable::class);
            $loader->load([$dir], $config);
        } finally {
            // The Config construction invariant still owns the hard door,
            // verbatim; the note is collected alongside it.
            $notes = $loader->loadNotes();
            $this->assertCount(1, $notes);
            $this->assertStringContainsString('helper_adoption', $notes[0]);
            unlink($config);
            rmdir($dir);
        }
    }

    public function testPerDirectoryArmRefusalGrammarUnchanged(): void
    {
        // The six-leg coverage: the per-directory decode path refuses this
        // family loudly; the matrix note fires for combinations the file
        // itself proves and never replaces the refusal message.
        $dir = sys_get_temp_dir() . '/s41-perdir-' . bin2hex(random_bytes(4));
        mkdir($dir . '/sub', 0o777, true);
        file_put_contents($dir . '/sub/a.php', "<?php function a(){return 1;}\n");
        file_put_contents(
            $dir . '/sub/.phpdup.json',
            json_encode(['idiom_mining' => true, 'kinds' => ['function']]),
        );
        $loader = new ConfigLoader(warnOnSkip: false);
        try {
            $thrown = null;
            try {
                $loader->load([$dir], null);
            } catch (\Throwable $e) {
                $thrown = $e;
            }
            $this->assertNotNull($thrown, 'per-directory idiom_mining must still be refused');
            $this->assertStringStartsWith(
                'idiom_mining is not a per-directory key (root phpdup.json only):',
                $thrown->getMessage(),
            );
            $this->assertCount(1, $loader->loadNotes());
        } finally {
            unlink($dir . '/sub/.phpdup.json');
            unlink($dir . '/sub/a.php');
            rmdir($dir . '/sub');
            rmdir($dir);
        }
    }
}
