<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Tui;

use PHPUnit\Framework\TestCase;
use Phpdup\Tui\TuiRunner;
use SugarCraft\Cli\Theme;
use SugarCraft\Core\Util\ColorProfile;

/**
 * once-S64 (php-dup-finder-once-133): the TUI --theme DEFAULT ('ansi' —
 * what Command passes when nobody chose) honors the terminal colour
 * convention via sugar-core's shared ColorProfile::detect: NO_COLOR=1 or
 * TERM=dumb resolve it to Theme::plain(). The predicate itself lives only
 * in sugar-core (once-061 law: shared home); these pins lock the ROUTING
 * — which theme name consults the detector, and which outcomes the shared
 * convention order must produce on this side.
 *
 * Assertions are render-byte based: every theme slot is asked to render
 * 'x' and the escape-free shape of Theme::plain() is compared mechanically,
 * so no object-identity assumption rides on vendor internals.
 *
 * Each test pins the FULL environment ColorProfile::detect() reads
 * (defaultEnv() census) so ambient TERM/CI/force vars can never skew a
 * scenario in either direction; originals are restored in tearDown.
 */
final class TuiRunnerThemeDetectBeltTest extends TestCase
{
    /**
     * The exact keys ColorProfile::defaultEnv() snapshots
     * (vendor/sugarcraft/sugar-core/src/Util/ColorProfile.php).
     */
    private const DETECT_ENV_KEYS = [
        'NO_COLOR', 'CLICOLOR_FORCE', 'FORCE_COLOR',
        'TERM', 'COLORTERM', 'TERM_PROGRAM', 'WT_SESSION',
        'CI', 'GITHUB_ACTIONS', 'GITLAB_CI', 'BUILDKITE',
    ];

    /** @var array<string,string|false> */
    private array $envSaved = [];

    protected function tearDown(): void
    {
        foreach ($this->envSaved as $key => $value) {
            if ($value === false) {
                putenv($key); // no '=' — deletes the variable
            } else {
                putenv($key . '=' . $value);
            }
        }
        $this->envSaved = [];
        parent::tearDown();
    }

    /**
     * Set every detection key: present in $overrides → that value, absent →
     * unset. Fail loud on a key the detector never reads (typo guard —
     * silently ignoring it would fake a hermetic scenario).
     *
     * @param array<string,string> $overrides
     */
    private function pinDetectEnv(array $overrides): void
    {
        $unknown = array_diff_key($overrides, array_flip(self::DETECT_ENV_KEYS));
        if ($unknown !== []) {
            throw new \InvalidArgumentException(
                'pinDetectEnv() keys must be ColorProfile detection keys, got: ' . implode(',', $unknown)
            );
        }
        foreach (self::DETECT_ENV_KEYS as $key) {
            if (!array_key_exists($key, $this->envSaved)) {
                $this->envSaved[$key] = getenv($key);
            }
            $value = $overrides[$key] ?? null;
            if ($value === null) {
                putenv($key);
            } else {
                putenv($key . '=' . $value);
            }
        }
    }

    /** @return list<string> render('x') of every theme slot */
    private static function slotRenders(Theme $theme): array
    {
        return [
            $theme->success->render('x'),
            $theme->error->render('x'),
            $theme->warn->render('x'),
            $theme->info->render('x'),
            $theme->prompt->render('x'),
            $theme->accent->render('x'),
            $theme->muted->render('x'),
        ];
    }

    private static function emitsEscape(Theme $theme): bool
    {
        foreach (self::slotRenders($theme) as $rendered) {
            if (str_contains($rendered, "\e")) {
                return true;
            }
        }
        return false;
    }

    /** Non-vacuity: the baselines the equality pins below compare against. */
    public function testThemeBaselinesDifferInEscapeBytes(): void
    {
        $this->assertFalse(self::emitsEscape(Theme::plain()), 'plain baseline must be escape-free');
        $this->assertTrue(self::emitsEscape(Theme::ansi()), 'ansi baseline must emit SGR');
        $this->assertTrue(self::emitsEscape(Theme::dracula()), 'named presets must emit SGR');
    }

    /** The acceptance probe: NO_COLOR=1 TERM=dumb resolves the default to plain. */
    public function testNoColorOnDumbTerminalResolvesDefaultToPlain(): void
    {
        $this->pinDetectEnv(['NO_COLOR' => '1', 'TERM' => 'dumb']);
        // Shared-home sanity: the detector itself answers NoTty here.
        $this->assertSame(ColorProfile::NoTty, ColorProfile::detect(null, null));

        $this->assertSame(self::slotRenders(Theme::plain()), self::slotRenders(TuiRunner::resolveTheme('ansi')));
        $this->assertFalse(self::emitsEscape(TuiRunner::resolveTheme('ansi')));
    }

