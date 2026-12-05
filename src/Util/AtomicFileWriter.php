<?php
declare(strict_types=1);

namespace Phpdup\Util;

/**
 * The ONE tmp+rename+chmod home for publishing a whole file (once-S108,
 * php-dup-finder-once-230).
 *
 * Every durable-publishing writer in this repo — the framed stores
 * (IndexStore, ClusterCache), the parse tier (AstCache, TokenCache,
 * both through CacheBlob::write), the gate baseline (BaselineStore) and
 * the apply window's local landings (ApplyExtractor::placeLanding) —
 * lands its bytes through this method. The discipline each of them
 * adopted piecemeal (engine-S23's tmp-before-publish for blobs,
 * once-056's fsync-and-recount for the baseline, once-S32's rename for
 * member rewrites, once-S88's sibling-temp for report artifacts) is one
 * sequence here, so the corrupt-tail window closes in ALL of them at
 * once: a crash between "partial bytes" and "handover" can only ever
 * strand a uniquely named temp — the trusted final name is observed
 * whole or not at all, and readers never race a half-written file.
 *
 * The sequence, strongest-leg-first (the once-056 posture applied to
 * the whole family):
 *
 *  1. claim an EXCLUSIVE temp beside the target — `fopen(..., 'x')`, so
 *     a name this process does not own is never truncated, and the
 *     pid+random suffix means two concurrent publishers of the same key
 *     can never share a temp;
 *  2. hold LOCK_EX on that temp while the bytes stream in (belt and
 *     braces for the stream itself — rename() atomicity is what
 *     actually guarantees whole-file readers);
 *  3. flush, optionally fsync (see the durability knob below), and
 *     RE-COUNT the closed file: a full-count fwrite is not truth until
 *     the landed size agrees (a stream can lose bytes at close);
 *  4. run the MODE leg on the temp, while it is still invisible under
 *     the final name (the engine-025 geometry — the entry never exists
 *     at its trusted path under the umask mode);
 *  5. rename over the target. Two racing publishers settle last-rename-
 *     wins, each side a whole file; the loser's temp is simply gone
 *     from under its own name, never interleaved into the winner.
 *
 * Every failure path removes its own temp and reports the litter when
 * the disk refuses to give it back; the previous bytes at the target
 * stand untouched on all of them.
 *
 * **The mode decision, per writer (the finding demands the chmod be
 * part of the discipline, stated honestly per call site):**
 *  - cache-family blobs (IndexStore, ClusterCache, CacheBlob::write for
 *    AstCache/TokenCache): absolute 0o600 via the caller's
 *    `CacheBlob::lockMode()` leg — cached ASTs embed every string
 *    literal of the scanned source (engine-020), so they are private by
 *    default, and a refused lockdown routes into the family's one
 *    aggregate counter, never into silence (once-S89). The venue takes
 *    the leg as a callable precisely so that counter and its test seam
 *    keep owning the verdict;
 *  - the gate baseline (BaselineStore): absolute 0o644 — a baseline is
 *    a CI gate artifact read by other jobs and (through the
 *    first-run/accept flow) by other humans, the report posture. The
 *    step fixes the intent instead of inheriting a umask that could
 *    silently starve the gate's readers;
 *  - the apply window's member landings (ApplyExtractor): NO mode leg
 *    here (pass mode null and no leg) — the source-preserved posture
 *    (once-S33's arrived-mode promise) re-applies the member's own
 *    permission AFTER the rename inside the rollback window, which is
 *    window logic, not publish logic, and stays where it stands.
 *
 * **Durability knob:** `$fsync` asks for the flush-then-fsync leg the
 * baseline gate earned in once-056 (a power loss must not resurrect an
 * empty shell under the final name). Cache entries pass false: a lost
 * cache entry is an honest recompute, and fsync-per-blob would tax
 * every warm save with a round trip the data cannot need.
 *
 * **Upstream candidate (recorded per the plan row):** the posture is
 * the same one sugar-core's AtomicJsonFile offers; adopting the vendor
 * seam needs the sugar-core re-pin owned by once-002's lane, which is
 * NOT this lane's door (no composer, no vendor deps). This class is the
 * legitimate local home until that re-pin lands — when it does, the
 * five writers below re-point at the vendor seam without any change to
 * their (rendered) failure grammars, because all five already speak
 * only this method's result.
 */
