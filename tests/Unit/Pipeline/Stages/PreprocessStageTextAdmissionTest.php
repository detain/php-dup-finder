<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Pipeline\Stages;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\Config;
use Phpdup\Pipeline\PipelineState;
use Phpdup\Pipeline\Stage;
use Phpdup\Pipeline\Stages\PreprocessStage;
use Symfony\Component\Console\Output\NullOutput;

/**
 * roster-S54 (fixes roster-031, owner-ruled arm a): the text tier's
 * size-admission gate MAX_TEXT_FILE_BYTES (8 MB) + skip-note + per-file
 * cancellation.
 *
 * Pins, one per acceptance leg:
 *  1. a >cap file is skipped-and-named — the scanNotes row carries the
 *     path, the measured size and the cap, and the file lands exactly in
 *     the no-blocks bucket (skippedFiles, the tier's existing carrier:
 *     pre-S54 it already holds text-tier zero-runs files, so the gate
 *     EXTENDS usage of summary.files_without_blocks / summary.scan_notes
 *     — no new emission key, no schema event);
 *  2. a <cap file analyses — the positive control at the MEASURED 4.6 MB
 *     case from the finding (4,823,443 bytes), plus a exactly-at-cap
 *     boundary file (admitted: the gate refuses only strictly-over);
 *  3. cancellation is polled PER FILE: a mid-tier cancel (raised while the
 *     run still holds un-admitted files) stops admission within ONE file
 *     of the signal, not one whole YIELD_EVERY batch; the files abandoned
 *     by the break land in no counter bucket — the partial-report-by-
 *     design shortfall the php tier already carries (shell-042 posture).
 *     The cancelledFiles counter that would close that balance-law leg
 *     does NOT exist at tip and is roster-031's routed remainder, owned by
 *     the shell/pipeline group — NOT re-implemented here (the plan routes
 *     it outside this step; see reviews/exec/roster-S54.impl.md for the
 *     named venue and consumer chain).
 *
 * Corpus files are runtime-synthesized byte-controlled into a tmpfs scratch
 * (NOT committed fixtures); fillers are comment-only lines so the roster-S60
 * first-character guard makes the admission-lane timing the honest signal,
 * and each under-cap clone carrier ends with the same small JS family so
 * 'analysed' means blocks on the floor, not merely an absent note.
 */
final class PreprocessStageTextAdmissionTest extends TestCase
{
    private const CAP = 8 * 1024 * 1024;

    /** The 4.6 MB case the finding measured — must still analyse. */
    private const MEASURED_CASE_BYTES = 4_823_443;

    /**
     * Shared clone family carried by every under-cap positive control and
     * its twin: >= MIN_RUN_TOKENS (24) and >= MIN_RUN_LINES (4) on purpose,
     * so an admitted carrier provably clears the harvest floors.
     */
    private const CLONE_TAIL = <<<'JS'
        function rosterS54CloneFamily($alpha, $beta, $gamma) {
            $total = $alpha + $beta * $gamma - 17;
            $scaled = $total * 2 + $beta;
            if ($scaled > 1000) { return $scaled - $total; }
            return $scaled + $alpha + $gamma;
        }

        JS;

    private string $dir;

    protected function setUp(): void
    {
        // tmpfs first (8 MB-class pins must never touch a full disk on this
        // program's hosts); portable fallback keeps CI happy where /dev/shm
        // does not exist.
        $base = is_dir('/dev/shm') && is_writable('/dev/shm') ? '/dev/shm' : sys_get_temp_dir();
        $this->dir = $base . '/phpdup-s54-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir);
    }

    public function testOversizedFileIsSkippedAndNamed(): void
    {
        $over = $this->dir . '/over.js';
        $this->synth($over, self::CAP + 1, withTail: true);
        $twinA = $this->dir . '/twin-a.js';
        $twinB = $this->dir . '/twin-b.js';
        $this->writeTwin($twinA);
        $this->writeTwin($twinB);

        $state = $this->runTier([$over, $twinA, $twinB]);

        $this->assertSame(1, $state->skippedFiles, 'the oversize file lands in the no-blocks bucket');
        $this->assertSame(2, $state->processedFiles, 'the healthy twin pair still analyses');
        $this->assertSame(0, $state->parseErrors);
        // Balance law (0.6 census, the tier joins it): every file in exactly
        // one bucket — 3 scanned == 0 reused + 2 processed + 1 skipped + 0 errors.
        $this->assertSame(
            3,
            $state->reusedFiles + $state->processedFiles + $state->skippedFiles + $state->parseErrors,
            'size admission keeps every tier file in exactly one bucket',
        );

        $admissionNotes = $this->admissionNotes($state);
        $this->assertCount(1, $admissionNotes, 'exactly one size-admission note');
        $note = $admissionNotes[0];
        $this->assertStringContainsString('over.js', $note, 'the note names the file');
        $this->assertStringContainsString((string) (self::CAP + 1), $note, 'the note names the measured size');
        $this->assertStringContainsString((string) self::CAP, $note, 'the note names the cap');
        $this->assertStringStartsWith('token tier: ', $note, 'the tier disclosure voice');
    }

