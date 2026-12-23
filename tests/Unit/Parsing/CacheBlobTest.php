<?php

declare(strict_types=1);

namespace Phpdup\Tests\Unit\Parsing;

use PhpParser\Node;
use Phpdup\Cli\Config;
use Phpdup\Clustering\Cluster;
use Phpdup\Extraction\Block;
use Phpdup\Persistence\SerializedClassAllowList;
use Phpdup\Parsing\CacheBlob;
use Phpdup\Pipeline\PipelineState;
use Phpdup\Pipeline\Stages\ReportStage;
use Phpdup\Util\AstSerializer;
use Phpdup\Util\Framing;
use Phpdup\Util\LineRange;
use Symfony\Component\Console\Output\NullOutput;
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
 *
 * engine-020 (eng-11): the bounded-walk doctrine reaches the WRITE side
 * — the exceedsDepth() gate carries a path-ancestor back-edge set AND
 * the family's pushed-entry budget, so a hand-glued cycle fails closed
 * as depth-exceeded instead of spinning: node cycles through the
 * back-edge rule, reference-cycled arrays (which revisit no identity
 * and never raise the level) through the budget. Scope law: shared
 * aliases from legitimate --low-memory pooling (CanonicalNodePool, the
 * engine-S04 rider) are NOT refusals — the write side answers bool and
 * four callers THROW on true, so only non-terminating graphs may trip
 * it. Cyclic refusal, pooling-alias tolerance, the budget
 * discriminator, and the untouched `>` depth-cap boundary pin below.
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

    // ------------------------------------------------------------------
    // engine-020 (eng-11): the write-side exceedsDepth() gate is
    // cycle-safe — an spl_object_id seen-set fails a hand-glued graph
    // closed as depth-exceeded on the first identity revisit, while the
    // honest `>` depth-cap arithmetic passes through untouched.
    // ------------------------------------------------------------------

    public function testBranchingNodeCycleFailsClosedAsDepthExceeded(): void
    {
        // The finding's shape, crafted purely in memory (the gate runs
        // BEFORE serialize(), so no blob and no unserialize are needed):
        // two real Nodes glued with a branching back-edge. Pre-step the
        // walk answered TRUE here only by luck — the depth cap fires
        // after roughly one $max-lap descent, so the refusal silently
        // depended on the default budget (see the $max = 100_000 arm
        // below for where that luck runs out) and on WHICH slot of the
        // fan the LIFO happened to pop first. The revisit rule owns the
        // verdict at the second visit of A instead: bounded, budget-
        // independent, and the identity law the decode side already
        // documents ("grew per lap, not just looped").
        $a = new Node\Stmt\Class_('A');
        $b = new Node\Stmt\Class_('B');
        $a->stmts = [$b, $b];
        $b->stmts = [$a];

        $start = microtime(true);
        self::assertTrue(
            CacheBlob::exceedsDepth([$a]),
            'a hand-glued cyclic graph must fail closed as depth-exceeded, not spin the write gate',
        );
        self::assertLessThan(
            5.0,
            microtime(true) - $start,
            'the back-edge rule answers at the closing descent — microseconds, not one MAX_DEPTH lap',
        );
    }

    public function testLinearNodeCycleFailsClosedIndependentOfBudget(): void
    {
        // The minimal glue: A -> B -> A through one slot each — and the
        // arm that pins the budget-independence the pre-step walk never
        // had. With $max defaulted the old depth cap eventually caught
        // this; hand it a budget no lap could realistically exhaust
        // and the PRE-STEP walk grinds for 100_000 laps, while the
        // revisit rule answers at the second visit of A either way.
        $a = new Node\Stmt\Class_('A');
        $b = new Node\Stmt\Class_('B');
        $a->stmts = [$b];
        $b->stmts = [$a];

        self::assertTrue(CacheBlob::exceedsDepth([$a]));
        $start = microtime(true);
        self::assertTrue(
            CacheBlob::exceedsDepth([$a], 100_000_000),
            'a graph no realistic budget can walk must still refuse on the revisit, not on the count',
        );
        self::assertLessThan(
            5.0,
            microtime(true) - $start,
            'the 100M-lap grind is the mutant, not the contract',
        );
    }

    public function testReferenceCycledArrayFailsClosedOnThePushBudget(): void
    {
        // The genuinely UNBOUNDED pre-step shape — the one the finding's
        // "spins forever" names, and the reason the seen-set alone is
        // not the whole guard: the loop closes through a REFERENCE-
        // CYCLED ARRAY parked in a node slot. The array branch never
        // raises the level, and LIFO buries the node entries under an
        // ever-growing pile of same-level re-pushes, so no node is ever
        // REVISITED (they are never popped), the level never reaches
        // $max, and no identity check can fire — reproduced on the
        // pre-step code: 2 GiB allowed-memory exhaustion (rc=255),
        // never an answer. The pushed-entry budget is the catch-all:
        // it fails the walk closed as depth-exceeded. The small
        // injected budget (isCleanTree's $edgeBudget convention — pro-
        // duction callers take the 5M default) proves refusal completes
        // in microseconds; the honest control under the SAME budget
        // proves it is the growing graph, not the shape size, that
        // spends it.
        $a = new Node\Stmt\Class_('A');
        $kids = [$a];
        $kids[] = &$kids; // serialize()-style R: self-edge, in memory
        $a->stmts = $kids;

        $start = microtime(true);
        self::assertTrue(
            CacheBlob::exceedsDepth([$a], CacheBlob::MAX_DEPTH, 1_000),
            'a cycle that dodges the identity set by growing must still hit the bounded refusal',
        );
        self::assertLessThan(
            5.0,
            microtime(true) - $start,
            'budget-out is a completion, not a memory death — pre-step this call never returned',
        );

        self::assertFalse(
            CacheBlob::exceedsDepth(self::nestedChain(30), CacheBlob::MAX_DEPTH, 1_000),
            'the same budget serves an honest graph that walks under it — the refusal is caused by the growth, not the ceiling',
        );
    }

    public function testPooledSharedAliasWalksThroughAndGluedCycleStillRefuses(): void
    {
        // WRITE-side scope law (engine-S04 rider, CanonicalNodePool):
        // --low-memory pooling deliberately splices shared sentinel
        // identities through the canonical trees these callers walk, so
        // a revisit on a COMPLETED branch is honest production output —
        // unlike the decode side (testAliasedSubtreeIsRefusedNotServed),
        // where an alias can only come from a forged blob and a false
        // answer is merely a cold miss. On this gate false means a
        // THROW out of four pre-flights, so only non-terminating graphs
        // may trip it. This pin is the fleet-red of the first cut, kept
        // as permanent law. The cycle arm below proves tolerance is not
        // blindness: the same identity machinery still refuses a glue.
        $shared = new Node\Stmt\Class_('S');
        $root = new Node\Stmt\Class_('A');
        $root->stmts = [$shared, $shared];

        self::assertFalse(
            CacheBlob::exceedsDepth([$root]),
            'a pooled shared sentinel (branch completed, no cycle) must pass exactly as it did pre-step',
        );
        // The venue the first cut reddened: the engine-017 pre-flight
        // throws out of AstSerializer::tokens() whenever the gate answers
        // true, and the low-memory pooling rider feeds it shared
        // sentinel trees by design — the pre-flight must stay silent.
        self::assertIsArray(
            AstSerializer::tokens($root),
            'the engine-017 pre-flight on the pooling venue must not refuse an aliased-but-honest graph',
        );

        $a = new Node\Stmt\Class_('A');
        $b = new Node\Stmt\Class_('B');
        $a->stmts = [$b];
        $b->stmts = [$a];
        self::assertTrue(
            CacheBlob::exceedsDepth([$a]),
            'the back-edge rule still refuses the closing cycle',
        );
    }

    public function testDepthCapBoundaryPairHoldsThroughTheGuard(): void
    {
        // The guard must be a termination discriminator only: honest
        // chains walk without a back-edge, so the `>` boundary grammar
        // passes through untouched. nestedChain($n) nests its deepest Node one
        // level below $n Class_ wrappers, so the maximum node depth is
        // exactly $n + 1: AT budget answers false, one level past answers
        // true — pinned both under an explicit budget and under the
        // shared CacheBlob::MAX_DEPTH itself.
        self::assertFalse(
            CacheBlob::exceedsDepth(self::nestedChain(7), 8),
            'a graph of maximum depth 8 is WITHIN budget 8 (the cap is `>`, not `>=`)',
        );
        self::assertTrue(
            CacheBlob::exceedsDepth(self::nestedChain(8), 8),
            'a graph of maximum depth 9 exceeds budget 8',
        );
        self::assertFalse(
            CacheBlob::exceedsDepth(self::nestedChain(CacheBlob::MAX_DEPTH - 1)),
            'the shared budget stays reachable — bound guard-rail, not a blanket ban',
        );
        self::assertTrue(
            CacheBlob::exceedsDepth(self::nestedChain(CacheBlob::MAX_DEPTH)),
            'one level past the shared budget is refused',
        );
    }

    /**
     * E-03 (once-012): the DRAIN side of the family counter. The aggregate
     * note {@see CacheBlob::failureNote()} renders had ZERO production
     * consumers until ReportStage homed the drain — counted write failures
     * now land on the run's scan-note channel EXACTLY ONCE per run, and
     * the drain CONSUMES the process-wide tally (resetWriteFailures), so a
     * Watch/Server re-entry into the report tail counts only the failures
     * its own cycle minted, never a stale aggregate re-spoken with a grown
     * number. The drain neither reads nor writes a blob — eng-10's gate-
     * then-walk order inside decode() is untouched by this step.
     */
    public function testReportStageDrainsTheAggregateNoteExactlyOnceAndConsumesTheTally(): void
    {
        CacheBlob::resetWriteFailures();
        try {
            CacheBlob::noteWriteFailure();
            CacheBlob::noteWriteFailure();
            self::assertSame(2, CacheBlob::writeFailures(), 'two counted failures before the run');

            $state  = new PipelineState(new Config(
                paths:    [sys_get_temp_dir()],
                exclude:  [],
                cacheDir: sys_get_temp_dir() . '/phpdup-e03-drain-' . uniqid('', true) . '/never-created',
            ));
            $state->files = [sys_get_temp_dir() . '/phpdup-e03-drain-probe.php'];

            (new ReportStage(limit: 50, showStats: false))->run($state, new NullOutput());

            $drained = array_values(array_filter(
                $state->scanNotes,
                static fn (string $n): bool => str_starts_with($n, '2 cache writes failed'),
            ));
            self::assertCount(1, $drained, 'the aggregate arrives as ONE row on the scan-note channel');
            self::assertStringContainsString(
                'owner-only 0600 lockdown',
                $drained[0],
                'the once-S89 clause still names both failure shapes at the consumer',
            );
            self::assertSame(
                0,
                CacheBlob::writeFailures(),
                'the drain consumes the tally — a re-entered cycle counts only its own failures',
            );

            // Idempotence under a repeated report over the SAME state: the
            // second run drains a zeroed counter and must neither re-mint
            // a row nor drop the one the first run already disclosed.
            (new ReportStage(limit: 50, showStats: false))->run($state, new NullOutput());
            $afterRepeat = array_values(array_filter(
                $state->scanNotes,
                static fn (string $n): bool => str_contains($n, 'cache write'),
            ));
            self::assertCount(1, $afterRepeat, 'the note survives exactly once — the repeated pump adds no duplicate and drains nothing new');
        } finally {
            CacheBlob::resetWriteFailures();
        }
    }

    /**
     * E-03: a run whose every cache write landed must not speak — the
     * drain is conditional, exactly like every other skip-with-note merge
     * on the channel. This guards the S87 posture the Golden zero-diff
     * relies on: honest fixtures never mint counted failures, so the note
     * channel (and the console census riding it) stays byte-identical.
     */
    public function testReportStageDrainIsSilentWhenEveryCacheWriteLanded(): void
    {
        CacheBlob::resetWriteFailures();
        try {
            $state  = new PipelineState(new Config(
                paths:    [sys_get_temp_dir()],
                exclude:  [],
                cacheDir: sys_get_temp_dir() . '/phpdup-e03-clean-' . uniqid('', true) . '/never-created',
            ));
            $state->files = [sys_get_temp_dir() . '/phpdup-e03-clean-probe.php'];

            (new ReportStage(limit: 50, showStats: false))->run($state, new NullOutput());

            self::assertNotNull($state->report, 'the clean run still reaches the report tail');
            self::assertStringNotContainsString(
                'cache write',
                implode("\n", $state->scanNotes),
                'an uncounted run mints no aggregate — conditional-only channel',
            );
        } finally {
            CacheBlob::resetWriteFailures();
        }
    }

    /**
     * E-03 fix round 1 (reviewer M1): the drain POSITION pin, behavioral.
     * The opt-in --history sidecar publishes through HistoryCache, whose
     * refused-0600 chmod counts into this family's tally (HistoryCache
     * :727 → CacheBlob::lockMode) and runs INSIDE ReportStage — below the
     * r1-era drain site. Pin: with a real (tiny) git repo, history armed
     * and the deterministic $chmodSeam refusing every lock, the cycle's
     * history-leg failures must be spoken by the SAME run's aggregate row
     * (row count == seam bills, tally consumed). With the drain before
     * the history arm this row is missing and the counter survives the
     * run — the cp -a mutation in the impl report redds this pin.
     */
    public function testHistoryLegFailuresAreSpokenByTheSameCycleDrain(): void
    {
        if (!self::gitAvailable()) {
            self::markTestSkipped('git binary unavailable');
        }
        $scratch = '/dev/shm/phpdup-e03r1-' . uniqid('t', true);
        $repo    = $scratch . '/repo';
        $cache   = $scratch . '/cache';
        mkdir($repo, 0o700, true);
        mkdir($cache, 0o775, true);
        $this->gitIn($repo, ['-c', 'init.defaultBranch=main', 'init', '-q']);
        $this->gitIn($repo, ['config', 'user.name', 'E03 R1']);
        $this->gitIn($repo, ['config', 'user.email', 'e03@t']);
        $write = static function (string $name, array $overrides) use ($repo): void {
            $lines = ['<?php'];
            for ($i = 2; $i <= 30; $i++) {
                $lines[] = $overrides[$i] ?? ('$pad' . $i . ' = ' . $i . ';');
            }
            file_put_contents($repo . '/' . $name, implode("\n", $lines) . "\n");
        };
        $shared = ['$shared = sqrt(5);', '$shared = sqrt(6);', '$shared = sqrt(7);', '$shared = sqrt(8);'];
        $write('a.php', array_combine(range(5, 8), $shared));
        $write('b.php', array_combine(range(5, 8), $shared));
        $this->gitIn($repo, ['add', '-A']);
        $this->gitIn($repo, ['commit', '-q', '-m', 'E03 r1 seed']);

        $members = [];
        foreach (['a.php', 'b.php'] as $n => $file) {
            $block         = new Block(
                file: $repo . '/' . $file, range: new LineRange(5, 8), kind: 'function',
                namespace: null, class: null, name: 'e03r1_m' . $n, ast: new Node\Stmt\Nop(),
            );
            $block->id     = 'e03r1-b' . $n;
            $members[]     = $block;
        }
        $cluster        = new Cluster('e03r1-hist', $members, 1.0, false);
        $cluster->impact = 25;

        $chmodCalls = 0;
        CacheBlob::resetWriteFailures();
        CacheBlob::$chmodSeam = static function (string $f) use (&$chmodCalls): bool {
            $chmodCalls++; // the publish leg ran; refuse the lock like a hostile-mount FS
            return false;
        };
        try {
            $state  = new PipelineState(new Config(
                paths: [$repo], exclude: [], cacheDir: $cache, history: true, minClusterImpact: 1,
            ));
            $state->files    = [$repo . '/a.php', $repo . '/b.php'];
            $state->blocks   = $members;
            $state->clusters = [$cluster];

            (new ReportStage(limit: 50, showStats: false))->run($state, new NullOutput());

            self::assertGreaterThan(0, $chmodCalls, 'the history sidecar really published (cold-cache stores ran) — the pin is not vacuous');
            $rows = array_values(array_filter(
                $state->scanNotes,
                static fn (string $n): bool => (bool) preg_match('/^\d+ cache writes? failed/', $n),
            ));
            self::assertCount(1, $rows, 'the cycle speaks ONE aggregate row for its history-leg failures');
            self::assertSame(
                $chmodCalls,
                (int) explode(' ', $rows[0])[0],
                'the row counts EVERY chmod the cycle refused — an early drain would drop these bills',
            );
            self::assertStringContainsString('owner-only 0600 lockdown', $rows[0]);
            self::assertSame(0, CacheBlob::writeFailures(), 'the drain consumed the tally');
        } finally {
            CacheBlob::$chmodSeam = null;
            CacheBlob::resetWriteFailures();
            self::removeTree($scratch);
        }
    }

    /**
     * E-03 r1 control leg: with history UNARMED the seam never fires, the
     * tally stays at zero and the census has nothing to say — the drain
     * is conditional on both ends (no history leg ⇒ no counted refusals
     * ⇒ no row), so the default posture stays byte-identical.
     */
    public function testHistoryControlArmNothingRefusedNothingSpoken(): void
    {
        $chmodCalls = 0;
        CacheBlob::resetWriteFailures();
        CacheBlob::$chmodSeam = static function (string $f) use (&$chmodCalls): bool {
            $chmodCalls++;
            return false;
        };
        try {
            $cacheDir = sys_get_temp_dir() . '/phpdup-e03r1-ctl-' . uniqid('', true);
            $state    = new PipelineState(new Config(
                paths: [sys_get_temp_dir()], exclude: [], cacheDir: $cacheDir,
            ));
            $state->files = [sys_get_temp_dir() . '/phpdup-e03r1-ctl-probe.php'];

            (new ReportStage(limit: 50, showStats: false))->run($state, new NullOutput());

            self::assertSame(0, $chmodCalls, 'unarmed cycle publishes nothing through the seam');
            self::assertSame(0, CacheBlob::writeFailures(), 'nothing counted');
            foreach ($state->scanNotes as $note) {
                self::assertStringNotContainsString('cache write', $note);
            }
        } finally {
            CacheBlob::$chmodSeam = null;
            CacheBlob::resetWriteFailures();
        }
    }

    /**
     * E-03 r1 position shape-guard: the drain statement sits AFTER the
     * history arm's correlate call in the stage source. Cheap textual
     * companion to the behavioral seam pin above (the mutation that moves
     * the drain back up reddens the seam pin; this one reddens directly
     * if the ORDER in the file ever inverts).
     */
    public function testDrainSitsAfterTheHistoryArmInStageSource(): void
    {
        $src     = (string) file_get_contents(dirname(__DIR__, 3) . '/src/Pipeline/Stages/ReportStage.php');
        $history = strpos($src, '$historyAnalyzer->correlate($mainClusters)');
        $drain   = strpos($src, 'CacheBlob::failureNote()');
        self::assertIsInt($history, 'the history arm is present');
        self::assertIsInt($drain, 'the drain call is present');
        self::assertGreaterThan($history, $drain, 'E-03 r1 position law: drain after the history arm');
    }

    // ── E-03 r1 git craft (ported from ClusterHistoryMemberWalkTest) ───

    /** @param list<string> $argv */
    private function gitIn(string $dir, array $argv): void
    {
        $proc = proc_open(
            array_merge(['git', '-C', $dir], $argv),
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $dir,
            getenv(),
        );
        self::assertIsResource($proc);
        if (isset($pipes[1])) {
            stream_get_contents($pipes[1]); // drain BEFORE close: a full unread pipe SIGPIPEs git
            fclose($pipes[1]);
        }
        if (isset($pipes[2])) {
            stream_get_contents($pipes[2]);
            fclose($pipes[2]);
        }
        self::assertSame(0, proc_close($proc), 'git ' . implode(' ', $argv) . ' in ' . $dir);
    }

    private static function gitAvailable(): bool
    {
        $proc = @proc_open(['git', '--version'], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        if (!is_resource($proc)) {
            return false;
        }
        stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        return proc_close($proc) === 0;
    }

    private static function removeTree(string $dir): void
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

    /**
     * A chain nesting $levels Class_ statements through their stmts slot
     * over a trailing Nop: every instance is fresh (no alias, no cycle),
     * and the deepest Node sits at maximum depth $levels + 1, which is
     * what the boundary pair above asserts against both budgets.
     *
     * @return array<int, Node>
     */
    private static function nestedChain(int $levels): array
    {
        $node = new Node\Stmt\Nop();
        for ($i = 0; $i < $levels; $i++) {
            $outer = new Node\Stmt\Class_('C' . $i);
            $outer->stmts = [$node];
            $node = $outer;
        }
        return [$node];
    }
}
