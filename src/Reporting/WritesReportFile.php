<?php
declare(strict_types=1);

namespace Phpdup\Reporting;

/**
 * The fail-loud file-output venue shared by every writer on the report
 * surface (php-dup-finder-once-040, php-dup-finder-output-024).
 *
 * Reporters that emit to a file path — JSON, SARIF, GitLab SAST,
 * Checkstyle, CSV, Prometheus, Graphviz, PlantUML, Timeseries, HTML, Diff,
 * RefactorTest, RefactorPatch — and the corpus/apply sinks that share the
 * venue (FuzzCorpusGenerator, ApplyExtractor) call these methods instead of
 * duplicating a directory-creation + write sequence.
 *
 * The doctrine of the venue: a write either lands byte-for-byte or throws
 * {@see ReportWriteException}. Nothing in here swallows. The historical
 * suppressed-mkdir + unchecked-write pair reported success on a disk that
 * took none of the bytes — the silent-success class this trait kills.
 * Admission is part of that doctrine (output-S06, php-dup-finder-output-008):
 * a plain-leg target already planted as a symbolic link is refused, naming
 * its target — the sweep's rule spoken on the write side, "a link is removed
 * AS a link, never written through". The atomic leg needs no leaf refusal by
 * design: its temp+rename swaps the link itself, so no byte ever travels
 * through it (reviewer-verified once-S88 equivalence).
 * Native admission speaks to native paths only (output-S31, SHELL-CONV-12):
 * a target carrying a stream-wrapper scheme is addressed entirely to the
 * wrapper, so the venue creates no native parent for it — recursive mkdir
 * of dirname('scheme://x') is creation of a literal 'scheme:' directory in
 * the working directory, the litter this carve-out ends.
 * The one intentional variety is {@see appendFile()}, the documented
 * stream-append exception (output-S54 §54): it appends under LOCK_EX for
 * the growing timeseries ledger, with the identical byte accounting.
 * The venue offers two whole-file postures: {@see writeFile()} places a
 * fresh file byte-for-byte-or-throw, and {@see writeFileAtomic()}
 * (once-S88, php-dup-finder-once-111) replaces an existing artifact through
 * a private sibling temp plus rename, so an interrupted overwrite can never
 * leave a torn half-old/half-new file at the trusted name.
 * Sink dispatch (once-011, E-10): the address `-` — and its spelled-out
 * twin `/dev/stdout` — names the process stdout, not a file called "-".
 * The whole-file legs write the bytes to the stream under the same
 * byte-for-byte-or-throw accounting instead of planting a literal `./-`
 * (which, being a RELATIVE name, moved with the working directory — the
 * litter this dispatch ends). The atomic leg refuses the address with the
 * way-forward sentence: stdout has no name to swap a temp under.
 *
 * Consumers call {@see writeFile()} (or {@see appendFile()}) from their own
 * public `writeTo()` method, which is the contract expected by ReportStage:
 * a throw there means the stage never prints its success line.
 *
 * @see JsonReporter     for a canonical consumer
 * @see SarifReporter    for SARIF-shaped output
 * @see CsvReporter      for delimited output
 */
trait WritesReportFile
{
    /**
     * Creates the parent directory of `$path` if it does not exist, then
     * writes the full `$content` string to `$path`, and demands that every
     * byte landed. A refused open, a short write, or a directory that can
     * be neither found nor created throws {@see ReportWriteException}
     * naming the target and the byte delta — never a silent success.
     *
     * Directory creation uses mode `0775` recursively, exactly as the
     * historic swallow did; what changed is that its failure is now a
     * named, non-zero exit instead of a missing file with an "ok" line.
     *
     * A target already planted as a symbolic link is refused before any
     * byte is attempted (output-S06): the venue writes to the name it was
     * addressed with, never through a link routed under that name.
     *
     * A target addressed to a stream wrapper (carrying a `scheme://`
     * prefix) skips native parent-directory creation entirely
     * (output-S31): the wrapper owns the whole address, directories
     * included — see {@see ensureParentDirectory()}.
     *
     * The sink addresses `-` and `/dev/stdout` (once-011, E-10) place the
     * bytes on the process stdout under the same accounting — see
     * {@see writeStdoutSink()}; they create no parents and admit no links,
     * because no filesystem name is addressed at all.
     *
     * @param string $path    Absolute or relative file path to write to, or a stdout sink address.
     * @param string $content The complete serialized report content.
     */
    protected function writeFile(string $path, string $content): void
    {
        if (self::isStdoutSinkAddress($path)) {
            $this->writeStdoutSink($path, $content);
            return;
        }

        $this->ensureParentDirectory($path);
        $this->refuseLinkRoutedTarget($path, 'writing');

        $expected = strlen($content);
        [$written, $diagnostic] = self::attempt(static fn () => file_put_contents($path, $content));
        if ($written === false || $written !== $expected) {
            throw ReportWriteException::writeFailed(
                $path,
                $diagnostic,
                $expected,
                is_int($written) ? $written : 0,
            );
        }
    }

