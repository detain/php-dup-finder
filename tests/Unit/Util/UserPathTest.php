<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Util;

use PHPUnit\Framework\TestCase;
use Phpdup\Util\UserPath;

/**
 * engine-012: the stream-wrapper witness is a scheme at the START of the
 * value, never a `://` substring buried mid-path. A relative spelling that
 * merely contains `://` (`src/http://x/y.json`) must absolutize against the
 * cwd like any other relative value — under the retired str_contains screen
 * it escaped the join and reached stat/open verbatim, silently aiming the
 * I/O at a different tree than the one the user launched from.
 */
final class UserPathTest extends TestCase
{
    /**
     * Already-absolute spellings pass through byte-identical.
     *
     * @return array<string,array{string}>
     */
    public static function passThroughProvider(): array
    {
        return [
            'disabled sentinel'   => [''],
            'posix root'          => ['/etc/phpdup.json'],
            'UNC share'           => ['\\\\server\\share\\x'],
            'windows drive'       => ['C:\\proj\\src'],
            'windows drive fwd'   => ['C:/proj/src'],
            'phar uri'            => ['phar://app.phar/bin/x'],
            'file uri'            => ['file:///tmp/cfg.json'],
            'http uri'            => ['http://example.com/a'],
            'https uri'           => ['https://example.com/a'],
            'scheme with plus'    => ['git+ssh://host/repo.git'],
            'scheme with dots'    => ['my.scheme.v1+2://x'],
            'scheme with dashes'  => ['my-scheme://host/x'],
            'uppercase scheme'    => ['PHAR://A.B/x'],
            'short scheme lead'   => ['a://b/c://d'],
        ];
    }

    /** @dataProvider passThroughProvider */
    public function testAbsoluteSpellingsPassThroughByteIdentical(string $raw): void
    {
        self::assertSame($raw, UserPath::toAbsolute($raw));
    }

    /**
     * Relative spellings — including every one that contains `://` without a
     * leading scheme — join the cwd.
     *
     * @return array<string,array{string}>
     */
    public static function joinProvider(): array
    {
        return [
            'plain relative'        => ['.phpdup-cache'],
            'dot-slash relative'    => ['./cfg/phpdup.json'],
            'parent relative'       => ['../side/x.json'],
            'mid-string scheme'     => ['src/http://x/y.json'],
            'scheme-less witness'   => ['://bare/payload'],
            'space before scheme'   => ['http s://x/y'],
            'colon without slashes' => ['C:x'],
            'trailing colon'        => ['weird:name'],
        ];
    }

    /** @dataProvider joinProvider */
    public function testRelativeSpellingsAbsolutizeAgainstCwd(string $raw): void
    {
        $cwd = \getcwd();
        self::assertIsString($cwd, 'the suite runs with a resolvable cwd');

        self::assertSame(\rtrim($cwd, '/\\') . '/' . $raw, UserPath::toAbsolute($raw));
    }

    public function testMidStringSchemeIsTreatedAsRelativeEvenUnderDeepDirs(): void
    {
        $cwd = \getcwd();
        self::assertIsString($cwd);

        // The once-S189 C1 invariant the finding threatened: the value that
        // feeds stat/open is cwd-rooted, so the escape hatch `://` substring
        // must not mint a pseudo-absolute.
        $abs = UserPath::toAbsolute('reports/http://legacy/run.json');

        self::assertStringStartsWith(\rtrim($cwd, '/\\') . '/', $abs);
        self::assertStringEndsWith('reports/http://legacy/run.json', $abs);
    }
}
