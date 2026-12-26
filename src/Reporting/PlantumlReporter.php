<?php
declare(strict_types=1);

namespace Phpdup\Reporting;

use Phpdup\Util\ControlText;

/**
 * Renders the cluster set as a PlantUML class diagram.
 *
 *   - Each file appears as a `class` rectangle.
 *   - Each cluster appears as a `package` grouping its member files.
 *   - Pattern tags are stereotypes (`<<sql-builder>>`).
 *
 * Saves as `*.puml` — render with the standard PlantUML jar /
 * server: `java -jar plantuml.jar phpdup.puml`.
 *
 * Hardening of the label grammar (the file is renderer INPUT, so scanned
 * text may never reach it live): control bytes are refused at the build
 * boundary and bare quotes softened (output-047/S08), the Creole markup
 * PlantUML parses INSIDE quoted labels is neutralized to inert visible
 * lookalikes (once-194), and a stereotype tag carrying an angle bracket
 * is refused outright — that position rides unquoted grammar.
 */
final class PlantumlReporter
{
    use WritesReportFile;

    public function writeTo(Report $report, string $file): void
    {
        $this->writeFile($file, $this->build($report));
    }

    public function build(Report $report): string
    {
        $out  = "@startuml phpdup\n";
        $out .= "skinparam shadowing false\n";
        $out .= "skinparam linetype ortho\n";
        $out .= "skinparam classBackgroundColor #f3f4f6\n";
        $out .= "skinparam packageBackgroundColor #ecfeff\n\n";

        // Track file aliases so package members can reference them.
        $aliasFor = [];
        foreach ($report->clusters as $c) {
            foreach ($c->members as $m) {
                // output-047: the basename lands inside a quoted `class … as
                // "…"` label and PlantUML grammar carries NO escape for a
                // double quote — a `"` + newline pair in a scanned name
                // closes the string and opens top-level `!` preprocessor
                // directives (`!include` ⇒ file read / SSRF at render time,
                // SEC-05 proof). Control-byte paths are refused outright at
                // this boundary (reject arm); a bare quote is softened to an
                // apostrophe in label() so no name can ever close its label.
                ControlText::reject($m->file, 'PlantumlReporter', 'member file path');
                if (!isset($aliasFor[$m->file])) {
                    $aliasFor[$m->file] = 'F' . substr(md5($m->file), 0, 8);
                }
            }
        }
        foreach ($aliasFor as $file => $alias) {
            $out .= sprintf("class %s as \"%s\"\n", $alias, $this->label($file));
        }
        $out .= "\n";

        foreach ($report->clusters as $c) {
            // output-S08 (php-dup-finder-output-012 / once-128): the id and
            // the stereotype tags ride the SAME quoted-label grammar the
            // member-path leg above was hardened for — a `"` closes the
            // package label and a newline hands the renderer a top-level
            // `!` directive (the SEC-05 file-read/SSRF shape). Same venue,
            // same recipe: forge bytes refuse at the boundary naming the
            // field, and a surviving bare quote is softened to an
            // apostrophe (belt behind reject, mirroring label()) — so no
            // raw `"` or `\n` from these fields can ever reach the
            // rendered document. The load-side sibling arm that keeps
            // cached snapshots mintable-shaped lives in
            // {@see \Phpdup\Persistence\ClusterCache::ID_SHAPE}.
            ControlText::reject($c->id, 'PlantumlReporter', 'cluster id');
            $idLabel = self::quotedLabel($c->id);

            $tags = [];
            foreach ($c->patternTags as $tag) {
                // A tag with a newline forges a statement line exactly the
                // way a path does; recognizer vocabulary is plain slugs, so
                // the reject arm (not a laundering escape) is the honest
                // treatment, with the same quote-soften belt behind it.
                ControlText::reject($tag, 'PlantumlReporter', 'pattern tag');
                self::refuseStereotypeBytes($tag);
                $tags[] = ControlText::substitute(str_replace('"', "'", $tag));
            }
            $stereotype = $tags !== [] ? '<< ' . implode(' ', $tags) . ' >>' : '';

            $out .= sprintf(
                "package \"%s · impact %d\" %s {\n",
                $idLabel, $c->impact, $stereotype,
            );
            $seen = [];
            foreach ($c->members as $m) {
                if (isset($seen[$m->file])) {
                    continue;
                }
                $seen[$m->file] = true;
                $out .= sprintf("  %s\n", $aliasFor[$m->file]);
            }
            $out .= "}\n\n";
        }

        $out .= "@enduml\n";
        return $out;
    }