    /**
     * The documented stream-append exception (output-S54): appends
     * `$content` to `$path` under `FILE_APPEND | LOCK_EX` — the growing
     * timeseries ledger wants an append, not a rewrite of its history —
     * but with the same fail-loud contract as {@see writeFile()}: the
     * bytes this call intended must land, or {@see ReportWriteException}
     * says so with the byte delta. A scheme-bearing target skips native
     * parent creation on this leg too (output-S31, shared admission).
     *
     * @param string $path    File to append to (created, with parents, when absent), or a stdout sink address.
     * @param string $content The line (and newline) to append.
     */
    protected function appendFile(string $path, string $content): void
    {
        if (self::isStdoutSinkAddress($path)) {
            // once-011 (E-10): a stdout stream has no history to append
            // around — the dispatch lands the bytes exactly once, under the
            // same accounting, with the 'appending' voice preserved.
            $this->writeStdoutSink($path, $content, 'appending');
            return;
        }

        $this->ensureParentDirectory($path);
        $this->refuseLinkRoutedTarget($path, 'appending');

        $expected = strlen($content);
        [$written, $diagnostic] = self::attempt(
            static fn () => file_put_contents($path, $content, FILE_APPEND | LOCK_EX)
        );
        if ($written === false || $written !== $expected) {
            throw ReportWriteException::writeFailed(
                $path,
                $diagnostic,
                $expected,
                is_int($written) ? $written : 0,
                'appending',
            );
        }
    }

    /**
     * once-S88 (php-dup-finder-once-111): the ATOMIC sibling of
     * {@see writeFile()} — whole-file replace via a private sibling temp
     * plus rename, for artifacts a human trusts without opening.
     *
     * {@see writeFile()} already guarantees byte-for-byte-or-throw; what it
     * cannot promise is the FAILURE shape: a direct file_put_contents over
     * an existing file truncates first, so a short write leaves a torn
     * artifact — half old bytes, half new. rename(2) over an existing
     * target is atomic on POSIX: a reader sees the previous complete
     * version or the new complete version, never a mixture. The temp name
     * carries the artifact name plus random bytes, so concurrent writers
     * over one directory cannot clash on the temp; the race settles
     * last-writer-whole-file-wins. Consumers keep the single-venue law
     * (their source stays free of raw write primitives — pinned by
     * RefactorPatchReporterTest) and opt into atomicity per call site:
     * today the F1a apply.diff and F1b apply-summary.md legs of
     * RefactorPatchReporter, where an interrupted overwrite used to be
     * able to half-rewrite the whole artifact (php-dup-finder-once-111).
     *
     * On any failure the created temp is removed with the same race
     * posture as {@see removeOwnedName()} — litter the disk refuses to
     * give up is named in the raised exception, chained to the primary
     * failure — and the target keeps its previous bytes untouched.
     *
     * @param string $path    Target file to replace atomically.
     * @param string $content The complete new bytes.
     */
    protected function writeFileAtomic(string $path, string $content): void
    {
        if (self::isStdoutSinkAddress($path)) {
            // once-011 (E-10): way-forward refusal, not silence. The atomic
            // posture is rename(2) over a NAME; a stream has no name to
            // swap, so no atomically-replaceable artifact can live here.
            throw new ReportWriteException(sprintf(
                'atomically replacing %s refused: the address names the process stdout, which has no file name for '
                . 'the temp-plus-replace dance. This sink writes a named artifact a reader trusts without opening — '
                . 'point it at a real file path; whole-report stdout output rides the file-sink flags that speak '
                . '"-" (see docs/CLI.md, stdout sink). No bytes were written.',
                $path,
            ));
        }

        $dir      = dirname($path);
        $this->ensureParentDirectory($path);
        $temp     = $dir . DIRECTORY_SEPARATOR . '.' . basename($path) . '.' . bin2hex(random_bytes(8));
        $expected = strlen($content);

        try {
            [$written, $diagnostic] = self::attempt(static fn () => file_put_contents($temp, $content));
            if ($written === false || $written !== $expected) {
                throw ReportWriteException::writeFailed(
                    $temp,
                    $diagnostic,
                    $expected,
                    is_int($written) ? $written : 0,
                );
            }
            [$moved, $renameDiagnostic] = self::attempt(static fn () => rename($temp, $path));
            if ($moved !== true) {
                throw new ReportWriteException(sprintf(
                    'renaming %s over %s failed: %s — the target keeps its previous bytes',
                    $temp,
                    $path,
                    $renameDiagnostic !== '' ? $renameDiagnostic : 'no diagnostic recorded',
                ));
            }
        } catch (\Throwable $failure) {
            [$removed, $unlinkDiagnostic] = self::attempt(static fn () => unlink($temp));
            if ($removed === false && (is_link($temp) || is_file($temp))) {
                $failure = new ReportWriteException(
                    $failure->getMessage()
                        . '; the temporary file ' . $temp . ' could not be removed either ('
                        . ($unlinkDiagnostic !== '' ? $unlinkDiagnostic : 'no diagnostic recorded') . ')',
                    0,
                    $failure,
                );
            }
            throw $failure;
        }
    }

