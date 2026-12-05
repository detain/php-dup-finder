<?php
declare(strict_types=1);

namespace Phpdup\Cli;

/**
 * Filesystem seam for reading a project root's composer.json (shell-S41).
 *
 * ProjectProfileDetector injects one reader per instance and consults it at
 * most once per detectIn() call, so `readCount()` structurally measures the
 * detector's per-call read discipline: a process-wide/instance memo would
 * collapse multi-root scans to fewer reads and the pin reddens.
 *
 * The refusal grammar is the detector's, not the reader's: this class only
 * answers bytes-or-null and counts real file_get_contents attempts. Default
 * construction performs plain filesystem reads — zero behaviour change for
 * callers that never inject it.
 */
final class ComposerJsonReader
{
    private int $reads = 0;

    /**
     * Raw contents of $root/composer.json, or null when the file is absent,
     * not a regular file, or unreadable.
     */
    public function read(string $root): ?string
    {
        $file = $root . DIRECTORY_SEPARATOR . 'composer.json';
        if (!is_file($file)) {
            return null;
        }
        $this->reads++;
        $content = file_get_contents($file);
        return $content === false ? null : $content;
    }

    /** Number of file_get_contents calls issued against composer.json so far. */
    public function readCount(): int
    {
        return $this->reads;
    }
}
