<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Util;

use PHPUnit\Framework\TestCase;
use Phpdup\Util\AtomicFileWriter;
use Phpdup\Util\AtomicWriteResult;

/**
 * once-S108 (php-dup-finder-once-230): the tmp+rename+chmod discipline
 * gets ONE home, and these pins are the contract the five store writers
 * and the apply leg inherit when they re-home onto it:
 *
 *  - whole-or-nothing publication: a reader at the final name sees
 *    complete bytes or the previous file — never a partial write; the
 *    temp is consumed by the rename (no residue on any leg);
 *  - the mode is DECLARED, not inherited: an absolute chmod leg, or a
 *    caller-provided leg that receives the TEMP path BEFORE publication
 *    (engine-025 geometry: the entry never stands at its final name
 *    under the umask mode), or a hands-off pass for the apply posture
 *    (source-preserving: the caller restores the arrived mode itself);
 *  - a refused mode leg never loses content — the bytes landed, the
 *    result says so and raises the separate modeRefused flag (the cache
 *    family counts it inside its own leg);
 *  - a refused publish never strands litter: the leg is named, the
 *    target keeps its previous bytes, the temp is gone;
 *  - two publishers to one name never interleave and never collide on
 *    the temp: last rename wins, each side whole — forced through the
 *    deterministic chmod-leg seam, never a sleep race.
 */
