<?php

declare(strict_types=1);

namespace Phpdup\Tests\Unit\Parsing;

use PhpParser\Node;
use Phpdup\Persistence\SerializedClassAllowList;
use Phpdup\Parsing\CacheBlob;
use Phpdup\Util\Framing;
use PHPUnit\Framework\TestCase;

/**
 * engine-S16 (engine-018): read() admits on the STAT, never on the
 * buffered bytes — a planted blob past {@see CacheBlob::MAX_BLOB_BYTES}
 * is refused without allocating it, mirroring how the forked-wire drain
 * (Framing/WorkerPool) refuses an announced length before buffering.
 *
 * engine-S23 (engine-025): write() publishes atomically — the bytes land
 * on a pid-scoped temp, take the 0600 lockdown while still unnamed at
 * the final path, and arrive by one rename. The pins below drive each
 * leg of that contract: private landing with no temp litter, replace-
 * without-reopen (a sealed 0400 target would catch the old in-place
 * write), the mode leg provably running BEFORE publication, a forked
 * concurrent reader that must never observe a torn frame, and the
 * refused-publish arm keeping the family's once-S52 count law.
 *
 * engine-S04 (engine-003, E-FUZZ-01): the recursive decode screen is
 * cycle-bounded — a self-cyclic or branching-cyclic poison blob is a
 * cold miss that completes, never an infinite spin of the stack walk,
 * and an exhausted edge budget is a screening FAILURE, never a "clean"
 * verdict. The pins below drive the verbatim byte shapes of the finding.
 */
