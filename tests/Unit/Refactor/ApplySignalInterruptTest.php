<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Refactor;

use Phpdup\Cli\SignalHandler;
use Phpdup\Clustering\Cluster;
use Phpdup\Extraction\Block;
use Phpdup\Extraction\BlockExtractor;
use Phpdup\Parsing\AstParser;
use Phpdup\Refactor\ApplyExtractor;
use Phpdup\Util\LineRange;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Util\Proc\BoundedShutdown;

/**
 * once-S67 (php-dup-finder-once-137) — the signal-safe apply windows.
 *
 * The finding: a second SIGINT inside the --apply run exited 130 FROM
 * INSIDE the signal handler. Dropped mid write-window that strands the
 * f56-era landings — backups and member rewrites already published, the
 * rest never attempted, and the rollback (the only thing that makes the
 * window transactional) never runs. The posture now: the handler records
 * a flag, the window's boundary checks raise the InterruptedApplyRefusal
 * family entry, the existing window catch turns it into the rollback,
 * and the CLI exits 130 from safe context.
 *
 * Pins:
 *  1. THE REPRO (plan acceptance 2, pcntl exists here): a forked child
 *     plants itself mid-window at a named landing boundary via the probe
 *     rendezvous; the parent delivers SIGINT press 1 (confirmed by the
 *     sink marker) then press 2; the child unwinds through the rollback,
 *     its evidence names the composed refusal, it exits 130 from the
 *     FLAGGED arm, and the parent's own disk census proves rollback
 *     COMPLETED: both originals byte-intact, the whole window tree gone,
 *     zero temp litter. Mutation-reading: reverting SignalHandler's
 *     press-2 arm to the in-handler exit(130) kills this child inside
 *     the window — the originals stay rewritten and the evidence file
 *     never lands (both assertions go red; proof pasted in
 *     reviews/exec/once-S67.impl.md).
 *  2. The sticky pre-window door: a flag raised BEFORE any window opens
 *     (self double-press, the once-S75 delivery idiom) refuses every
 *     apply() call with the zero-write spine sentence — no window tree
 *     at all — and stays raised across clusters until the CLI consumes
 *     it.
 *
 * Gating (mirrors the tests/Unit/Git/GitCliPcntlFreeTimeoutTest sibling
 * idiom, adapted to the OPPOSITE arm documented there): pcntl + posix +
 * /proc presence are REQUIRED here because these tests ARE the Linux
 * firing pins (plan acceptance 2); on a pcntl-less box the cooperative
 * arm cannot exist — install() no-ops, the record never sets, and every
 * apply boundary sees the same false read (that untouched default
 * posture is what the S75 pins keep honest). The skips below are
 * portability statements, never evasions. All waits on both sides of
 * every rendezvous ride BoundedShutdown::waitBounded (the shell-S04
 * two-bound vocabulary, the family's one deadline venue) — a wedged
 * child is SIGKILLed and the test fails loudly; nothing here sleeps
 * against a race.
 */
final class ApplySignalInterruptTest extends TestCase
{
    /** Parent-side bound for the mid-window pause marker. */
    private const PAUSE_BUDGET_S = 20.0;

    /** Child-side bound for the release marker (parent died ⇒ fail loud). */
    private const RELEASE_BUDGET_S = 20.0;

    /** Child-side bound for press-2's async dispatch landing the record. */
    private const DISPATCH_BUDGET_S = 5.0;

    /** Parent-side bound for reaping the child before the escalation kill. */
    private const REAP_BUDGET_S = 40.0;

    /** @var list<string> */
    private array $scratchDirs = [];

    protected function tearDown(): void
    {
        // The probe is process state: never let a pin leave it armed.
        ApplyExtractor::setWindowBoundaryProbe(null);
        foreach ($this->scratchDirs as $dir) {
            self::rrmdir($dir);
        }
        $this->scratchDirs = [];
    }

    private function requireSignals(): void
    {
        if (
            !function_exists('pcntl_signal')
            || !function_exists('pcntl_async_signals')
            || !function_exists('pcntl_fork')
            || !function_exists('pcntl_waitpid')
            || !function_exists('posix_kill')
            || !function_exists('posix_getpid')
            || PHP_OS_FAMILY !== 'Linux'
        ) {
            $this->markTestSkipped('pcntl/posix + Linux required — the apply-window signal contract cannot be exercised here');
        }
    }

    // ── pin 1: the mid-window second SIGINT still reaches the rollback ──