    /**
     * Creates `$dir` recursively when absent — loudly.
     *
     * A creation that fails while the directory still does not exist
     * throws {@see ReportWriteException}; the race where another process
     * wins the mkdir between the `is_dir` test and the call is resolved
     * by the re-check, exactly as the old suppressed arm did, except the
     * losing branch now names the directory instead of proceeding to
     * write into nothing.
     *
     * output-S06 (php-dup-finder-output-008): an addressed directory that
     * exists as a symbolic link refuses the admission outright — its
     * realpath diverges from the expected non-link path, so every byte
     * this venue would later place under the addressed name would land
     * somewhere the caller never named. The refusal speaks the same
     * fail-loud sentence the creation failure already uses.
     *
     * E-55 (php-dup-finder-once-182): the creation-failure sentence is
     * actionable, not a raw PHP error echo. The captured mkdir diagnostic
     * ("mkdir(): No such file or directory" and its errno family) is
     * mapped through {@see describeMkdirFailure()} into a plain-language
     * refusal in this venue's voice — 'the target exists and is not a
     * directory'-style. Nothing is suppressed and nothing proceeds: every
     * former raw-leak path still raises {@see ReportWriteException} with
     * the same exit shape, only speaking a sentence an operator can act
     * on instead of a C library string wearing a function name.
     *
     * @param string $dir Directory path to ensure.
     */
    protected function ensureDirectory(string $dir): void
    {
        if ($dir === '' || $dir === '.') {
            return; // no directory addressed — nothing to admit or create
        }

        if (!self::carriesStreamWrapperScheme($dir) && is_link($dir)) {
            $resolved = realpath($dir);
            throw new ReportWriteException(sprintf(
                'creating directory %s failed: %s is a symbolic link (target %s); its real path %s diverges from the '
                . 'expected non-link path — the venue never creates or writes through a link-routed directory',
                $dir,
                $dir,
                self::describeLinkTarget($dir),
                $resolved !== false ? $resolved : 'does not resolve',
            ));
        }

        if (is_dir($dir)) {
            return;
        }

        [$created, $diagnostic] = self::attempt(static fn () => mkdir($dir, 0o775, true));
        if ($created === false && !is_dir($dir)) {
            throw ReportWriteException::directoryUnreachable($dir, self::describeMkdirFailure($diagnostic));
        }
    }

    /**
     * Parent admission for a write target (output-S31, SHELL-CONV-12):
     * ensure the addressed path's directory — UNLESS the target carries a
     * stream-wrapper scheme, in which case the venue creates nothing
     * native at all. dirname('scheme://x') is the native RELATIVE path
     * 'scheme:/', so the recursive mkdir this leg used to run minted a
     * literal 'scheme:' directory inside whatever directory the process
     * happened to work in — the empty 'shortsink:' and
     * 's44b-lying-disk:' roots the wrapper tests littered across the
     * repo on every suite run. A wrapper-addressed target is addressed
     * ENTIRELY to the wrapper: it receives the literal string and owns
     * its own routing, directories included. This is the same native /
     * wrapper line output-S06 drew for the leaf-link probe — native
     * admission speaks to native paths only.
     *
     * @param string $path The write target whose parent may need creating.
     */
    private function ensureParentDirectory(string $path): void
    {
        if (self::carriesStreamWrapperScheme($path)) {
            return;
        }

        $this->ensureDirectory(dirname($path));
    }

