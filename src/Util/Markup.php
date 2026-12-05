<?php
declare(strict_types=1);

namespace Phpdup\Util;

use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * once-S62 (php-dup-finder-once-131): the ONE markup choke for untrusted
 * scanned bytes heading to a console sink.
 *
 * Five private one-line markup-escape helpers had grown beside the
 * announcer arms that needed them (Command, ScanningStage, PreprocessStage,
 * ReportStage, WatchRunner — each doc-blocked with the same shell-S34 law).
 * This class consolidates them: every default writeln()/announce arm that
 * interpolates free-form bytes — discovered paths, --diff-base/--scope
 * refs, parse-failure files/messages, corrupt-baseline errors, report sink
 * targets from argv, watch change paths, architectural finding text —
 * escapes through {@see Markup::escape} exactly once at the sink.
 *
 * The law (shell-S34 / php-dup-finder-shell-025, shell-S08 scope hints,
 * once-S37 parse-failure arms): Symfony's formatter consumes `<...>`
 * inside any writeln() line, so raw path/ref/message bytes embedded
 * mid-line are markup — and injection — material (SEC proved `<fg=red>`
 * swallowing). This is the STATIC OutputFormatter::escape(): it binds to
 * no formatter instance, because the writer never knows which formatter
 * (or decorated posture) receives the line — Output::writeln formats in
 * BOTH postures, so escaping the input covers decorated interpretation and
 * plain stripping alike. The round-trip guarantee keeps every existing
 * render pin exact: values without `<`/`>`/trailing "\" pass through
 * byte-for-byte, and innocuous names never double-escape (the `&lt;`/`\<`
 * residue class once-131 named is the bug this prevents).
 *
 * Why local and not upstream: the SugarCraft presenters (StatusLine,
 * Banner, Section, HelpText) route through SafeText::line, which strips
 * ANSI/control bytes but not formatter markup — and SafeText itself lives
 * under SugarCraft\Cli\Internal (@internal, no stability promise). A local
 * escaper for OUR announcer arms is the legitimate seam; an upstream issue
 * proposing a public markup-escape in SafeText is recorded in
 * reviews/exec/once-S62.impl.md for the owner's benefit.
 *
 * Distinct gates, deliberately not merged (once-S15): {@see ControlText}
 * substitute/refuse sanitizes CONTROL bytes on scanned input; this choke
 * escapes MARKUP bytes for the formatter at the sink. Report-stage
 * announcers compose the two where a value carries both risks (CliReporter
 * scrub(): substitute first, escape last).
 */
final class Markup
{
    private function __construct()
    {
    }

    /**
     * Render $bytes as literal console text: the formatter prints the
     * result byte-for-byte as the original value (trailing-backslash cases
     * included — escape() already pads that for the restore pass).
     */
    public static function escape(string $bytes): string
    {
        return OutputFormatter::escape($bytes);
    }
}