final class AtomicFileWriter
{
    private function __construct()
    {
    }

    /**
     * Publish $contents at $path atomically; the returned record decides
     * how the caller's contract phrases the outcome.
     *
     * Never throws, never counts, never logs — this is the mechanism.
     * The caller owns the grammar: the cache family maps a failed record
     * onto CacheBlob::noteWriteFailure(), the throwing writers render
     * RuntimeException/ReportWriteException sentences from the leg and
     * counters.
     *
     * @param string                       $path     final target (native path; scheme-bearing
     *                                                targets are the CALLER's carve-out — this
     *                                                venue only ever speaks rename(2))
     * @param string                       $contents the complete payload bytes, framed or raw as
     *                                                the caller's format demands
     * @param int|null                     $mode     absolute permission bits to force on the temp
     *                                                before publication, or null to leave the
     *                                                mode question to the caller
     * @param (callable(string):bool)|null $chmodLeg privacy-leg override given the TEMP path —
     *                                                the cache family passes its counting,
     *                                                seam-equipped lockMode so one chmod venue
     *                                                keeps serving the whole family (once-S89)
     * @param bool                         $fsync    durability leg (see the class posture; the
     *                                                baseline passes true, recomputable caches
     *                                                pass false)
     */
    public static function writeTempAtomic(
        string $path,
        string $contents,
        ?int $mode,
        ?callable $chmodLeg = null,
        bool $fsync = false,
    ): AtomicWriteResult {
        $expected = strlen($contents);
        $temp     = self::mintTempName($path);

        // Leg 1 — exclusive claim. A refused 'x' open minted nothing,
        // so there is deliberately no cleanup here: a name this process
        // does not own is never this venue's to unlink.
        [$handle, $diagnostic] = self::attempt(static fn () => fopen($temp, 'x'));
        if (!is_resource($handle)) {
            return self::failed(AtomicWriteResult::LEG_CREATE, $temp, $expected, 0, $diagnostic);
        }

        // Leg 2 — the temp is ours; serialize its own stream.
        [$locked, $lockDiagnostic] = self::attempt(static fn () => flock($handle, LOCK_EX));
        if ($locked !== true) {
            fclose($handle);
            return self::failedWithCleanup(AtomicWriteResult::LEG_LOCK, $temp, $expected, $lockDiagnostic);
        }

        // Leg 3 — bytes, flush, optional durability; one tuple because
        // the three are one decision (a later leg failing invalidates
        // the earlier counts exactly the same way).
        [$stream, $streamDiagnostic] = self::attempt(static function () use ($handle, $contents, $fsync): array {
            $written      = fwrite($handle, $contents);
            $flushed      = fflush($handle);
            $synced       = $flushed && (!$fsync || fsync($handle));
            flock($handle, LOCK_UN);
            fclose($handle);
            return [$written, $flushed, $synced];
        });
        $written = is_array($stream) ? $stream[0] : false;
        $flushed = is_array($stream) ? $stream[1] : false;
        $synced  = is_array($stream) ? $stream[2] : false;
        if ($written === false || $written !== $expected || $flushed !== true || $synced !== true) {
            return self::failedWithCleanup(
                AtomicWriteResult::LEG_STREAM,
                $temp,
                $expected,
                $streamDiagnostic,
                written: is_int($written) ? $written : 0,
                fsyncFailed: $synced === false,
            );
        }

        // Leg 3b — the write count is not truth until the closed file
        // agrees with it (the once-056 short-write-at-close catch).
        [$landed, $sizeDiagnostic] = self::attempt(static fn () => filesize($temp));
        if ($landed !== $expected) {
            return self::failedWithCleanup(
                AtomicWriteResult::LEG_LANDED,
                $temp,
                $expected,
                $sizeDiagnostic,
                written: $expected,
                landed: is_int($landed) ? $landed : 0,
            );
        }

        // Leg 4 — the mode leg runs on the invisible temp (engine-025
        // geometry): the family passes its counting lockMode, the
        // baseline passes only a mode and gets the primitive.
        $modeRefused = false;
        if ($chmodLeg !== null) {
            [$legOk, $modeDiagnostic] = self::attempt(static fn () => $chmodLeg($temp));
            $modeRefused             = $legOk !== true;
            if ($modeRefused) {
                // The leg itself owns its failure reporting (counting,
                // seams, its own aggregate note); the venue only records
                // that the publish continued WITHOUT the lockdown.
                unset($modeDiagnostic);
            }
        } elseif ($mode !== null) {
            [$chmodded, $modeDiagnostic] = self::attempt(static fn () => @chmod($temp, $mode));
            $modeRefused                 = $chmodded !== true;
            unset($modeDiagnostic);
        }

        // Leg 5 — the handover. rename(2) is the atomicity; nothing
        // between legs 4 and 5 can leave the final name observable
        // half-written.
        [$moved, $renameDiagnostic] = self::attempt(static fn () => rename($temp, $path));
        if ($moved !== true) {
            return self::failedWithCleanup(
                AtomicWriteResult::LEG_PUBLISH,
                $temp,
                $expected,
                $renameDiagnostic,
                written: $expected,
                landed: $expected,
                modeRefused: $modeRefused,
            );
        }

        return new AtomicWriteResult(
            contentOk: true,
            modeRefused: $modeRefused,
            temp: $temp,
            expected: $expected,
            written: $expected,
            landed: $expected,
        );
    }

