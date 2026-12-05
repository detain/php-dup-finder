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
            $idLabel = ControlText::substitute(str_replace('"', "'", $c->id));

            $tags = [];
            foreach ($c->patternTags as $tag) {
                // A tag with a newline forges a statement line exactly the
                // way a path does; recognizer vocabulary is plain slugs, so
                // the reject arm (not a laundering escape) is the honest
                // treatment, with the same quote-soften belt behind it.
                ControlText::reject($tag, 'PlantumlReporter', 'pattern tag');
                $tags[] = ControlText::substitute(str_replace('"', "'", $tag));
            }
            $stereotype = $tags !== [] ? '<< ' . implode(' ', $tags) . ' >>' : '';

            $out .= sprintf(
                "package \"%s · impact %d\" %s {\n",
                $idLabel, $c->impact, $stereotype,
            );
            $seen = [];
            foreach ($c->members as $m) {
                if (isset($seen[$m->file])) continue;
                $seen[$m->file] = true;
                $out .= sprintf("  %s\n", $aliasFor[$m->file]);
            }
            $out .= "}\n\n";
        }

        $out .= "@enduml\n";
        return $out;
    }

    /**
     * Render a scanned path as a PlantUML-safe quoted label: the basename,
     * with a literal double quote softened to an apostrophe (the only way
     * to keep a name from closing its own label in this grammar) and any
     * surviving control byte substituted visibly — belt behind the
     * boundary reject in build().
     */
    private function label(string $file): string
    {
        return ControlText::substitute(str_replace('"', "'", basename($file)));
    }
}