    public function testSecondSigintMidWindowRollsBackEverythingAndTheFlaggedPathExits130(): void
    {
        $this->requireSignals();

        $work = $this->makeScratchDir('s67_repro_');
        [$fileA, $fileB, $srcA, $srcB] = $this->plantMembers($work);
        $outDir  = $work . '/out';
        $rendez  = $this->makeScratchDir('s67_rd_');
        $pause   = $rendez . '/pause';
        $release = $rendez . '/release';
        $press1  = $rendez . '/press1';
        $evidence = $rendez . '/evidence.json';

        $pid = $this->forkBounded(function () use ($work, $outDir, $pause, $release, $press1, $evidence, $fileB): void {
            // Establish — never inherit — the signal baseline (the S75
            // harness law: suite order can pollute the process arms).
            pcntl_signal(SIGINT, SIG_DFL);
            pcntl_async_signals(false);

            $restore = SignalHandler::install(static function () use ($press1): void {
                // Press-1 sink: a marker is the parent's proof that the
                // FIRST press dispatched cooperatively (cancel-shaped,
                // process alive) before press 2 is ever delivered.
                file_put_contents($press1, 'pressed');
            }, applyScope: true);

            ApplyExtractor::setWindowBoundaryProbe(static function (string $phase) use ($pause, $release, $fileB): void {
                if (!str_contains($phase, $fileB)) {
                    return; // every other boundary is a plain production pass-through
                }
                // Plant mid-window: artifact + bootstrap + member A have
                // landed; member B is the next publish. Park the window
                // HERE (bounded) while the parent presses Ctrl+C twice.
                file_put_contents($pause, (string) (function_exists('posix_getpid') ? posix_getpid() : getmypid()));
                if (!BoundedShutdown::waitBounded(static fn (): bool => is_file($release), self::RELEASE_BUDGET_S)) {
                    exit(96); // rendezvous deadline — parent died; fail loud, never hang
                }
                // Bounded dispatch belt: press 2 was DELIVERED (kill(2)
                // returned before release was written); wait for the
                // async dispatch to land the record, fail-loud on a stuck
                // disposition. This is bounded observation, not a race.
                if (!BoundedShutdown::waitBounded(static fn (): bool => SignalHandler::applyInterruptFlagged(), self::DISPATCH_BUDGET_S)) {
                    exit(95);
                }
            });

            $report = ['threw' => false];
            $code   = 97; // the flag was ignored and the window committed (the stranding class, unfixed)
            try {
                (new ApplyExtractor())->apply($this->fixtureCluster($work, 'S67R'), $outDir);
            } catch (\Throwable $e) {
                $report = [
                    'threw'   => true,
                    'class'   => get_class($e),
                    'message' => $e->getMessage(),
                ];
                // Mirrors Command's flagged arm: the safe-context 130 is
                // owned by the consumed record — nothing launders to 0.
                $code = SignalHandler::consumeApplyInterrupt() ? 130 : 98; // 98 = threw but the flagged arm never owned the exit
            }
            $restore();
            file_put_contents($evidence, json_encode($report));
            exit($code);
        });

        // Parent choreography — marker rendezvous, no sleeping races.
        if (!BoundedShutdown::waitBounded(static fn (): bool => is_file($pause), self::PAUSE_BUDGET_S)) {
            $this->fail('the window never paused at the named mid-window boundary (child never reached the probe)');
        }

        self::assertTrue(posix_kill($pid, SIGINT), 'press 1 delivered');
        if (!BoundedShutdown::waitBounded(static fn (): bool => is_file($press1), self::DISPATCH_BUDGET_S)) {
            $this->fail('press 1 never fired the cooperative sink — the double-press grammar is broken');
        }
        self::assertTrue(posix_kill($pid, SIGINT), 'press 2 delivered');

        // Release the window AFTER press 2 is queued: the boundary check
        // the probe precedes is what must now see the record.
        file_put_contents($release, 'go');

        $reaped = $this->awaitChild($pid);
        $this->assertSame(
            130,
            $reaped['code'],
            'the flagged path exits 130 from safe context (97 = the flag was ignored, 95/96 = dispatch/rendezvous wedged, 130-from-handler would lack the rollback proof below, 0 would launder)'
        );
        $this->assertNull($reaped['signal'], 'exit 130 is OUR honest code, not an uncaught signal death');

        $seen = json_decode((string) file_get_contents($evidence), true);
        $this->assertTrue(is_array($seen) && ($seen['threw'] ?? false), 'the child recorded the refusal evidence');
        $this->assertSame('RuntimeException', $seen['class'], 'the composed rollback failure');
        $this->assertStringContainsString('refusing cluster S67R', $seen['message']);
        $this->assertStringContainsString('interrupted by SIGINT before landing ' . $fileB, $seen['message']);
        $this->assertStringContainsString('write window rolled back', $seen['message'], 'the refusal reached f56 rollbackWriteWindow');

        // The parent-side disk census — rollback COMPLETED, proved by the
        // process that shares the filesystem, not by the child's word.
        $this->assertSame($srcA, (string) file_get_contents($fileA), 'the member that HAD landed is restored byte-for-byte');
        $this->assertSame($srcB, (string) file_get_contents($fileB), 'the not-yet-landed member never moved');
        $this->assertDirectoryDoesNotExist($outDir, 'the whole window tree (artifact, bootstrap, backups, dirs) is gone');
        $this->assertSame(['alpha.php', 'beta.php'], $this->treeOf($work), 'zero temp litter: the work tree holds exactly the two originals');
    }