    /**
     * The one temp-naming scheme: beside the target, pid-scoped, and
     * random-suffixed so two publishers of the same key can never claim
     * one name. The '.tmp' tail is load-bearing at the cache dirs: the
     * load-time sweeps (once-S36) prune exactly the entry suffixes
     * ('*.idx', '*.cache', '*.tok'), and a stranded temp wearing a
     * .tmp tail is no sweep's business — it can never be mistaken for
     * (or pruned as) a cache entry, and it never publishes one.
     */
    private static function mintTempName(string $path): string
    {
        return $path . '.' . getmypid() . '.' . bin2hex(random_bytes(6)) . '.tmp';
    }

    /**
     * Shape a failure the venue still has to clean up after: remove the
     * temp, and when even the removal is refused, say so in the record
     * (the litter clause every throwing consumer renders).
     */
    private static function failedWithCleanup(
        string $leg,
        string $temp,
        int $expected,
        string $diagnostic,
        int $written = 0,
        int $landed = 0,
        bool $fsyncFailed = false,
        bool $modeRefused = false,
    ): AtomicWriteResult {
        [$removed, $litterDiagnostic] = self::attempt(static fn () => unlink($temp));
        $littered                     = $removed === false && (is_link($temp) || is_file($temp));

        return new AtomicWriteResult(
            contentOk: false,
            modeRefused: $modeRefused,
            failedLeg: $leg,
            temp: $temp,
            expected: $expected,
            written: $written,
            landed: $landed,
            fsyncFailed: $fsyncFailed,
            diagnostic: $diagnostic,
            tempLittered: $littered,
            litterDiagnostic: $littered ? $litterDiagnostic : '',
        );
    }

    /** A failure that minted nothing to clean up (the 'x' refusal owns no name). */
    private static function failed(
        string $leg,
        string $temp,
        int $expected,
        int $written,
        string $diagnostic,
    ): AtomicWriteResult {
        return new AtomicWriteResult(
            contentOk: false,
            failedLeg: $leg,
            temp: $temp,
            expected: $expected,
            written: $written,
            diagnostic: $diagnostic,
        );
    }

    /**
     * Runs $operation under a scoped error handler that captures the
     * first diagnostic the stream machinery emits — the same posture
     * the report venue and the hash gate take, so a failed syscall here
     * neither sprays a raw warning into a machine-parsed stream nor
     * leaves the failure riding in process-global error state for some
     * later arm to misattribute.
     *
     * (The third in-repo copy of this idiom; hoisting the trait's and
     * IndexStore's into this venue is a closeout rider, not a silently
     * widened diff.)
     *
     * @param callable(): mixed $operation
     * @return array{0: mixed, 1: string} the operation result plus the captured diagnostic ('' when none)
     */
    private static function attempt(callable $operation): array
    {
        $diagnostic = '';
        set_error_handler(
            static function (int $severity, string $message) use (&$diagnostic): bool {
                if ($diagnostic === '') {
                    $diagnostic = $message;
                }
                return true;
            }
        );
        try {
            $result = $operation();
        } finally {
            restore_error_handler();
        }

        return [$result, $diagnostic];
    }
}