final class CacheBlobTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/phpdup-blob-' . uniqid('', true);
        mkdir($this->dir, 0700, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            // engine-S23: the refused-publish pin parks a DIRECTORY at a
            // final name the sweep must also clear (unlink on a dir is a
            // warning, and failOnWarning would turn cleanup into a red).
            is_dir($f) ? rmdir($f) : unlink($f);
        }
        @rmdir($this->dir);
    }

    public function testCapIsTheWireCap(): void
    {
        // One-truth doctrine (once-S166/UP-07): the disk admission
        // ceiling IS the frame ceiling — no second number to drift.
        self::assertSame(Framing::MAX_FRAME_BYTES, CacheBlob::MAX_BLOB_BYTES);
    }

    public function testGiantFrameValidBlobIsRefusedBySizeNotByShape(): void
    {
        $file = $this->dir . '/giant.cache';
        // A genuinely valid frame (so the pre-step code would have read
        // it successfully after slurping the whole thing): payload at the
        // cap, framed total is cap + header > cap.
        $payload = str_repeat('A', Framing::MAX_FRAME_BYTES);
        $framed = CacheBlob::frame($payload);
        self::assertGreaterThan(CacheBlob::MAX_BLOB_BYTES, strlen($framed));
        file_put_contents($file, $framed);

        self::assertNull(CacheBlob::read($file));
        // The blob itself framables fine — proof the refusal is the
        // size admission, not the integrity screen.
        self::assertNotNull(CacheBlob::unframe($framed));
    }

    public function testSparseTruncatedGiantIsRefusedWithoutBuffering(): void
    {
        $file = $this->dir . '/sparse.cache';
        $handle = fopen($file, 'wb');
        self::assertIsResource($handle);
        // 4 GiB sparse: no data blocks allocated, stat-only admission.
        self::assertTrue(ftruncate($handle, 4 * 1024 * 1024 * 1024));
        fclose($handle);

        $before = memory_get_usage();
        self::assertNull(CacheBlob::read($file));
        $after = memory_get_usage();
        // Refusing must not buffer: a slurp attempt would have needed a
        // gigabyte-scale allocation (and tripped the memory limit).
        self::assertLessThan(1024 * 1024, $after - $before);
    }

    public function testExactlyAtCapBlobStillReads(): void
    {
        $file = $this->dir . '/exact.cache';
        // Header '16777207:' is 9 chars -> framed total is exactly the cap.
        $payload = str_repeat('B', Framing::MAX_FRAME_BYTES - 9);
        $framed = CacheBlob::frame($payload);
        self::assertSame(CacheBlob::MAX_BLOB_BYTES, strlen($framed));
        file_put_contents($file, $framed);

        self::assertSame($payload, CacheBlob::read($file));
    }

    public function testOneBytePastCapBlobIsRefused(): void
    {
        $file = $this->dir . '/over.cache';
        // Header '16777208:' is 9 chars -> framed total is cap + 1.
        $payload = str_repeat('C', Framing::MAX_FRAME_BYTES - 8);
        $framed = CacheBlob::frame($payload);
        self::assertSame(CacheBlob::MAX_BLOB_BYTES + 1, strlen($framed));
        file_put_contents($file, $framed);

        self::assertNull(CacheBlob::read($file));
    }

    public function testSmallBlobRoundTripIsUnchanged(): void
    {
        $file = $this->dir . '/small.cache';
        file_put_contents($file, CacheBlob::frame('hello'));

        self::assertSame('hello', CacheBlob::read($file));
    }

    public function testMissingFileStillReturnsNull(): void
    {
        self::assertNull(CacheBlob::read($this->dir . '/absent.cache'));
    }

    // ------------------------------------------------------------------
    // engine-S23 (engine-025): atomic tmp+chmod 0600+rename publication
    // ------------------------------------------------------------------

    public function testFreshWriteLandsOwnerOnlyAndConsumesItsTemp(): void
    {
        $file = $this->dir . '/fresh.cache';
        $before = CacheBlob::writeFailures();

        self::assertTrue(CacheBlob::write($file, 'atomic-payload'));
        clearstatcache(true, $file);
        self::assertSame(0o600, fileperms($file) & 0o777,
            'the entry lands private — the rename carries the temp\'s lockdown to the final name');
        self::assertSame('atomic-payload', CacheBlob::read($file), 'frame bytes are untouched by the publish shape');
        self::assertSame([], glob($this->dir . '/*.tmp'),
            'no .<pid>.tmp survives a published write (nor may a rename refuse silently)');
        self::assertSame($before, CacheBlob::writeFailures(),
            'a landed write costs nothing on the family counter');
    }

    public function testSecondWriteReplacesWithoutOpeningExistingTarget(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root bypasses DAC: an in-place reopen of a 0400 file would succeed');
        }
        $file = $this->dir . '/replace.cache';
        self::assertTrue(CacheBlob::write($file, 'v1'));

        // Seal the target: owner-read-only. The pre-S23 shape opened the
        // FINAL name to write it — EACCES here, false, red. tmp+rename
        // publishes over a sealed file without ever touching its inode,
        // which is exactly "replace atomically, no reopen".
        self::assertTrue(chmod($file, 0o400));

        self::assertTrue(CacheBlob::write($file, 'v2'),
            'the second write must replace by rename, not reopen the old entry');
        clearstatcache(true, $file);
        self::assertSame('v2', CacheBlob::read($file));
        self::assertSame(0o600, fileperms($file) & 0o777,
            'the replacement is private on arrival — never world-readable between the legs');
        self::assertSame(1, (int) stat($file)['nlink'],
            'the published entry is one inode, not a link pile');
        self::assertSame([], glob($this->dir . '/*.tmp'));
    }

    /**
     * The engine-025 window itself, driven through the S89 seam: the mode
     * leg must run while the blob is STILL unnamed at its final path. A
     * mutation that chmods after the rename — or locks the final path
     * directly — reddens the in-seam existence assertion or the shape
     * checks below, without needing a peer process to lose the race.
     */
    public function testModeLegRunsBeforeTheEntryBecomesVisible(): void
    {
        $file = $this->dir . '/window.cache';
        /** @var list<string> $locked */
        $locked = [];
        CacheBlob::$chmodSeam = static function (string $target) use (&$locked, $file): bool {
            $locked[] = $target;
            self::assertFalse(is_file($file),
                'the privacy leg must run BEFORE the entry exists at its final name (engine-025)');
            return true; // the leg "succeeds" — the seam only observes geometry
        };
        try {
            self::assertTrue(CacheBlob::write($file, 'p'));
        } finally {
            CacheBlob::$chmodSeam = null;
        }
        self::assertCount(1, $locked, 'exactly one mode leg ran for one write');
        self::assertStringEndsWith('.tmp', $locked[0],
            'the leg runs on the pid-scoped temp, not the published name');
        self::assertNotSame($file, $locked[0]);
        self::assertSame([], glob($this->dir . '/*.tmp'),
            'the temp is consumed by the rename even when the chmod leg was simulated');
    }

    public function testRefusedPublishCountsAndSweepsItsTemp(): void
    {
        // Park a DIRECTORY at the final name: rename(file → dir) is
        // refused (EISDIR) after the temp landed — the third failure
        // shape of the new arm, and it must obey the once-S52 count law
        // like any other refused write, leaving no litter.
        $target = $this->dir . '/taken.cache';
        self::assertTrue(mkdir($target));
        $before = CacheBlob::writeFailures();

        self::assertFalse(CacheBlob::write($target, 'p'),
            'a publish the filesystem refuses is a failed write — the bool contract stands');
        self::assertSame($before + 1, CacheBlob::writeFailures(),
            'the refused rename counts exactly once (no double-count with the mode leg)');
        self::assertSame([], glob($this->dir . '/*.tmp'),
            'the refused publish sweeps its temp');
    }

    public function testConcurrentReaderSeesOldOrNewNeverTorn(): void
    {
        if (!function_exists('pcntl_fork') || !function_exists('pcntl_waitpid')) {
            $this->markTestSkipped('torn-frame witness requires pcntl_fork/pcntl_waitpid');
        }
        $file  = $this->dir . '/race.cache';
        $stop  = $this->dir . '/race.stop';
        // Two distinct full frames: an in-place rewrite truncates the
        // final name, so a racing reader unframes a short prefix or an
        // empty file to null — that is the tear the rename publish
        // structurally cannot produce.
        $alpha = str_repeat('A', 256 * 1024);
        $beta  = str_repeat('B', 256 * 1024);
        self::assertTrue(CacheBlob::write($file, $alpha));

        $pid = pcntl_fork();
        self::assertNotSame(-1, $pid, 'pcntl_fork failed — the contract cannot be observed');
        if ($pid === 0) {
            // Child: hammer the target with reads until the writer stops
            // AND a floor of samples has landed (no vacuous early exit).
            $torn = 0;
            $samples = 0;
            for ($i = 0; $i < 200000; $i++) {
                $seen = CacheBlob::read($file);
                $samples++;
                if ($seen !== $alpha && $seen !== $beta) {
                    $torn++;
                }
                if ($samples >= 40 && is_file($stop)) {
                    break;
                }
            }
            exit($torn > 0 ? 1 : ($samples >= 40 ? 0 : 2));
        }

        for ($i = 0; $i < 40; $i++) {
            self::assertTrue(CacheBlob::write($file, $i % 2 === 0 ? $beta : $alpha));
        }
        self::assertIsInt(file_put_contents($stop, 'done'));

        $status = 0;
        self::assertNotFalse(pcntl_waitpid($pid, $status), 'child wait failed');
        self::assertSame(
            0,
            pcntl_wexitstatus($status),
            'a reader racing 40 refreshes observed a frame that is neither the old nor the new blob '
            . '(exit 1 = torn read, exit 2 = too few samples)',
        );
        self::assertSame([], glob($this->dir . '/*.tmp'));
    }

    // ------------------------------------------------------------------
    // engine-S04 (engine-003, E-FUZZ-01): cyclic blob = bounded cold miss
    // ------------------------------------------------------------------

    public function testSelfCyclicBlobDecodesToNullBoundedly(): void
    {
        // The finding's verbatim shape: a Class_ whose own stmts slot
        // holds itself. serialize() stores the back-edge as an `R:`
        // reference; before engine-S04 the decode walk spun that cycle
        // forever (hang reproduced on 275-byte payloads, AstCache and
        // TokenCache feeding every cached run).
        $c = new Node\Stmt\Class_('C');
        $c->stmts = [$c];
        $payload = serialize([$c]);

        // Completes: reaching this line IS the bounded-time half of the
        // contract (a pre-step build hangs the test process here).
        self::assertNull(
            CacheBlob::decode($payload, SerializedClassAllowList::parserClasses(), Node\Stmt::class),
            'a self-cyclic AST blob must degrade to a cold miss, never be served or stall the screen',
        );
        self::assertFalse(
            CacheBlob::isCleanTree($c),
            'the identity revisit alone (default budget) must refuse the screen — the mutant is the unbounded walk',
        );
    }

    public function testBranchingCyclicBlobDecodesToNullBoundedly(): void
    {
        // The cycle closes through a branch: each turn of the old walk
        // fanned the stack wider as well as deeper (the pre-step walk
        // grew per lap, not just looped).
        $a = new Node\Stmt\Class_('A');
        $b = new Node\Stmt\Class_('B');
        $a->stmts = [$b, $b, new Node\Stmt\Class_('C')];
        $b->stmts = [$a, $b];
        $payload = serialize([$a]);

        self::assertNull(
            CacheBlob::decode($payload, SerializedClassAllowList::parserClasses(), Node\Stmt::class),
            'a branching poison cycle must cold-miss within bounded time',
        );
    }

    public function testAliasedSubtreeIsRefusedNotServed(): void
    {
        // The seen-set's documented strictness: an honest php-parser
        // tree mints fresh nodes per slot, so even a shared ALIAS (no
        // cycle at all) is outside anything the writer could produce.
        // Refusing it keeps the revisit rule airtight against graphs
        // that would only grow the stack — the direction is a cold miss,
        // which cannot poison a run.
        $shared = new Node\Stmt\Class_('S');
        $root = new Node\Stmt\Class_('A');
        $root->stmts = [$shared, $shared];

        self::assertFalse(CacheBlob::isCleanTree($root));
        self::assertNull(
            CacheBlob::decode(serialize([$root]), SerializedClassAllowList::parserClasses(), Node\Stmt::class),
        );
    }

    public function testEdgeBudgetExhaustionIsScreeningFailureNeverClean(): void
    {
        // Acceptance #2's pin: budget-out answers FALSE (cold miss) —
        // an inspection that did not finish did not pass, mirroring the
        // stores' SCAN_UNRESOLVED doctrine. The same tree under a
        // sufficient budget proves the false below is caused by the
        // budget ALONE, not by the shape.
        $root = new Node\Stmt\Class_('R');
        $stmts = [];
        for ($i = 0; $i < 40; $i++) {
            $child = new Node\Stmt\Class_('K' . $i);
            $child->stmts = [new Node\Stmt\Nop()];
            $stmts[] = $child;
        }
        $root->stmts = $stmts;

        self::assertTrue(
            CacheBlob::isCleanTree($root, 100_000),
            'the honest wide tree walks clean under a sufficient budget — the discriminator',
        );
        self::assertFalse(
            CacheBlob::isCleanTree($root, 10),
            'a graph wider than the budget must be refused, never declared clean',
        );
    }

    // ------------------------------------------------------------------
    // engine-006 (eng-10): wire-parity class-header gate — a smuggle in
    // a slot the declared-shape walks never enters is named BEFORE the
    // decode and refused BY the walk, while bait and honest payloads
    // keep their exact pre-step verdicts.
    // ------------------------------------------------------------------

    public function testDynamicSlotSmuggleColdMissesViaGateAndWalk(): void
    {
        // The finding's shape: a Node whose DECLARED slots are all honest
        // carries a stdClass in a DYNAMIC property — getSubNodeNames()
        // never reports it, so pre-eng-10 decode served the forged blob
        // as a clean HIT with the incomplete class live inside.
        $payload = self::forgeNodeDynamicSlot();

        // Counter-assert the blind spot the gate owns: the element walk
        // alone still calls the smuggle's host tree clean.
        $forged = @unserialize($payload, ['allowed_classes' => true]);
        self::assertIsArray($forged);
        self::assertInstanceOf(Node::class, $forged[0]);
        self::assertTrue(
            CacheBlob::isCleanTree($forged[0]),
            'isCleanTree stays blind to the dynamic slot — the header gate is the venue, reverting it is the mutant',
        );

        SerializedClassAllowList::resetSeamCounters();
        $decoded = CacheBlob::decode($payload, SerializedClassAllowList::parserClasses(), Node\Stmt::class);
        $counters = SerializedClassAllowList::seamCounters();

        self::assertNull($decoded, 'a smuggled class in a dynamic slot must cold-miss, never surface');
        self::assertSame(1, $counters['headerGate'], 'the byte gate names the smuggled header before the decode');
        self::assertSame(1, $counters['graphWalk'], 'the walk — not the gate — owns the refusal');
    }

    public function testLookalikeBaitStillServesAfterTheWalkClearsIt(): void
    {
        // The parity arm the wire and the two framed stores already pin,
        // disk-cache edition: `O:8:"stdClass"` spelled as TEXT inside a
        // string literal trips the header regex (the gate reads raw
        // bytes, it does not frame strings), the walk then finds no
        // incomplete, and the honest payload must still decode — a
        // gate-side refusal would void every warm cache whose AST
        // carries serialized-lookalike code or comment text.
        $stmt = new Node\Stmt\Expression(new Node\Scalar\String_('O:8:"stdClass":0:{} is only text here'));
        $payload = serialize([$stmt]);

        SerializedClassAllowList::resetSeamCounters();
        $decoded = CacheBlob::decode($payload, SerializedClassAllowList::parserClasses(), Node\Stmt::class);
        $counters = SerializedClassAllowList::seamCounters();

        self::assertNotNull($decoded, 'bait must never void an honest cache entry');
        self::assertCount(1, $decoded);
        self::assertSame(1, $counters['headerGate'], 'the gate flags the spelled header (it does not frame strings)');
        self::assertSame(1, $counters['graphWalk'], 'the doubt arm routes to the authoritative walk');
    }

    public function testHonestPayloadPassesTheGateAndSkipsTheWalk(): void
    {
        // The wire's cost law applied to this venue: when every header
        // names an allowed AND resolvable class, no incomplete can exist
        // anywhere in the graph by construction, so the walk is skipped
        // entirely — a warm read pays one preg pass on top of the decode,
        // never the graph walk it gates (shell-S11's 2.13x lesson).
        $payload = serialize([new Node\Stmt\Expression(new Node\Scalar\Int_(1))]);

        SerializedClassAllowList::resetSeamCounters();
        $decoded = CacheBlob::decode($payload, SerializedClassAllowList::parserClasses(), Node\Stmt::class);
        $counters = SerializedClassAllowList::seamCounters();

        self::assertNotNull($decoded, 'the honest list must hit through the gated path');
        self::assertInstanceOf(Node\Stmt\Expression::class, $decoded[0]);
        self::assertSame(1, $counters['headerGate'], 'the gate runs once per decode');
        self::assertSame(0, $counters['graphWalk'], 'a gate-cleared payload must skip findIncompleteClass entirely');
    }

    /**
     * Byte-forged [Function_] payload carrying one extra dynamic
     * property that smuggles a stdClass — the shape a tampered cache
     * file hides in the slot getSubNodeNames() never reports. Forged
     * over bytes (not materialised then serialized) so the payload IS
     * the finding, independent of how this build's serialize() would
     * re-render a live fixture.
     */
    private static function forgeNodeDynamicSlot(): string
    {
        $base = serialize(new Node\Stmt\Function_('f'));
        if (!preg_match('/^O:(\d+):"([^"]+)":(\d+):\{(.*)\}$/s', $base, $m)) {
            self::fail('serialized Node shape changed — update this fixture');
        }
        $evil = 'O:' . $m[1] . ':"' . $m[2] . '":' . ((int)$m[3] + 1) . ':{'
            . $m[4] . 's:7:"payload";O:8:"stdClass":0:{}}';
        return 'a:1:{i:0;' . $evil . '}';
    }
}