    /** NO_COLOR on a capable terminal still drops colour (Ascii tier). */
    public function testNoColorOutranksCapableTerminalAndColorterm(): void
    {
        $this->pinDetectEnv(['NO_COLOR' => '1', 'TERM' => 'xterm-256color', 'COLORTERM' => 'truecolor']);
        $this->assertSame(ColorProfile::Ascii, ColorProfile::detect(null, null));

        $this->assertSame(self::slotRenders(Theme::plain()), self::slotRenders(TuiRunner::resolveTheme('ansi')));
    }

    /** A dumb terminal alone (no NO_COLOR) also resolves the default to plain. */
    public function testDumbTerminalResolvesDefaultToPlain(): void
    {
        $this->pinDetectEnv(['TERM' => 'dumb']);
        $this->assertSame(ColorProfile::NoTty, ColorProfile::detect(null, null));

        $this->assertSame(self::slotRenders(Theme::plain()), self::slotRenders(TuiRunner::resolveTheme('ansi')));
    }

    /** FORCE_COLOR re-ranks the dumb terminal above NoTty — default keeps ansi. */
    public function testForceColorOverridesDumbTerminal(): void
    {
        $this->pinDetectEnv(['TERM' => 'dumb', 'FORCE_COLOR' => '1']);
        $this->assertSame(ColorProfile::TrueColor, ColorProfile::detect(null, null));

        $this->assertSame(self::slotRenders(Theme::ansi()), self::slotRenders(TuiRunner::resolveTheme('ansi')));
        $this->assertTrue(self::emitsEscape(TuiRunner::resolveTheme('ansi')));
    }

    /** A colour-capable terminal keeps the ansi default untouched. */
    public function testCapableTerminalKeepsAnsiDefault(): void
    {
        $this->pinDetectEnv(['TERM' => 'xterm-256color']);
        $this->assertTrue(ColorProfile::detect(null, null)->supportsAnsi());

        $this->assertSame(self::slotRenders(Theme::ansi()), self::slotRenders(TuiRunner::resolveTheme('ansi')));
        $this->assertTrue(self::emitsEscape(TuiRunner::resolveTheme('ansi')));
    }

    /** NO_COLOR="0" is falsy per the shared truthy() — colour survives. */
    public function testNoColorZeroIsNotTruthyAndKeepsAnsi(): void
    {
        $this->pinDetectEnv(['NO_COLOR' => '0', 'TERM' => 'xterm']);
        $this->assertNotSame(ColorProfile::Ascii, ColorProfile::detect(null, null));

        $this->assertSame(self::slotRenders(Theme::ansi()), self::slotRenders(TuiRunner::resolveTheme('ansi')));
    }

    /** Name matching stays case-insensitive through the new detection leg. */
    public function testUppercaseAnsiNameAlsoConsultsDetector(): void
    {
        $this->pinDetectEnv(['NO_COLOR' => '1', 'TERM' => 'dumb']);

        $this->assertSame(self::slotRenders(Theme::plain()), self::slotRenders(TuiRunner::resolveTheme('ANSI')));
    }

    /** An explicitly chosen named theme is never rewritten by detection. */
    public function testExplicitNamedThemeIsNeverDowngraded(): void
    {
        $this->pinDetectEnv(['NO_COLOR' => '1', 'TERM' => 'dumb']);

        $this->assertSame(self::slotRenders(Theme::dracula()), self::slotRenders(TuiRunner::resolveTheme('dracula')));
        $this->assertSame(self::slotRenders(Theme::charm()), self::slotRenders(TuiRunner::resolveTheme('charm')));
        $this->assertSame(self::slotRenders(Theme::nord()), self::slotRenders(TuiRunner::resolveTheme('nord')));
        $this->assertSame(
            self::slotRenders(Theme::catppuccin()),
            self::slotRenders(TuiRunner::resolveTheme('catppuccin'))
        );
    }

    /** --theme plain keeps its escape-free posture on a capable terminal too. */
    public function testPlainNameBypassesDetectorOnCapableTerminal(): void
    {
        $this->pinDetectEnv(['TERM' => 'xterm-256color']);

        $this->assertSame(self::slotRenders(Theme::plain()), self::slotRenders(TuiRunner::resolveTheme('plain')));
    }

    /**
     * The unknown-name API valve (pinned posture by TuiRunnerTest) is NOT
     * detection-gated: only the 'ansi' default consults the shared home.
     */
    public function testUnknownNameValveKeepsAnsiPostureUnderDumbEnv(): void
    {
        $this->pinDetectEnv(['NO_COLOR' => '1', 'TERM' => 'dumb']);

        $this->assertSame(self::slotRenders(Theme::ansi()), self::slotRenders(TuiRunner::resolveTheme('made-up')));
    }
}