    /**
     * Render a scanned path as a PlantUML-safe quoted label: the basename
     * through the one label venue (quote softened, Creole neutralized,
     * control bytes substituted) — see {@see self::quotedLabel()}.
     */
    private function label(string $file): string
    {
        return self::quotedLabel(basename($file));
    }

    /**
     * The ONE quoted-label venue (php-dup-finder-once-194 widens what was
     * the quote-soften + substitute recipe): a `"` closes the label, the
     * forge bytes split it across lines, AND PlantUML parses Creole
     * INSIDE quoted labels — so every quoted projection (the class
     * basenames via label() and the package id in build()) lands here:
     * soften the quote to an apostrophe, neutralize the live Creole
     * sequences, substitute any surviving forge byte (belt behind the
     * boundary reject — a name that is legal for that boundary must
     * still be inert for this grammar).
     */
    private static function quotedLabel(string $raw): string
    {
        return ControlText::substitute(self::neutralizeCreole(str_replace('"', "'", $raw)));
    }

    /**
     * Creole neutralization for quoted labels (php-dup-finder-once-194):
     * `[[target]]` mints a clickable hyperlink and `<color:red>`/`<b>`
     * mint live format tags, so a scanned identifier could forge
     * presentation — a phishing link in a diagram a human reads. The
     * grammar carries NO in-label escape for these sequences, so the
     * honest treatment is the one this venue already practises for
     * quotes: soften to visible lookalikes the parser never claims.
     *
     *  - angle brackets ALWAYS — every `<…>` tag form dies, rendered as
     *    the single guillemets U+2039/U+203A (read as brackets, inert);
     *  - doubled square-bracket runs only — `[[`/`]]` (and any longer
     *    run) is the link introducer/terminator; each pair inside the
     *    run swaps to the fullwidth forms U+FF3B/U+FF3D, and the leftover
     *    lone bracket of an odd run has no mate left to re-form with.
     *    A SINGLE `[`/`]` is inert in this grammar and legitimate in
     *    names like `a[1].php`, so it stays verbatim — minimal harm.
     */
    private static function neutralizeCreole(string $text): string
    {
        $text = strtr($text, ['<' => "\u{2039}", '>' => "\u{203A}"]);
        return str_replace(['[[', ']]'], ["\u{FF3B}\u{FF3B}", "\u{FF3D}\u{FF3D}"], $text);
    }

    /**
     * Stereotype reject arm (php-dup-finder-once-194): tags ride the
     * UNQUOTED `<< … >>` token, where an angle bracket — above all the
     * `>` that closes the token early — hands the renderer the remainder
     * of the line as live grammar. That is the statement-forging class
     * the control-byte reject already refuses, and the recognizer
     * vocabulary is plain slugs that never mint a bracket: like the
     * newline arm, the honest treatment is a loud refusal naming the
     * byte, not a laundering substitution that would hide a wiring
     * breach (the quoted legs above carry the substitution arm instead,
     * because there the bracket is markup-in-a-label, not grammar).
     *
     * @throws \RuntimeException naming surface, field and byte
     */
    private static function refuseStereotypeBytes(string $tag): void
    {
        $index = strcspn($tag, '<>');
        if ($index >= strlen($tag)) {
            return;
        }
        throw new \RuntimeException(sprintf(
            'phpdup: PlantumlReporter refused to embed pattern tag containing an angle bracket (%s): %s — '
            . 'the stereotype rides unquoted << … >> grammar, where this byte closes the token early and '
            . 'hands the renderer the remainder as live grammar. Tags come from the recognizer vocabulary '
            . 'and never carry it.',
            $tag[$index] === '<' ? '0x3C <' : '0x3E >',
            $tag,
        ));
    }
}
