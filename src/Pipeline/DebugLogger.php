<?php
declare(strict_types=1);

namespace Phpdup\Pipeline;

/**
 * Append-only on-disk sink for the `-vvv` debug messages (the `--debug-log`
 * flag in docs/CLI.md). Three honesty legs share one contract — a broken or
 * bounded audit channel must never take the diagnosed run down with it, and
 * whatever IS on disk must stay attributable:
 *
 *  - every entry line carries a UTC ISO-8601 stamp and every fresh open
 *    writes a `── run @ <iso> pid=<pid> ──` banner, so a file that several
 *    runs append to (nightly daemons, the serve job pool) never degrades
 *    into one unattributable blob (once-164);
 *  - the sink meters its file against a byte ceiling and the crossing
 *    append stops it LOUDLY — stop-and-warn-once, chosen over
 *    truncate-and-marker because the write-failure law below already
 *    forbids eating evidence that is on disk (once-110);
 *  - a failed open or write parks the sink terminal after exactly one
 *    warning (php-dup-finder-once-079, once-S90 / php-dup-finder-once-199).
 */
final class DebugLogger
{
    /**
     * Default on-disk ceiling for a single debug-log file (once-110). The
     * ceiling guards growth, it is not an exact quota: each fresh open is
     * admitted with its run banner even when the file already sits at or
     * over the ceiling, so concurrent appenders can overshoot together by
     * a banner plus a marker each — bounded, and disclosed in docs/CLI.md.
     */
    public const MAX_LOG_BYTES = 8 * 1024 * 1024;

    /**
     * Handle state machine: null = closed / not yet opened (append may open),
     * resource = open log file, false = the lifecycle is parked terminal —
     * either the one open attempt failed, the first mid-run WRITE failed
     * (once-S90 / php-dup-finder-once-199: disk full, lost mount), or the
     * size ceiling stopped the logger (once-110) — in every case after the
     * single warning was surfaced. Append never retries either way; only a
     * close + reopen resets it. Every state is destructor-safe: close only
     * ever runs on a real resource.
     *
     * @var resource|false|null
     */
    private $handle = null;

    /**
     * Bytes the current open has metered: the existing file size read at
     * open plus every full line written since. Counted, not re-stat'd, so
     * the meter stays exact for the bytes this sink itself produces.
     */
    private int $bytes = 0;

    /**
     * Writer for the one-time warning — php://stderr resolved lazily by
     * {@see self::errorWriter()}; the property is a test seam so pins can
     * assert on the ACTUAL writer, not a rendered mirror (same posture as
     * MlPairClient's once-S70 degrade notice). Left un-narrowed on purpose:
     * a `resource|null` annotation would invite the static analyser to
     * collapse it to null, since in-class code only ever READS it and the
     * resource arrives from outside the class.
     */
    private mixed $errorStream = null;

    /**
     * @param int $maxBytes growth ceiling for the sink (once-110); the
     *                      default is the shipped ceiling, smaller values
     *                      exist for embedders and tests.
     */
    public function __construct(
        private readonly ?string $path,
        private readonly int $maxBytes = self::MAX_LOG_BYTES,
    ) {
        if ($maxBytes < 1) {
            throw new \InvalidArgumentException('debug log ceiling must be at least 1 byte');
        }
    }

    /**
     * CLI admission probe (once-S69 / php-dup-finder-once-079): can the
     * path be opened for append, checked BEFORE any DebugLogger exists?
     * Returns null when the path is usable (the probe handle is closed
     * again immediately) or a one-line failure reason otherwise. The
     * fopen is warning-suppressed — the caller renders exactly one clear
     * error line, so a mistyped path never pollutes the run with native
     * fopen diagnostics. The probe writes NOTHING (no banner): an absent
     * path still materializes as an empty file for the later real open.
     */
    public static function admissionProbe(string $path): ?string
    {
        $handle = @fopen($path, 'ab');
        if (!is_resource($handle)) {
            $last = error_get_last();
            // Greedy on purpose (once-S69 r1 / n-1): a ')' inside the path
            // must not stop the strip — the fopen label ends at the LAST
            // '): ' separator, since the OS reason never contains one.
            $reason = preg_replace('/^fopen\(.*\): /', '', (string) ($last['message'] ?? ''));
            return $reason === null || $reason === '' ? 'cannot open for writing' : $reason;
        }
        fclose($handle);
        return null;
    }

    public function append(string $message): void
    {
        if ($this->path === null) {
            return;
        }
        if ($this->handle === null) {
            // One open attempt per handle lifecycle (php-dup-finder-once-079):
            // the old retry-on-false leg fired a fresh fopen warning per debug
            // message — warning SPAM on every unwritable path. A single failed
            // open now parks the state terminal-false. This leg is only
            // reachable when the caller bypassed CLI admission (serve/watch
            // payloads) or the path broke mid-run; the one native warning
            // stays unsuppressed as the honest marker of that rare event.
            $this->handle = fopen($this->path, 'ab');
            if ($this->handle === false) {
                return;
            }
            // once-164: meter what the file already carries, then attribute
            // this run at the moment the channel opens — the banner is the
            // separator the shared file never had.
            $this->bytes = $this->meterExistingSize();
            $this->writeLine($this->runBanner());
            if ($this->handle === false) {
                // The banner write broke the channel — the once-S90 leg in
                // writeLine() already warned and parked.
                return;
            }
        }
        if ($this->handle === false) {
            return; // terminal: open failed, a write failed, or the ceiling stopped us — no retry, no warning spam
        }
        if ($this->bytes >= $this->maxBytes) {
            $this->stopAtCeiling();

            return;
        }
        // once-164: every entry carries its wall-clock minute in UTC — the
        // TimeseriesReporter lesson (host-local offsets render one instant
        // differently on different machines; a forensic log pins the zone).
        // A message that itself contains newlines keeps one stamp for its
        // first physical line — the debug() producers are line-shaped.
        $this->writeLine($this->stamp() . ' ' . $message . "\n");
    }