    /**
     * once-011 (E-10): the two spellings of "write to the process stdout".
     * `-` is the tool-convention dash (git, curl, GNU stdio family); the
     * venue treats it as an ADDRESS, never as the relative file name it
     * once planted — and being relative, that litter moved with whatever
     * directory the process happened to run in. `/dev/stdout` is the same
     * fd spelled as a path; on platforms without the device node the
     * address still means the same stream, so the dispatch answers it
     * there too.
     */
    private static function isStdoutSinkAddress(string $path): bool
    {
        return $path === '-' || $path === '/dev/stdout';
    }

    /**
     * Sink leg of the dispatch (once-011, E-10): place `$content` on the
     * process stdout with the identical fail-loud byte accounting as the
     * file legs — a refused open, a short stream write, or a closed pipe
     * lands as a {@see ReportWriteException} naming the addressed sink and
     * the delta, never as a silent success. This leg speaks the STREAM
     * primitives (fopen/fwrite on php://stdout), not a file write: no
     * filesystem name is addressed, so the venue's whole native-admission
     * family — parent creation, the leaf-link refusal — is simply not in
     * play (pinned as an invariant by WritesReportFileTest's exactly-three
     * guarded file_put_contents census: the stdout leg must not join it).
     */
    private function writeStdoutSink(string $address, string $content, string $verb = 'writing'): void
    {
        $expected = strlen($content);
        [$written, $diagnostic] = self::attempt(static function () use ($content) {
            $stream = fopen('php://stdout', 'wb');
            if ($stream === false) {
                return false;
            }
            $bytes = fwrite($stream, $content);
            fclose($stream);
            return $bytes;
        });
        if ($written === false || $written !== $expected) {
            throw ReportWriteException::writeFailed(
                $address,
                $diagnostic,
                $expected,
                is_int($written) ? $written : 0,
                $verb,
            );
        }
    }

    /**
     * once-074 (step once-S65, r1 MEDIUM-1 fold): remove `$dir`'s stale
     * generation of entries THIS consumer can mint, before the current run
     * writes its own — the single removal-semantics site shared by every
     * directory-writing reporter (output-S55's convergence law: a write, a
     * directory, and now a sweep all fail loud from one venue).
     *
     * `$pattern` is the caller's OWNED_* constant — the exact image of the
     * names that writer mints — and `$what` is the singular noun its refusal
     * messages speak with. The doctrine, unchanged from the three bodies
     * this replaces: list `$dir` once through {@see attempt()} (a directory
     * that cannot be listed cannot be proven clean — refuse, naming it);
     * touch only string entries matching `$pattern` that are regular files
     * or symlinks (a link is removed AS a link, never written through; a
     * directory or exotic type wearing an owned name is user content the
     * reporter could not have minted and survives — the current run's own
     * write fails loudly on it if the name is ever needed). Everything
     * outside the pattern survives, at every level: one dir is listed,
     * nothing is recursed. A removal the disk refused while the name is
     * still there raises {@see ReportWriteException}; one that raced away is
     * already clean — the same race posture as {@see ensureDirectory()}.
     * A mixed-generation surface is exactly the silent success the venue
     * exists to kill, so the CLI prints the `phpdup:` line and exits 1 over
     * an honest refusal instead of a success line over stale bytes.
     *
     * @param string $dir     The output directory to clear of this generation's predecessors.
     * @param string $pattern Ownership regex over bare entry names (the caller's OWNED_* constant).
     * @param string $what    Singular noun for the refusal messages ('report page', 'refactor patch', ...).
     */
    protected function sweepOwnedNames(string $dir, string $pattern, string $what): void
    {
        [$entries, $diagnostic] = self::attempt(static fn () => scandir($dir));
        if (!is_array($entries)) {
            throw new ReportWriteException(sprintf(
                'sweeping stale %s in %s failed: directory cannot be listed (%s)',
                $what,
                $dir,
                $diagnostic !== '' ? $diagnostic : 'no diagnostic recorded',
            ));
        }
        foreach ($entries as $entry) {
            if (!is_string($entry) || preg_match($pattern, $entry) !== 1) {
                continue; // not a name this reporter can mint — never its business
            }
            $path = $dir . DIRECTORY_SEPARATOR . $entry;
            if (is_link($path)) {
                $this->removeOwnedName($path, $what);
                continue;
            }
            if (is_file($path)) {
                $this->removeOwnedName($path, $what);
            }
        }
    }

    /**
     * Unlink one owned name — or say so (race posture identical to the old
     * per-reporter arms and to {@see ensureDirectory()}: refused-and-still-
     * there is a refusal that names the path; raced-away is already clean).
     */
    private function removeOwnedName(string $path, string $what): void
    {
        [$ok, $diagnostic] = self::attempt(static fn () => unlink($path));
        if ($ok === false && (is_link($path) || is_file($path))) {
            throw new ReportWriteException(sprintf(
                'removing stale %s %s failed: %s',
                $what,
                $path,
                $diagnostic !== '' ? $diagnostic : 'no diagnostic recorded',
            ));
        }
    }