    public function testFileAtExactlyCapIsAdmitted(): void
    {
        $at = $this->dir . '/at-cap.js';
        $this->synth($at, self::CAP, withTail: true);
        $twin = $this->dir . '/twin-cap.js';
        $this->writeTwin($twin);

        $state = $this->runTier([$at, $twin]);

        $this->assertSame([], $this->admissionNotes($state), 'size == cap is NOT oversize');
        $this->assertSame(2, $state->processedFiles, 'the at-cap file analyses down to blocks');
        $this->assertSame(0, $state->skippedFiles);
        $this->assertNotEmpty($state->blocks);
    }

    public function testMeasuredFourPointSixCaseStillAnalyses(): void
    {
        $big = $this->dir . '/measured-4-6.js';
        $this->synth($big, self::MEASURED_CASE_BYTES, withTail: true);
        $twin = $this->dir . '/twin-46.js';
        $this->writeTwin($twin);

        $state = $this->runTier([$big, $twin]);

        $this->assertSame([], $this->admissionNotes($state), 'the 4.6 MB case passes the gate');
        $this->assertSame(2, $state->processedFiles, 'and analyses to token-tier blocks');
        $this->assertSame(0, $state->skippedFiles);
        $this->assertSame(0, $state->parseErrors);
        foreach ($state->blocks as $b) {
            $this->assertSame('text', $b->kind);
        }
    }

    public function testCancellationMidTierIsPolledPerFile(): void
    {
        // 48 tiny distinct files: under the old per-batch check the loop
        // would drain all 48 after a cancel raised at the first boundary
        // (next check at file 64 — never reached). Per-file polling must
        // stop admission AT file 33: exactly one batch admitted.
        $files = [];
        for ($i = 0; $i < 48; $i++) {
            $f = $this->dir . '/c' . $i . '.js';
            $this->synth($f, 512 + $i, withTail: false, salt: (string) $i);
            $files[] = $f;
        }

        $state = $this->stateFor($files);
        $gen   = (new PreprocessStage(useCache: false))->iter($state, new NullOutput());

        $yields = 0;
        foreach ($gen as $yielded) {
            $yields++;
            $this->assertSame(Stage::Preprocessing, $yielded);
            $state->cancellation->cancel(); // lands mid-tier, 16 files remain
        }

        $this->assertSame(1, $yields, 'the tier stopped yielding after the boundary that carried the cancel');
        $this->assertSame(
            32,
            $state->processedFiles + $state->skippedFiles,
            'admission stopped within ONE file of the signal (32 admitted, not 48): '
            . 'the 16 abandoned files are the partial-report-by-design shortfall — '
            . 'closing it needs the cancelledFiles counter, roster-031\'s leg routed '
            . 'to the shell/pipeline group, deliberately NOT re-implemented here',
        );
        $this->assertSame(0, $state->parseErrors);
    }

    public function testPreCancelledTierAdmitsNothing(): void
    {
        $files = [];
        for ($i = 0; $i < 10; $i++) {
            $f = $this->dir . '/p' . $i . '.js';
            $this->synth($f, 512 + $i, withTail: false, salt: (string) $i);
            $files[] = $f;
        }

        $state = $this->stateFor($files);
        $state->cancellation->cancel();
        (new PreprocessStage(useCache: false))->run($state, new NullOutput());

        $this->assertSame(0, $state->processedFiles + $state->skippedFiles, 'the top-of-loop check precedes the first read');
        $this->assertSame([], $state->blocks);
        $this->assertSame([], $this->admissionNotes($state));
    }

    /** @param list<string> $files */
    private function runTier(array $files): PipelineState
    {
        $state = $this->stateFor($files);
        (new PreprocessStage(useCache: false))->run($state, new NullOutput());

        return $state;
    }

    /** @param list<string> $files */
    private function stateFor(array $files): PipelineState
    {
        $config = new Config(
            paths:        [$this->dir],
            exclude:      [],
            minBlockSize: 1,
            allowedKinds: ['text'],
            workers:      1,
        );
        $state         = new PipelineState($config);
        $state->files  = $files;

        return $state;
    }

    /** @return list<string> */
    private function admissionNotes(PipelineState $state): array
    {
        return array_values(array_filter(
            $state->scanNotes,
            static fn (string $note): bool => str_contains($note, 'MAX_TEXT_FILE_BYTES'),
        ));
    }

    private function writeTwin(string $path): void
    {
        file_put_contents($path, self::CLONE_TAIL . "// twin control line\n");
    }

    /**
     * Synthesize a byte-exact comment-filler .js file. Heredoc dedent makes
     * CLONE_TAIL start at column 0, so strlen is the literal block size;
     * the assertion below is the belt for that reading.
     */
    private function synth(string $path, int $bytes, bool $withTail, string $salt = ''): void
    {
        $tail   = $withTail ? self::CLONE_TAIL : '';
        $line   = "// roster-s54 filler " . ($salt !== '' ? $salt . ' ' : '') . "0123456789abcdef0123456789ab\n";
        $pad    = $bytes - strlen($tail) - ($tail !== '' ? 1 : 0);
        $this->assertGreaterThan(0, $pad, "synthesized body must fit $bytes bytes");
        $content = str_repeat($line, intdiv($pad, strlen($line)))
            . str_repeat(' ', $pad % strlen($line))
            . ($tail !== '' ? "\n" . $tail : '');
        $this->assertSame($bytes, strlen($content), 'byte-controlled corpus pin');
        file_put_contents($path, $content);
    }
}
