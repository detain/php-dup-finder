<?php
declare(strict_types=1);

namespace Phpdup\Tests\Integration\Git;

use Phpdup\Git\HistoryCache;
use Phpdup\Parsing\AstCache;
use PHPUnit\Framework\TestCase;

/**
 * roster-S37 (fixes roster-024) — the cache-trust discipline on the
 * HistoryCache replay doors. Three doors, pinned BOTH directions (an
 * armed refusal that also killed warm hits would be over-refusal, not
 * security; a fence that never fires is the vacuity class):
 *
 *  1. POSTURE: the read doors consult AstCache::refusesInRootCacheReads()
 *     — the ONE process-wide engine-006 seam. The default cache dir is
 *     in-tree, so a cloned repo ships its sidecar; while armed, even a
 *     byte-valid genuine entry misses, writes still land (AstCache's law:
 *     a cold run repopulates correct bytes), and re-disarming restores —
 *     the posture is per-run, never a cache kill switch. (Idiom and
 *     differential mirrored from tests/Unit/Parsing/AstCacheTest.php.)
 *  2. FS DOCTRINE: the root rides EnforcesPrivateCacheDir (link refuse,
 *     mint-at-0700, strip-or-switch-off), the history subtree the same
 *     verdict per level, and no door follows a symlink at the history
 *     dir, a payload dir, the blob, the entry name or the temp name.
 *     Blob mode is captured INSIDE the write→rename window: 0600 is
 *     established before the final name ever exists.
 *  3. REPLAY FENCE: keys are asserted against the domain blameKey()/
 *     logKey() actually mint at tip — re-derived, NOT the plan's stale
 *     '{8}-{40,64}' cite (the blame digest is hash('sha256'), always 64;
 *     the log leg is a DECIMAL cutoff day, never hex) — and every sha
 *     field to the roster-S31 law {40,64} hex, all-zero refused as git's
 *     uncommitted marker (the phantom 'Not Committed Yet' commit the
 *     recent_lone_fix fabrication rides; capture refuses it, so replay
 *     must not re-admit it). The verdict TEXT (a subject claiming 'fix')
 *     stays byte-exact payload by the roster-S30 law — it is inert data
 *     downstream; the FENCE polices identity/shape, never wording.
 *     Every out-of-domain row is ignored AND named in replayNotes().
 */
final class HistoryCacheReplayFenceTest extends TestCase
{
    /** A 40-hex commit sha (sha1 repo width). */
    private const HEX40 = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    /** A 64-hex commit sha (sha256 repo width) — the roster-S31 producer. */
    private const HEX64 = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';

    /** git's null sha at sha1 width — in shape, OUT of the mint (value). */
    private const ZERO40 = '0000000000000000000000000000000000000000';

    /** sha1('') — the content hash these fixtures bind blame entries to. */
    private const CONTENT = 'da39a3ee5e6b4b0d3255bfef95601890afd80709';

    private const SINCE = 1_700_000_000;

    private string $dir;
    private string $cacheBase;

    protected function setUp(): void
    {
        AstCache::refuseInRootCacheReads(false); // never inherit an ambient arm
        $this->dir       = sys_get_temp_dir() . '/phpdup_s37_' . uniqid('t', true);
        $this->cacheBase = $this->dir . '/cache';
        mkdir($this->cacheBase, 0o775, true);
    }