    /**
     * output-S06 (php-dup-finder-output-008): the plain-leg admission — a
     * pre-existing leaf symlink under the addressed name throws before any
     * byte is attempted, naming the link target in the apply spine's voice
     * ({@see \Phpdup\Refactor\ApplyExtractor::confinePath()}). Writing
     * through such a link would land the report outside the path every
     * caller (and, through them, ReportStage's success line) believes it
     * addressed. The atomic leg is exempt by doctrine, not omission: its
     * rename swaps the link itself, so no byte ever travels through it.
     */
    private function refuseLinkRoutedTarget(string $path, string $verb): void
    {
        // A wrapper-addressed target has no native filesystem link to
        // refuse — the literal string is handed to the wrapper, which owns
        // its own routing (probing it with is_link() would even fire the
        // wrapper's url_stat). Native admission only.
        if (self::carriesStreamWrapperScheme($path) || !is_link($path)) {
            return;
        }

        throw new ReportWriteException(sprintf(
            '%s %s refused: the existing target is a symbolic link (target %s); writing through it would land bytes '
            . 'outside the path addressed. No bytes were written.',
            $verb,
            $path,
            self::describeLinkTarget($path),
        ));
    }

    /**
     * Stream-wrapper URI grammar (RFC 3986 scheme + '://') — the one shape
     * of write target the leaf-link admission does not speak to.
     */
    private static function carriesStreamWrapperScheme(string $path): bool
    {
        return preg_match('#^[a-zA-Z][a-zA-Z0-9+.\-]*://#', $path) === 1;
    }

    /**
     * Best-effort link target for a refusal diagnostic — readlink can
     * itself fail (racing unlink); the diagnostic never fabricates one
     * (same posture as the apply spine's describeLinkTarget).
     */
    private static function describeLinkTarget(string $path): string
    {
        $target = @readlink($path);

        return $target === false ? 'unreadable' : $target;
    }

    /**
     * E-55 (php-dup-finder-once-182): the mkdir errno family spoken in the
     * venue's refusal voice instead of the raw PHP error echo. {@see
     * attempt()} captures whatever the stream machinery printed — on the
     * creation leg that is a C error string wearing a function name
     * ('mkdir(): File exists', 'mkdir(): Not a directory', ...). The
     * operator cannot act on a decoration; they can act on a shape. Each
     * mapped branch names what the disk looks like and what to do about
     * it; the unmapped arm keeps the captured reason as evidence minus the
     * 'mkdir(): ' prefix, so even an exotic errno arrives as a sentence.
     * The refusal itself never moves: this returns the reason clause of a
     * throw, and no branch here lets a creation "succeed" — the same loud
     * {@see ReportWriteException}, the same non-zero exit.
     */
    private static function describeMkdirFailure(string $diagnostic): string
    {
        if ($diagnostic === '') {
            return 'no diagnostic recorded';
        }
        if (str_contains($diagnostic, 'File exists')) {
            return 'the target exists and is not a directory — remove or rename the file '
                . 'blocking that name, or address a different path';
        }
        if (str_contains($diagnostic, 'Not a directory')) {
            return 'a parent of the path exists and is not a directory — the venue cannot create '
                . 'a path through a file; choose a target whose whole parent chain is directories';
        }
        if (str_contains($diagnostic, 'Permission denied')) {
            return 'the parent directory denies write access (Permission denied) — run from a '
                . 'writable location or address the path under one';
        }
        if (str_contains($diagnostic, 'No such file or directory')) {
            return 'a component of the path vanished while it was being created, or the working '
                . 'directory itself no longer exists — re-run the write from a stable location';
        }

        $reason = preg_replace('/^mkdir(\([^)]*\))?:\s*/', '', $diagnostic) ?? $diagnostic;
        if (trim($reason) === '') {
            return 'no diagnostic recorded';
        }

        return 'the filesystem refused the creation (' . trim($reason) . ')';
    }

    /**
     * Runs `$operation` under a scoped error handler that captures the
     * first diagnostic the stream machinery emits, and restores the
     * previous handler in a `finally` — so a failed write neither sprays
     * a raw warning at the user's terminal nor leaves the failure riding
     * in process-global error state for some later arm to misattribute
     * (the stale-diagnostic class the apply window names in its comments).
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