    // ── pin 2: the flag is sticky and the pre-window door is zero-write ──

    public function testPreRaisedFlagRefusesEveryLaterWindowWithZeroWritesUntilConsumed(): void
    {
        $this->requireSignals();

        $workA = $this->makeScratchDir('s67_sticky_a_');
        $workB = $this->makeScratchDir('s67_sticky_b_');
        $rendez = $this->makeScratchDir('s67_sticky_rd_');
        $evidence = $rendez . '/evidence.json';
        $this->plantMembers($workA);
        $this->plantMembers($workB);

        $pid = $this->forkBounded(function () use ($workA, $workB, $evidence): void {
            pcntl_signal(SIGINT, SIG_DFL);
            pcntl_async_signals(false);
            $restore = SignalHandler::install(static function (): void {
            }, applyScope: true);

            // The once-S75 double-self-press idiom: two kill(2) syscalls
            // are two dispatch points, so press 1 (cancel-shaped sink)
            // and press 2 (the apply flag) land in order — here with no
            // window open at all: both applies must refuse PRE-window.
            posix_kill(posix_getpid(), SIGINT);
            posix_kill(posix_getpid(), SIGINT);

            $raised = SignalHandler::applyInterruptFlagged();

            $capture = static function (callable $run): array {
                try {
                    $run();
                    return ['threw' => false];
                } catch (\Throwable $e) {
                    return ['threw' => true, 'class' => get_class($e), 'message' => $e->getMessage()];
                }
            };

            $first  = $capture(static fn () => (new ApplyExtractor())->apply(
                self::clusterAt($workA, 'S67S1'),
                $workA . '/out'
            ));
            $sticky = SignalHandler::applyInterruptFlagged();
            $second = $capture(static fn () => (new ApplyExtractor())->apply(
                self::clusterAt($workB, 'S67S2'),
                $workB . '/out'
            ));
            $consumed = SignalHandler::consumeApplyInterrupt();
            $afterConsume = SignalHandler::applyInterruptFlagged();
            $restore();

            file_put_contents($evidence, json_encode([
                'raised'       => $raised,
                'first'        => $first,
                'sticky'       => $sticky,
                'second'       => $second,
                'consumed'     => $consumed,
                'afterConsume' => $afterConsume,
                'outA'         => is_dir($workA . '/out'),
                'outB'         => is_dir($workB . '/out'),
            ]));
            exit(0);
        });

        $reaped = $this->awaitChild($pid);
        $this->assertSame(0, $reaped['code'], 'the sticky-flag child completed its evidence (91 would mean a press never landed)');

        $seen = json_decode((string) file_get_contents($evidence), true);
        $this->assertTrue($seen['raised'], 'press 2 recorded the apply-interrupt flag inside the live process');
        $this->assertTrue($seen['first']['threw'], 'the first apply refuses');
        $this->assertSame('Phpdup\Refactor\InterruptedApplyRefusal', $seen['first']['class'], 'the typed family refusal');
        $this->assertStringContainsString('refusing cluster S67S1', $seen['first']['message']);
        $this->assertStringContainsString('before the write window opened', $seen['first']['message']);
        $this->assertStringContainsString('no files were written', $seen['first']['message'], 'the zero-write spine clause the Skipped row must carry');
        $this->assertTrue($seen['sticky'], 'the boundary read does NOT consume: the record stays raised for every later boundary');
        $this->assertTrue($seen['second']['threw'], 'a later cluster refuses identically — the abort is not one-shot');
        $this->assertTrue($seen['consumed'] && !$seen['afterConsume'], 'the CLI consume reads-and-clears exactly once');
        $this->assertFalse($seen['outA'] || $seen['outB'], 'zero-write honesty: neither window tree exists anywhere');

        foreach ([$workA, $workB] as $work) {
            $this->assertSame(['alpha.php', 'beta.php'], $this->treeOf($work), 'the originals never moved (byte census by tree identity)');
        }
    }