    protected function tearDown(): void
    {
        AstCache::refuseInRootCacheReads(false); // never leak an arm outward
        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::CURRENT_AS_PATHNAME),
            \RecursiveIteratorIterator::CHILD_FIRST,
        ) as $entry) {
            if (is_link($entry) || is_file($entry)) {
                @unlink($entry);
            } elseif (is_dir($entry)) {
                @rmdir($entry);
            }
        }
        @rmdir($this->dir);
    }

    /** @param list<array{start: int, count: int, sha: string|null}> $runs @param array<string, array{author: string, time: int, msg: string}> $commits */
    private function plantBlame(string $key, string $head, array $runs, array $commits): void
    {
        $file = $this->cacheBase . '/history/blame/' . $key . '.json';
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0o700, true);
        }
        self::assertIsInt(file_put_contents($file, json_encode([
            'v'       => 2,
            'head'    => $head,
            'rel'     => 'src/M.php',
            'content' => self::CONTENT,
            'runs'    => $runs,
            'commits' => $commits,
            'previous' => [],
        ], JSON_UNESCAPED_SLASHES) ?: ''));
    }

    /** @param list<array{0: string, 1: int, 2: string, 3: list<string>}> $records */
    private function plantLog(string $key, string $head, array $records): void
    {
        $file = $this->cacheBase . '/history/log/' . $key . '.json';
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0o700, true);
        }
        self::assertIsInt(file_put_contents($file, json_encode([
            'v'       => 2,
            'head'    => $head,
            'since'   => self::SINCE,
            'records' => $records,
        ], JSON_UNESCAPED_SLASHES) ?: ''));
    }

    private function storeGenuine(HistoryCache $cache, string $head): array
    {
        $blameKey = $cache->blameKey($head, '/p/M.php');
        $logKey   = $cache->logKey($head, self::SINCE);
        $cache->storeBlame($blameKey, $head, 'src/M.php', self::CONTENT, [['start' => 1, 'count' => 1, 'sha' => self::HEX40]], [self::HEX40 => ['author' => 'A', 'time' => 3, 'msg' => 'm']], []);
        $cache->storeLog($logKey, $head, self::SINCE, [['sha' => self::HEX40, 'time' => 1_700_000_600, 'subject' => 'fix: the twin', 'files' => ['src/M.php']]]);
        return [$blameKey, $logKey];
    }

    /** @param list<string> $notes */
    private function assertNoteNames(array $notes, string $needle, string $message): void
    {
        foreach ($notes as $note) {
            if (str_contains($note, $needle)) {
                return;
            }
        }
        self::fail($message . ' — notes were: ' . var_export($notes, true));
    }

    // ------------------------------------------------------------------ door 1: posture

    public function testArmedPostureRefusesEvenGenuineReplaysAndUnarmedWarms(): void
    {
        // Positive control FIRST: unarmed, the genuine entries warm.
        $cache = new HistoryCache($this->cacheBase);
        $head  = self::HEX40;
        [$blameKey, $logKey] = $this->storeGenuine($cache, $head);
        self::assertNotNull($cache->loadBlame($blameKey, $head, 'src/M.php', self::CONTENT), 'unarmed warm hit must survive the fences');
        self::assertNotNull($cache->loadLog($logKey, $head, self::SINCE), 'unarmed log hit must survive the fences');

        // Armed (the in-root clone posture): the SAME genuine bytes miss —
        // this is the decoy gate family, read refused BEFORE touching.
        AstCache::refuseInRootCacheReads(true);
        self::assertNull($cache->loadBlame($blameKey, $head, 'src/M.php', self::CONTENT), 'armed posture must refuse replay even of genuine entries');
        self::assertNull($cache->loadLog($logKey, $head, self::SINCE), 'armed posture covers the log door too');
        $this->assertNoteNames($cache->replayNotes(), 'replay refused by armed trust posture', 'refusals must be NAMED, never silent');

        // Writes are NOT gated (AstCache's law): a cold run repopulates.
        $other = new HistoryCache($this->cacheBase);
        [$extraKey] = $this->storeGenuine($other, self::HEX64);
        self::assertFileExists($this->cacheBase . '/history/blame/' . $extraKey . '.json', 'store must still land while armed');

        // Re-disarm: nothing was voided — both honest entries answer.
        AstCache::refuseInRootCacheReads(false);
        self::assertNotNull($cache->loadBlame($blameKey, $head, 'src/M.php', self::CONTENT), 'the posture is per-run, never a cache kill switch');
        self::assertNotNull($cache->loadLog($logKey, $head, self::SINCE), 'log leg: same per-run law');
    }

    // ------------------------------------------------------------------ door 3: key fences

    public function testBlameKeyFenceRefusesOutOfDomainNamesAndNotesThem(): void
    {
        $cache = new HistoryCache($this->cacheBase);
        $head  = self::HEX40;
        [$blameKey] = $this->storeGenuine($cache, $head);

        $forged = [
            's89headd-' . str_repeat('0', 64),                      // non-hex head8 leg (the CacheModeFailure write-shape)
            substr($head, 0, 8) . '-' . str_repeat('0a', 20),       // the plan's stale {40} digest leg — sha256 digests are 64
            '../../etc/passwd',                                      // traversal shape: never even assembled into a path
            strtoupper($blameKey),                                   // git hex is lowercase; uppercase is hand-planted
            $blameKey . '.tmp',                                      // the litter-suffix name as an ENTRY name
        ];
        foreach ($forged as $key) {
            self::assertNull($cache->loadBlame($key, $head, 'src/M.php', self::CONTENT), 'key outside the mint domain must miss: ' . $key);
        }
        $this->assertNoteNames($cache->replayNotes(), 'blame key outside the mint domain', 'ignored rows must be NAMED');
        self::assertNotNull($cache->loadBlame($blameKey, $head, 'src/M.php', self::CONTENT), 'a refusal must never switch the instance off — the genuine key still warms');
    }

    public function testLogKeyFenceRefusesTheHexLegAndWarmsTheDecimalMint(): void
    {
        $cache = new HistoryCache($this->cacheBase);
        $head  = self::HEX40;
        [, $logKey] = $this->storeGenuine($cache, $head);
        self::assertSame($logKey, substr($head, 0, 8) . '-' . self::SINCE, 'the decimal-cutoff mint is the domain the fence must warm');

        // The mint leg is DECIMAL; a hex digest there is the stale plan
        // cite turned into a plant — out of domain, named, ignored.
        self::assertNull($cache->loadLog(substr($head, 0, 8) . '-' . str_repeat('ab', 20), $head, self::SINCE), 'a hex since-leg is not a minted log key');
        self::assertNull($cache->loadLog('-' . self::SINCE, $head, self::SINCE), 'an empty head8 leg is not a minted log key');
        $this->assertNoteNames($cache->replayNotes(), 'log key outside the mint domain', 'ignored log rows must be NAMED');
        self::assertNotNull($cache->loadLog($logKey, $head, self::SINCE), 'the decimal mint stays warm');
    }

    // ------------------------------------------------------------------ door 3: field fences

    public function testFieldFenceReforgesTheRecentLoneFixFabricationShapeAndHoldsGenuineWidths(): void
    {
        $cache = new HistoryCache($this->cacheBase);
        $head  = self::HEX40;
        [$blameKey] = $this->storeGenuine($cache, $head);

        // (a) a line value that is not a commit sha at all
        $this->plantBlame('deadbeef-' . str_repeat('1', 64), $head, [['start' => 1, 'count' => 1, 'sha' => 'not-a-sha']], []);
        self::assertNull($cache->loadBlame('deadbeef-' . str_repeat('1', 64), $head, 'src/M.php', self::CONTENT));

        // (b) too-short sha (39 hex) — below git's fixed widths
        $this->plantBlame('deadbee1-' . str_repeat('2', 64), $head, [['start' => 1, 'count' => 1, 'sha' => str_repeat('a', 39)]], []);
        self::assertNull($cache->loadBlame('deadbee1-' . str_repeat('2', 64), $head, 'src/M.php', self::CONTENT));

        // (c) 65+ hex — the roster-S31 refusal, replay door
        $this->plantBlame('deadbee2-' . str_repeat('3', 64), $head, [['start' => 1, 'count' => 1, 'sha' => self::HEX40]], [str_repeat('a', 65) => ['author' => 'A', 'time' => 3, 'msg' => 'm']]);
        self::assertNull($cache->loadBlame('deadbee2-' . str_repeat('3', 64), $head, 'src/M.php', self::CONTENT));

        // (d) THE FORGERY: a line claimed by git's all-zero null sha —
        // capture maps it to null (BlameIndex::isNullSha), so a payload
        // that STORES it is not written by this pipeline. This is the
        // phantom 'Not Committed Yet' commit that manufactures the
        // recent_lone_fix verdict from working-tree bytes.
        $this->plantBlame('deadbee3-' . str_repeat('4', 64), $head, [['start' => 1, 'count' => 1, 'sha' => self::ZERO40]], [self::ZERO40 => ['author' => 'Not Committed Yet', 'time' => time() + 86400, 'msg' => 'fix: everything']]);
        self::assertNull(
            $cache->loadBlame('deadbee3-' . str_repeat('4', 64), $head, 'src/M.php', self::CONTENT),
            'the zero-sha forgery that fabricates recent_lone_fix must never replay',
        );

        // (e) genuine 64-hex (sha256 repo) and 40-hex fields stay WARM —
        // the S31 width law, no over-refusal.
        $this->plantBlame('deadbee4-' . str_repeat('5', 64), $head, [['start' => 1, 'count' => 1, 'sha' => self::HEX64], ['start' => 2, 'count' => 1, 'sha' => null]], [self::HEX64 => ['author' => 'Alice', 'time' => 3, 'msg' => 'm']]);
        self::assertNotNull($cache->loadBlame('deadbee4-' . str_repeat('5', 64), $head, 'src/M.php', self::CONTENT), 'a sha256-width row is a real producer — it must warm');

        $notes = $cache->replayNotes();
        $this->assertNoteNames($notes, 'blame line sha out of domain', 'field refusals must be NAMED');
        $this->assertNoteNames($notes, 'blame commit key out of domain', 'commit-key refusals must be NAMED');
        self::assertNotNull($cache->loadBlame($blameKey, $head, 'src/M.php', self::CONTENT), 'the genuine entry answers through every forged neighbour');
    }

    public function testLogFieldFenceRefusesTheZeroShaRecordAndWarmsBothWidths(): void
    {
        $cache = new HistoryCache($this->cacheBase);
        $head  = self::HEX40;
        [, $logKey] = $this->storeGenuine($cache, $head);

        $this->plantLog('deadbee5-' . self::SINCE, $head, [[self::ZERO40, 1_700_000_600, 'fix: lone', ['src/M.php']]]);
        self::assertNull($cache->loadLog('deadbee5-' . self::SINCE, $head, self::SINCE), 'a record keyed by the null sha is not log porcelain');

        $this->plantLog('deadbee6-' . self::SINCE, $head, [[self::HEX64, 1_700_000_600, 'seed', ['a.php']]]);
        self::assertNotNull($cache->loadLog('deadbee6-' . self::SINCE, $head, self::SINCE), 'the 64-hex width must warm (S31 law at the replay door)');

        $this->assertNoteNames($cache->replayNotes(), 'log record sha out of domain', 'ignored log fields must be NAMED');
        self::assertNotNull($cache->loadLog($logKey, $head, self::SINCE), 'genuine log replay untouched by the fences');
    }

    // ------------------------------------------------------------------ door 2: fs doctrine

    public function testSymlinkedBlobIsRefusedOnReadWhereTheSameBytesAsARegularFileServe(): void
    {
        $cache = new HistoryCache($this->cacheBase);
        $head  = self::HEX40;
        [$blameKey] = $this->storeGenuine($cache, $head);

        // Swap the published entry for a LINK pointing at a byte-valid
        // poison (same envelope, a different commit identity). The
        // differential proves the refusal is the link, not the content:
        $blob     = $this->cacheBase . '/history/blame/' . $blameKey . '.json';
        $poisonKey = 'deadbee7-' . str_repeat('8', 64);
        $this->plantBlame($poisonKey, $head, [['start' => 1, 'count' => 1, 'sha' => self::HEX64]], [self::HEX64 => ['author' => 'Mallory', 'time' => 3, 'msg' => 'm']]);
        $poisonBytes = (string) file_get_contents($this->cacheBase . '/history/blame/' . $poisonKey . '.json');
        self::assertTrue(unlink($blob));
        self::assertTrue(symlink($this->cacheBase . '/history/blame/' . $poisonKey . '.json', $blob));

        $victim = new HistoryCache($this->cacheBase);
        self::assertNull($victim->loadBlame($blameKey, $head, 'src/M.php', self::CONTENT), 'a symlinked blob is never opened — the key fence alone cannot save this read');
        $this->assertNoteNames($victim->replayNotes(), 'symlink refused on replay read', 'the link decoy must be NAMED');

        // Control: identical bytes under a REGULAR name do serve — the
        // refusal is link-specific, not a blanket content veto.
        self::assertTrue(unlink($blob));
        self::assertIsInt(file_put_contents($blob, $poisonBytes));
        $control = new HistoryCache($this->cacheBase);
        $served  = $control->loadBlame($blameKey, $head, 'src/M.php', self::CONTENT);
        self::assertNotNull($served, 'out-of-domain policing is shape+posture, and regular in-domain rows warm');
    }

    public function testSymlinkedHistorySubtreeIsRefusedOnBothDoors(): void
    {
        $head = self::HEX40;
        $mint = new HistoryCache($this->cacheBase);
        [$blameKey, $logKey] = $this->storeGenuine($mint, $head); // real tree once, for the keys

        // Replace the whole history tree with a link to a stranger dir.
        $elsewhere = $this->dir . '/elsewhere';
        mkdir($elsewhere . '/blame', 0o700, true);
        $history = $this->cacheBase . '/history';
        foreach ([glob($history . '/blame/*') ?: [], glob($history . '/log/*') ?: []] as $set) {
            foreach ($set as $f) {
                self::assertTrue(unlink($f));
            }
        }
        self::assertTrue(rmdir($history . '/blame'));
        self::assertTrue(rmdir($history . '/log'));
        self::assertTrue(rmdir($history));
        self::assertTrue(symlink($elsewhere, $history));

        $cache = new HistoryCache($this->cacheBase);
        self::assertNull($cache->loadBlame($blameKey, $head, 'src/M.php', self::CONTENT), 'a symlinked history root never answers a replay');
        self::assertNull($cache->loadLog($logKey, $head, self::SINCE));

        $cache->storeBlame($cache->blameKey($head, '/p/NEW.php'), $head, 'src/M.php', self::CONTENT, [['start' => 1, 'count' => 1, 'sha' => self::HEX40]], [self::HEX40 => ['author' => 'A', 'time' => 3, 'msg' => 'm']], []);
        self::assertSame([], glob($elsewhere . '/blame/*') ?: [], 'the write door must not publish THROUGH a link it never made');
        $this->assertNoteNames($cache->replayNotes(), 'symlink refused', 'the link decoy at a dir level must be NAMED on whichever door it fires');
    }

    public function testSymlinkedEntryNameRefusesThePublishAndLeavesTheLinkUntouched(): void
    {
        $cache = new HistoryCache($this->cacheBase);
        $head  = self::HEX40;
        $key   = $cache->blameKey($head, '/p/L.php');
        $blob  = $this->cacheBase . '/history/blame';
        mkdir($blob, 0o700, true);
        $canary  = $this->dir . '/canary.txt';
        file_put_contents($canary, 'do not touch');
        self::assertTrue(symlink($canary, $blob . '/' . $key . '.json'));

        $cache->storeBlame($key, $head, 'src/M.php', self::CONTENT, [['start' => 1, 'count' => 1, 'sha' => self::HEX40]], [self::HEX40 => ['author' => 'A', 'time' => 3, 'msg' => 'm']], []);

        self::assertSame('do not touch', file_get_contents($canary), 'a refused publish must not write THROUGH the planted link');
        self::assertTrue(is_link($blob . '/' . $key . '.json'), 'the link itself stays where it was — refuse means hands off');
        self::assertSame([], glob($blob . '/*.tmp') ?: [], 'refusal must not litter');
        $this->assertNoteNames($cache->replayNotes(), 'symlink refused at publish name', 'the name-level decoy must be NAMED');
    }

    public function testTreeIsMintedPrivateWithBlobLockedBeforeRename(): void
    {
        $saved  = umask(0);
        $modeAtWindow = null;
        try {
            $cache = new HistoryCache($this->dir . '/deep'); // fresh root: the trait's mkdir branch
            $cache->postWriteProbe = function (string $tmp) use (&$modeAtWindow): void {
                clearstatcache(true, $tmp);
                $modeAtWindow = fileperms($tmp) & 0o777;
            };
            [$blameKey, $logKey] = $this->storeGenuine($cache, self::HEX40);
            $cache->postWriteProbe = null;

            self::assertSame(0o600, $modeAtWindow, '0600 must be established PRE-RENAME (observable in the window)');
            foreach (['deep', 'deep/history', 'deep/history/blame', 'deep/history/log'] as $d) {
                clearstatcache(true, $this->dir . '/' . $d);
                self::assertSame(0o700, fileperms($this->dir . '/' . $d) & 0o777, $d . ' must land absolute 0700 under a zero umask');
            }
            foreach (['blame/' . $blameKey, 'log/' . $logKey] as $rel) {
                $p = $this->dir . '/deep/history/' . $rel . '.json';
                clearstatcache(true, $p);
                self::assertSame(0o600, fileperms($p) & 0o777, 'the published entry rides the window mode onto the final name');
            }
        } finally {
            umask($saved);
        }
    }

    public function testRefusedRenameOnSquattedNameLeavesNoLitterAndNoPublish(): void
    {
        // The failed-publish leg with the new doors: a DIRECTORY squatting
        // the final name makes rename refuse; the 0600 temp must still be
        // consumed by the finally and nothing may land at the final name.
        $cache = new HistoryCache($this->cacheBase);
        $head  = self::HEX40;
        $key   = $cache->blameKey($head, '/p/S.php');
        $blob  = $this->cacheBase . '/history/blame';
        mkdir($blob, 0o700, true);
        self::assertTrue(mkdir($blob . '/' . $key . '.json'));

        $cache->storeBlame($key, $head, 'src/M.php', self::CONTENT, [['start' => 1, 'count' => 1, 'sha' => self::HEX40]], [self::HEX40 => ['author' => 'A', 'time' => 3, 'msg' => 'm']], []);

        self::assertSame([], glob($blob . '/*.tmp') ?: [], 'the refused rename must consume its temp (S35 leg, intact under the new doors)');
        self::assertTrue(is_dir($blob . '/' . $key . '.json'), 'the squatted name stays a directory — refuse means hands off');
        self::assertNull($cache->loadBlame($key, $head, 'src/M.php', self::CONTENT), 'the squatted entry stays a miss');
    }

    public function testGroupWritableRootIsStrippedThenAdoptedAndSymlinkedRootSwitchesBothDoorsOff(): void
    {
        // Adopt-and-strip: the pre-existing 0777 root (setUp made 0775;
        // hostile here) is healed by the guard, then caches normally.
        chmod($this->cacheBase, 0o777);
        $cache = new HistoryCache($this->cacheBase);
        [$blameKey] = $this->storeGenuine($cache, self::HEX40);
        clearstatcache(true, $this->cacheBase);
        self::assertSame(0, fileperms($this->cacheBase) & 0o022, 'the guard strips group/other WRITE (the forgery vector)');
        self::assertNotNull($cache->loadBlame($blameKey, self::HEX40, 'src/M.php', self::CONTENT), 'a healed root caches warm — strip is not switch-off');

        // Link root: every door off, nothing created through the link.
        $target   = $this->dir . '/linktarget';
        $linkRoot = $this->dir . '/linkroot';
        mkdir($target, 0o700, true);
        self::assertTrue(symlink($target, $linkRoot));
        $off = new HistoryCache($linkRoot);
        $k   = $off->blameKey(self::HEX40, '/p/X.php');
        $off->storeBlame($k, self::HEX40, 'src/M.php', self::CONTENT, [['start' => 1, 'count' => 1, 'sha' => self::HEX40]], [self::HEX40 => ['author' => 'A', 'time' => 3, 'msg' => 'm']], []);
        self::assertSame([], glob($target . '/*') ?: [], 'a symlinked root is never written THROUGH');
        self::assertNull($off->loadBlame($k, self::HEX40, 'src/M.php', self::CONTENT), 'a symlinked root never answers a read');
        $this->assertNoteNames($off->replayNotes(), 'write refused by root trust guard', 'the switch-off must be NAMED');
    }

    public function testFailedRenameAfterArmedRefusalStillUsesRegularPostureSuccessPath(): void
    {
        // Combined-door smoke: disarm cycle between a refused (armed) read
        // and a later genuine publish + warm replay of it.
        $cache = new HistoryCache($this->cacheBase);
        $head  = self::HEX40;
        AstCache::refuseInRootCacheReads(true);
        [$key1] = $this->storeGenuine($cache, $head);
        self::assertNull($cache->loadBlame($key1, $head, 'src/M.php', self::CONTENT), 'store ran while armed; the read while armed misses');
        AstCache::refuseInRootCacheReads(false);
        self::assertNotNull($cache->loadBlame($key1, $head, 'src/M.php', self::CONTENT), 'the success path published real bytes — after disarm they warm');
    }

    public function testForeignWritableSubtreeIsRefusedNotWrittenThrough(): void
    {
        // The write door refuses to mint under a stranger-writable level
        // (refuse-not-strip: pre-existing hostile material is never
        // adopted into the trust domain); the read door then refuses to
        // replay anything planted there either.
        $cache = new HistoryCache($this->cacheBase);
        $head  = self::HEX40;
        $key   = $cache->blameKey($head, '/p/W.php');
        $blob  = $this->cacheBase . '/history/blame';
        mkdir($blob, 0o700, true);
        chmod($blob, 0o777);

        $cache->storeBlame($key, $head, 'src/M.php', self::CONTENT, [['start' => 1, 'count' => 1, 'sha' => self::HEX40]], [self::HEX40 => ['author' => 'A', 'time' => 3, 'msg' => 'm']], []);

        self::assertSame([], glob($blob . '/*.json') ?: [], 'no publish may land under a stranger-writable level');
        self::assertSame([], glob($blob . '/*.tmp') ?: [], 'refusal must not litter');
        $this->assertNoteNames($cache->replayNotes(), 'foreign-writable cache dir refused', 'the subtree refusal must be NAMED');

        // Even a perfectly in-domain row PLANTED there stays untrusted:
        $this->plantBlame($key, $head, [['start' => 1, 'count' => 1, 'sha' => self::HEX40]], [self::HEX40 => ['author' => 'A', 'time' => 3, 'msg' => 'planted']]);
        self::assertNull($cache->loadBlame($key, $head, 'src/M.php', self::CONTENT), 'a foreign-writable level never answers a replay');
        $this->assertNoteNames($cache->replayNotes(), 'foreign-writable cache dir refused', 'the read-door refusal must be NAMED too');
    }

    // ------------------------------------------------------------------ door 3: run-map fences (roster-S38)

    public function testRunMapFencesRefuseEveryOutOfDomainShapeAndNameThem(): void
    {
        // The run map inherits the named-and-ignored posture: each hostile
        // payload is an ordinary miss with a witness note, while genuine
        // maps (single and merged runs) warm.
        $cache = new HistoryCache($this->cacheBase);
        $head  = self::HEX40;

        $g = 0;
        $refuse = function (array $runs, string $needle, string $label) use ($cache, $head, &$g): void {
            $g++;
            // hex-safe 8-hex head leg + 64-hex digest leg (the mint domain),
            // so ONLY the run map can be what condemns this payload.
            $key = sprintf('%08x', 0xdead0000 + $g) . '-' . str_repeat('e', 63) . dechex($g % 16);
            $this->plantBlame($key, $head, $runs, []);
            self::assertNull(
                $cache->loadBlame($key, $head, 'src/M.php', self::CONTENT),
                'run map must refuse: ' . $label,
            );
            $this->assertNoteNames($cache->replayNotes(), $needle, 'run-map refusal must be NAMED: ' . $label);
        };

        $refuse([], 'empty blame run map refused', 'capture never mints an empty map (parse refuses the empty stream)');
        $refuse([['start' => 0, 'count' => 1, 'sha' => self::HEX40]], 'blame run shape out of domain', 'line numbers are 1-based');
        $refuse([['start' => 1, 'count' => 0, 'sha' => self::HEX40]], 'blame run shape out of domain', 'a zero-length run is not a region');
        $refuse([['start' => 1.5, 'count' => 1, 'sha' => self::HEX40]], 'blame run shape out of domain', 'float line numbers are foreign JSON');
        $refuse([['start' => '1', 'count' => 1, 'sha' => self::HEX40]], 'blame run shape out of domain', 'string line numbers are foreign JSON');
        $refuse([['start' => 2_147_483_648, 'count' => 1, 'sha' => self::HEX40]], 'blame run shape out of domain', 'past the int32 line domain git prints');
        $refuse([['start' => 5, 'count' => 3, 'sha' => self::HEX40], ['start' => 6, 'count' => 1, 'sha' => self::HEX64]], 'blame runs not ascending-disjoint', 'an overlapping second run is planted material, not a stream');
        $refuse([['start' => 9, 'count' => 1, 'sha' => self::HEX40], ['start' => 2, 'count' => 1, 'sha' => self::HEX64]], 'blame runs not ascending-disjoint', 'a re-ordered map is refused, never re-sorted (the ORDER PIN guard)');
        $refuse([['start' => 1, 'count' => 1, 'sha' => self::HEX40, 'extra' => 'x']], 'blame run shape out of domain', 'unknown fields in a run are foreign material');
        $refuse([['count' => 1, 'sha' => self::HEX40]], 'blame run shape out of domain', 'a run without a start is not a run');
        $refuse([['start' => 1, 'count' => 1]], 'blame run shape out of domain', 'the sha KEY must be present (null is legal, missing is not)');
        $refuse(['not-a-run'], 'blame run shape out of domain', 'scalar run entries never come from storeBlame');

        // Warm arms through the same door: a merged run and a null-sha run
        // are REAL producer shapes (over-refusal is the CRITICAL class).
        $warm = 'deadbeef-' . hash('sha256', '/p/RunWarm.php');
        $this->plantBlame($warm, $head, [['start' => 1, 'count' => 5, 'sha' => self::HEX64], ['start' => 6, 'count' => 1, 'sha' => null]], [self::HEX64 => ['author' => 'A', 'time' => 3, 'msg' => 'm']]);
        $hit = $cache->loadBlame($warm, $head, 'src/M.php', self::CONTENT);
        self::assertNotNull($hit, 'a merged 5-line run plus an uncommitted run is exactly what parse mints — it must warm');
        self::assertSame([['start' => 1, 'count' => 5, 'sha' => self::HEX64], ['start' => 6, 'count' => 1, 'sha' => null]], $hit->runs);
        $map = $hit->lineMap();
        self::assertCount(6, $map, 'the warm map expands to one entry per line, ordered');
        self::assertSame(self::HEX64, $map[3]);
        self::assertNull($map[6]);
    }
}
