<?php
declare(strict_types=1);

namespace Phpdup\Pipeline;

final class DebugLogger
{
    /**
     * Handle state machine: null = closed / not yet opened (append may open),
     * resource = open log file, false = the lifecycle is parked terminal —
     * either the one open attempt failed, or the first mid-run WRITE failed
     * (once-S90 / php-dup-finder-once-199: disk full, lost mount) after the
     * single warning was surfaced. Append never retries either way; only a
     * close + reopen resets it. Every state is destructor-safe: close only
     * ever runs on a real resource.
     *
     * @var resource|false|null
     */
    private $handle = null;

    /**
     * Writer for the one-time write-failure warning — php://stderr resolved
     * lazily by {@see self::errorWriter()}; the property is a test seam so
     * pins can assert on the ACTUAL writer, not a rendered mirror (same
     * posture as MlPairClient's once-S70 degrade notice). Left un-narrowed
     * on purpose: a `resource|null` annotation would invite the static
     * analyser to collapse it to null, since in-class code only ever READS
     * it and the resource arrives from outside the class.
     */
    private mixed $errorStream = null;

    public function __construct(private readonly ?string $path)
    {
    }

    /**
     * CLI admission probe (once-S69 / php-dup-finder-once-079): can the
     * path be opened for append, checked BEFORE any DebugLogger exists?
     * Returns null when the path is usable (the probe handle is closed
     * again immediately) or a one-line failure reason otherwise. The
     * fopen is warning-suppressed — the caller renders exactly one clear
     * error line, so a mistyped path never pollutes the run with native
     * fopen diagnostics.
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
        }
        if ($this->handle === false) {
            return; // terminal: open failed once, or a write failed — no retry, no warning spam
        }
        $line = $message . "\n";
        // once-S90 / php-dup-finder-once-199: fwrite's result was ignored, so
        // a disk that filled mid-run dropped EVERY later entry in silence —
        // an audit artifact that silently truncates is worse than useless.
        // The native diagnostic is suppressed because this leg mints its own
        // single clear warning line (the admission-bypass open leg above
        // keeps its unsuppressed fopen warning as that rarer event's marker).
        // `!== strlen` covers all failure shapes: false, 0, and short writes
        // (a partial line on disk is itself misleading and must disable).
        $written = @fwrite($this->handle, $line);
        if ($written !== strlen($line)) {
            $this->disableAfterFailedWrite();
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