    // ── harness ─────────────────────────────────────────────────────────

    /**
     * Fork and return the child pid — the choreography (pause/press/
     * release) runs on the parent side, and every wait there is bounded;
     * the child itself is reaped by awaitChild().
     */
    private function forkBounded(\Closure $child): int
    {
        $pid = pcntl_fork();
        if ($pid === -1) {
            $this->fail('pcntl_fork failed — the contract cannot be observed');
        }
        if ($pid === 0) {
            $child();
            exit(99); // sentinel: fell through the contract
        }
        return $pid;
    }

    /**
     * Bounded reap (leg 3 in test vocabulary): waitBounded WNOHANG poll,
     * escalation SIGKILL past the deadline, never an unbounded wait.
     *
     * @return array{code:?int, signal:?int}
     */
    private function awaitChild(int $pid): array
    {
        $status = -1;
        $gone   = BoundedShutdown::waitBounded(
            static function () use ($pid, &$status): bool {
                $seen = pcntl_waitpid($pid, $status, WNOHANG);
                return $seen === $pid || $seen === -1;
            },
            self::REAP_BUDGET_S,
        );
        if (!$gone) {
            posix_kill($pid, SIGKILL);
            pcntl_waitpid($pid, $status);
            $this->fail('apply-window signal child exceeded the reap budget — it was killed, the contract is violated loudly');
        }
        return [
            'code'   => pcntl_wifexited($status) ? pcntl_wexitstatus($status) : null,
            'signal' => pcntl_wifsignaled($status) ? pcntl_wtermsig($status) : null,
        ];
    }

    /** @return array{0:string,1:string,2:string,3:string} [fileA, fileB, srcA, srcB] */
    private function plantMembers(string $dir): array
    {
        $srcA = "<?php\n"
            . "function notifyAlpha(\$u, \$s) { if (\$s > 10) { send(\"admin\", \$u); } }\n";
        $srcB = "<?php\n"
            . "function notifyBeta(\$u, \$s) { if (\$s > 20) { send(\"moderator\", \$u); } }\n";
        $fileA = $dir . '/alpha.php';
        $fileB = $dir . '/beta.php';
        file_put_contents($fileA, $srcA);
        file_put_contents($fileB, $srcB);
        return [$fileA, $fileB, $srcA, $srcB];
    }

    /**
     * The ApplyExtractorTest idiom (generalizedAst/signature/holePaths
     * primed so apply() reaches the write window), rebuilt assert-free —
     * it runs INSIDE the forked child, where a failed assert would be
     * swallowed by the refusal catch and misfiled as evidence.
     */
    private function fixtureCluster(string $dir, string $id): Cluster
    {
        return self::clusterAt($dir, $id);
    }

    private static function clusterAt(string $dir, string $id): Cluster
    {
        $members = [];
        foreach (['alpha.php', 'beta.php'] as $name) {
            $file = $dir . '/' . $name;
            $src  = (string) file_get_contents($file);
            $stmts = (new AstParser())->parseCode($src);
            if ($stmts === null) {
                exit(94); // fixture parse failed — sentinel, never a silent continue
            }
            foreach ((new BlockExtractor(minSize: 1))->extract($file, $stmts) as $block) {
                if ($block->kind === 'function') {
                    $members[] = $block;
                }
            }
        }
        if (count($members) !== 2) {
            exit(94);
        }
        $cluster = new Cluster($id, $members, 0.9, false);
        $cluster->generalizedAst = $members[0]->ast;
        $cluster->signature      = 'function notifyByThreshold($u, $s): mixed';
        $cluster->holePaths      = ['__P0' => ['stmts', 0]];
        return $cluster;
    }

    /** @return list<string> relative file paths below $dir, sorted */
    private function treeOf(string $dir): array
    {
        $out = [];
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($it as $entry) {
            /** @var \SplFileInfo $entry */
            $out[] = $entry->isDir()
                ? $dir === '' ? '' : substr($entry->getPathname(), strlen($dir) + 1) . '/'
                : substr($entry->getPathname(), strlen($dir) + 1);
        }
        sort($out);
        return $out;
    }

    private function makeScratchDir(string $prefix): string
    {
        $dir = sys_get_temp_dir() . '/' . $prefix . bin2hex(random_bytes(4));
        if (!mkdir($dir, 0o775, true) && !is_dir($dir)) {
            $this->fail('scratch dir refused: ' . $dir);
        }
        $this->scratchDirs[] = $dir;
        return $dir;
    }

    private static function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach ((array) scandir($dir) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_dir($path)) {
                self::rrmdir($path);
            } else {
                @chmod($path, 0o644);
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