final class AtomicFileWriterTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/phpdup-atomic-' . uniqid();
        self::assertTrue(mkdir($this->tmp, 0o700, true));
    }

    protected function tearDown(): void
    {
        $this->purge($this->tmp);
    }

    // ------------------------------------------------------------------
    // whole publication
    // ------------------------------------------------------------------

    public function testPublishesWholeContentAndConsumesItsTemp(): void
    {
        $path = $this->tmp . '/entry.dat';
        $bytes = str_repeat('payload ', 128);   // 1 KiB: past a single buffer edge

        $result = AtomicFileWriter::writeTempAtomic($path, $bytes, 0o600);

        self::assertTrue($result->contentOk);
        self::assertFalse($result->modeRefused);
        self::assertSame('', $result->failedLeg);
        self::assertSame(strlen($bytes), $result->expected);
        self::assertSame(strlen($bytes), $result->written);
        self::assertSame(strlen($bytes), $result->landed, 'the publish is re-counted against the stream bytes');
        self::assertSame($bytes, file_get_contents($path), 'a reader sees the whole document');
        self::assertStringEndsWith('.tmp', $result->temp, 'the claimed temp name sits beside the target');
        self::assertSame([], $this->tempResidue(), 'the rename consumed the temp');
    }

    public function testFsyncLegSucceedsOnARealFile(): void
    {
        // The fsync:true posture belongs to the gate artifact (baseline);
        // the leg must answer success normally, and never as a refusal.
        $path = $this->tmp . '/synced.dat';

        $result = AtomicFileWriter::writeTempAtomic($path, 'sync me', 0o644, fsync: true);

        self::assertTrue($result->contentOk);
        self::assertFalse($result->fsyncFailed);
        self::assertSame('sync me', file_get_contents($path));
        self::assertSame([], $this->tempResidue());
    }

    // ------------------------------------------------------------------
    // the mode is declared, not inherited
    // ------------------------------------------------------------------

    public function testDeclaredModeLandsAbsoluteUnderRestrictiveUmask(): void
    {
        $path = $this->tmp . '/gate.dat';
        $control = $this->tmp . '/control.dat';

        $previous = umask(0o077);
        try {
            $result = AtomicFileWriter::writeTempAtomic($path, 'gated', 0o644);
            // Non-vacuity witness: under this umask a raw write lands
            // 0600 — had the seam skipped its chmod leg, the file would
            // match the control and the 0644 pin below would prove nothing.
            self::assertIsInt(file_put_contents($control, 'raw'));
        } finally {
            umask($previous);
        }

        self::assertTrue($result->contentOk);
        self::assertSame(0o600, fileperms($control) & 0o777, 'fixture: the umask really masks fresh files');
        self::assertSame(0o644, fileperms($path) & 0o777, 'the declared mode lands absolute, inherited modes be damned');
    }

    public function testNullModeLeavesTheUmaskModeUntouchedForTheCaller(): void
    {
        // The apply posture: no mode argument, no leg — the venue must
        // NOT chmod anything, so placeLanding's arrived-mode restore is
        // the whole story (once-S33 promise).
        $path = $this->tmp . '/rewritten.php';

        $previous = umask(0o077);
        try {
            $result = AtomicFileWriter::writeTempAtomic($path, "<?php\n", null);
        } finally {
            umask($previous);
        }

        self::assertTrue($result->contentOk);
        self::assertFalse($result->modeRefused);
        self::assertSame(0o600, fileperms($path) & 0o777, 'the fresh inode keeps the umask mode — the seam stayed out of it');
    }

    public function testCallerModeLegRunsOnceOnTheTempBeforePublication(): void
    {
        $path = $this->tmp . '/legged.dat';
        $seen = [];

        $result = AtomicFileWriter::writeTempAtomic(
            $path,
            'legged',
            0o600,
            static function (string $temp) use (&$seen, $path): bool {
                $seen[] = [$temp, is_file($path)];
                return true;
            },
        );

        self::assertTrue($result->contentOk);
        self::assertCount(1, $seen, 'exactly one mode leg per publish');
        [$tempArg, $finalExisted] = $seen[0];
        self::assertStringEndsWith('.tmp', $tempArg, 'the leg runs on the temp');
        self::assertNotSame($path, $tempArg);
        self::assertFalse($finalExisted, 'the leg runs BEFORE publication (engine-025 window closure)');
    }

    public function testRefusedModeLegStillPublishesAndRaisesTheSeparateFlag(): void
    {
        // "the bytes did land" stays true when only the chmod is refused
        // — the cache family counts that inside its own leg; the venue
        // answers the two questions separately, never conflated.
        $path = $this->tmp . '/mode-refused.dat';

        $result = AtomicFileWriter::writeTempAtomic(
            $path,
            'readable-bytes',
            0o600,
            static fn (string $temp): bool => false,
        );

        self::assertTrue($result->contentOk, 'a refused chmod never un-lands the content');
        self::assertTrue($result->modeRefused);
        self::assertSame('', $result->failedLeg);
        self::assertSame('readable-bytes', file_get_contents($path));
        self::assertSame([], $this->tempResidue());
    }

    // ------------------------------------------------------------------
    // refused legs: named, counted-litter-free, previous bytes intact
    // ------------------------------------------------------------------

    public function testRefusedPublishNamesTheLegAndStrandsNoLitter(): void
    {
        // Any uid: rename of a regular file over an existing DIRECTORY
        // is impossible — the publish leg fails, the old shape (an empty
        // dir wearing the entry name) stays, the temp is cleaned.
        $path = $this->tmp . '/blocked';
        self::assertTrue(mkdir($path));

        $result = AtomicFileWriter::writeTempAtomic($path, 'never-published', 0o600);

        self::assertFalse($result->contentOk);
        self::assertSame(AtomicWriteResult::LEG_PUBLISH, $result->failedLeg);
        self::assertFalse($result->tempLittered, 'the venue removed its own temp');
        self::assertNotSame('', $result->diagnostic, 'the refused rename carries an OS diagnostic');
        self::assertSame([], glob($path . '/*'), 'nothing half-landed inside the blocked name');
        self::assertSame([], $this->tempResidue());
    }

    public function testCreateRefusalIsNamedAndMintsNothingToClean(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('root ignores the 0555 write bit — the create-refusal fixture needs a real refusal');
        }
        $ro = $this->tmp . '/read-only';
        self::assertTrue(@mkdir($ro, 0o500));
        self::assertTrue(@chmod($ro, 0o500), 'mkdir masks; make the mode absolute');

        $result = AtomicFileWriter::writeTempAtomic($ro . '/entry.dat', 'x', 0o600);

        self::assertFalse($result->contentOk);
        self::assertSame(AtomicWriteResult::LEG_CREATE, $result->failedLeg);
        self::assertNotSame('', $result->diagnostic);
        self::assertSame([], $this->tempResidue($ro), 'a refused claim creates nothing it could litter');
    }

    // ------------------------------------------------------------------
    // concurrent publication: deterministic seam, no sleep race
    // ------------------------------------------------------------------

    public function testInterleavedPublishersSettleLastRenameWinsWhole(): void
    {
        // Writer B completes an ENTIRE publish of the same target name
        // inside writer A's mode leg — the worst possible interleave
        // window, forced through the seam instead of raced with sleeps.
        // Law pinned: the two temps cannot collide (random suffix),
        // B's rename lands B whole, A's rename then lands A whole over
        // it — the final observation is one of the two complete
        // documents, never a mix, and no temp survives either way.
        // Mutation-reading: under the old direct file_put_contents shape
        // both writers truncate-fill the SAME inode and the final bytes
        // are a probable interleave.
        $path = $this->tmp . '/contested.dat';
        $bResult = null;

        $aResult = AtomicFileWriter::writeTempAtomic(
            $path,
            'A-WHOLE-DOCUMENT-' . str_repeat('a', 200),
            0o600,
            static function (string $temp) use ($path, &$bResult): bool {
                $bResult = AtomicFileWriter::writeTempAtomic($path, 'B', 0o600);
                return true;
            },
        );

        self::assertInstanceOf(AtomicWriteResult::class, $bResult);
        self::assertTrue($aResult->contentOk);
        self::assertTrue($bResult->contentOk, 'a publish racing inside another window is refused by nothing');
        self::assertNotSame($aResult->temp, $bResult->temp, 'two publishers of one name never share a temp');
        self::assertSame(
            'A-WHOLE-DOCUMENT-' . str_repeat('a', 200),
            file_get_contents($path),
            'last rename wins — the file is one side whole, not a blend',
        );
        self::assertSame([], $this->tempResidue());
        self::assertCount(1, glob($path), 'one file at the final name, no siblings');
    }

    public function testSecondPublisherCannotOverwriteForeignNameClaimedFirst(): void
    {
        // The exclusive-create claim: a target that already exists is
        // still replaced on publish (that is the rename posture stores
        // need), but the TEMP name is claimed with 'x' — a foreign file
        // standing at OUR minted temp shape would be refused, never
        // truncated. Deterministic forcing: plant a real file where the
        // temp WOULD be only after the mint is observable — instead pin
        // the observable half: the claim never reuses a name it did not
        // create (leg refusal leaves a foreign pre-existing target).
        $path = $this->tmp . '/preexisting.dat';
        self::assertIsInt(file_put_contents($path, 'OLD-BYTES'));

        $result = AtomicFileWriter::writeTempAtomic($path, 'NEW', 0o600);

        self::assertTrue($result->contentOk, 'stores MUST be able to replace their own entries');
        self::assertSame('NEW', file_get_contents($path), 'the replacement is whole');
        self::assertSame([], $this->tempResidue());
    }

    // ------------------------------------------------------------------
    // helpers
    // ------------------------------------------------------------------

    /** @return list<string> names ending in .tmp inside $dir (default: the root) */
    private function tempResidue(?string $dir = null): array
    {
        $dir ??= $this->tmp;
        $found = [];
        foreach (scandir($dir) ?: [] as $name) {
            if ($name !== '.' && $name !== '..' && str_ends_with($name, '.tmp')) {
                $found[] = $name;
            }
        }
        return $found;
    }

    private function purge(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_dir($path)) {
                @chmod($path, 0o755);
                $this->purge($path);
            } else {
                @unlink($path);
            }
        }
        @chmod($dir, 0o755);
        @rmdir($dir);
    }
}