    /**
     * The stamped-instant authority for both entry lines and run banners
     * (ISO-8601, UTC-pinned).
     */
    private static function stamp(): string
    {
        return gmdate('Y-m-d\TH:i:s\Z');
    }

    /**
     * The fresh-open run separator (once-164): `── run @ <iso> pid=<pid> ──`.
     * getmypid() answers false only on pathological builds; the banner must
     * never be withheld over a missing pid, so it degrades to 0.
     */
    private function runBanner(): string
    {
        $pid = getmypid();

        return sprintf("── run @ %s pid=%s ──\n", self::stamp(), $pid === false ? '0' : (string) $pid);
    }

    /**
     * Size already on disk at fresh open, in bytes. Only plain files are
     * metered: foreign userland streams (the test doubles) may not
     * implement stat at all, and the missing one must never leak a warning
     * through this hot leg. Under-counting an exotic stream is harmless —
     * the bytes this sink writes are still metered exactly.
     */
    private function meterExistingSize(): int
    {
        $handle = $this->handle;
        if (!is_resource($handle)) {
            return 0;
        }
        $meta = stream_get_meta_data($handle);
        if ($meta['wrapper_type'] !== 'plainfile') {
            return 0;
        }
        $stat = @fstat($handle);

        return is_array($stat) ? (int) ($stat['size'] ?? 0) : 0;
    }

    /**
     * The sink's one write venue: a full-line fwrite plus the byte meter,
     * riding the once-S90 honesty leg — fwrite's result was once ignored and
     * a disk that filled mid-run dropped EVERY later entry in silence, an
     * audit artifact that silently truncates is worse than useless. The
     * native diagnostic is suppressed because disableAfterFailedWrite()
     * mints its own single clear warning line (the admission-bypass open
     * above keeps its unsuppressed fopen warning as that rarer event's
     * marker). `!== strlen` covers all failure shapes: false, 0, and short
     * writes (a partial line on disk is itself misleading and must disable).
     */
    private function writeLine(string $line): void
    {
        $handle = $this->handle;
        if (!is_resource($handle)) {
            return;
        }
        $written = @fwrite($handle, $line);
        if ($written !== strlen($line)) {
            $this->disableAfterFailedWrite();

            return;
        }
        $this->bytes += strlen($line);
    }

    /**
     * Park the logger at the size ceiling (once-110): flip the handle state
     * FIRST (the once-S90 re-entrancy law), write the marker straight to the
     * dying handle best-effort (if even the marker cannot land, the single
     * stderr warning below still names the stop), close, then surface
     * exactly one warning. Never throws — a broken audit channel must not
     * take the diagnosed run down with it.
     */
    private function stopAtCeiling(): void
    {
        $path = $this->path;
        $handle = $this->handle;
        $this->handle = false;
        if (is_resource($handle)) {
            @fwrite($handle, "── size ceiling ({$this->maxBytes} bytes) reached; later entries dropped ──\n");
            @fclose($handle);
        }
        $writer = $this->errorWriter();
        if (is_resource($writer)) {
            @fwrite($writer, "phpdup: warning: debug log $path reached its size ceiling of {$this->maxBytes} bytes — later entries dropped (debug logging disabled for the rest of this run)\n");
        }
    }

    /**
     * Park the logger terminal after a failed/short write: flip the handle
     * state FIRST (so a re-entrant append can never slip through), drop the
     * dying resource, then surface exactly one warning on stderr naming the
     * path. Never throws — the logger's whole contract is that a broken
     * audit channel must not take the diagnosed run down with it.
     */
    private function disableAfterFailedWrite(): void
    {
        $path = $this->path;
        $handle = $this->handle;
        $this->handle = false;
        if (is_resource($handle)) {
            @fclose($handle);
        }
        $writer = $this->errorWriter();
        if (is_resource($writer)) {
            @fwrite($writer, "phpdup: warning: debug log $path write failed — entries may be missing (debug logging disabled for the rest of this run)\n");
        }
    }

    /**
     * Resolve the warning writer: the injected resource when a test (or
     * embedder) supplied one, else php://stderr — the same "warning on
     * stderr, run keeps going" channel the ML sidecar notice and scanner
     * skip notes already use.
     *
     * @return resource|null
     */
    private function errorWriter()
    {
        if (is_resource($this->errorStream)) {
            return $this->errorStream;
        }
        $stderr = @fopen('php://stderr', 'w');
        return $stderr === false ? null : $stderr;
    }

    /**
     * Close the current handle (if any) and return the state machine to
     * "closed". Only a real resource is ever handed to fclose: a failed
     * open leaves handle === false, and fclose(false) raises a TypeError
     * during shutdown — turning a completed successful run into exit 255.
     */
    public function __destruct()
    {
        if (is_resource($this->handle)) {
            fclose($this->handle);
        }
        $this->handle = null;
    }
}
