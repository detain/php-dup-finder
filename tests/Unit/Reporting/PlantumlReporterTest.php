<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Reporting;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\Config;
use Phpdup\Clustering\Cluster;
use Phpdup\Extraction\Block;
use Phpdup\Parsing\AstParser;
use Phpdup\Reporting\PlantumlReporter;
use Phpdup\Reporting\Report;
use Phpdup\Util\ControlText;
use Phpdup\Util\LineRange;

/**
 * output-S28: per-format split of the former GraphReportersTest (php-dup-finder-output-032).
 * Methods moved verbatim; the UML pins formerly shared this file with the DOT ones.
 * shell-S08 (PlantUML hardening) appends directly to this class body.
 */
final class PlantumlReporterTest extends TestCase
{
    public function testPlantumlEmitsValidUmlDocument(): void
    {
        // output-S56b: synthetic carrier; the cluster exists by
        // construction, so the body pins are unconditional now
        // (the fixture-era conditional could silently skip them).
        $report = $this->syntheticReport('P1', ['/scan/alpha.php', '/scan/beta.php']);
        $puml = (new PlantumlReporter())->build($report);
        $this->assertStringStartsWith('@startuml phpdup', $puml);
        $this->assertStringEndsWith("@enduml\n", $puml);
        $this->assertStringContainsString('package "', $puml);
        $this->assertStringContainsString('class ', $puml);
    }

    public function testPlantumlEmptyReport(): void
    {
        $puml = (new PlantumlReporter())->build(
            new Report(0, 0, 0, [], Config::defaults([])),
        );
        $this->assertStringContainsString('@startuml', $puml);
        $this->assertStringContainsString('@enduml', $puml);
    }

    // ── output-047/052: escaping arms for quoted-label formats ──────────────

    public function testPlantumlRefusesControlBytePaths(): void
    {
        $report = $this->syntheticReport('PUML', ["/s/evil\n!include /etc/passwd\nx.php", '/s/ok.php']);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/PlantumlReporter.*newline \(0x0A\)/');
        (new PlantumlReporter())->build($report);
    }

    public function testPlantumlInjectsNoTopLevelDirectiveFromAName(): void
    {
        // No control bytes, only the quote-closure vector in the FILENAME
        // segment (that is what lands in the quoted label): PlantUML grammar
        // has no in-label quote escape, so the quote must be softened and
        // the label can never close early into a `!` directive.
        $report = $this->syntheticReport('PUMLQ', ['/s/evil"!include.php', '/s/ok.php']);
        $puml   = (new PlantumlReporter())->build($report);

        $this->assertDoesNotMatchRegularExpression('/^!/m', $puml);
        $this->assertStringNotContainsString('"!include', $puml);
        $this->assertStringContainsString('evil\'!include.php', $puml, 'softened label still names the file honestly');

        // Each class line carries exactly its two label quotes.
        foreach (explode("\n", $puml) as $line) {
            if (str_starts_with($line, 'class ')) {
                $this->assertSame(2, substr_count($line, '"'), $line);
            }
        }
    }

    /**
     * once-S60 / php-dup-finder-once-068 re-check leg: the output-S18
     * closure refused a NEWLINE example and softened a quote example;
     * this pins the whole boundary — every byte of the venue's FORGE set
     * (\0 \n \r \x1b), in either the directory or filename segment, is
     * refused at the label boundary with the byte named in the diagnostic
     * (rendered hex-escaped, never raw), because each one could split the
     * quoted label onto a new physical line and hand the renderer a
     * top-level statement.
     */
    public function testPlantumlRefusesEveryForgeByteInAPath(): void
    {
        $refused = [];
        foreach (str_split(ControlText::FORGE_BYTES) as $byte) {
            $tag    = sprintf('0x%02X', ord($byte));
            $report = $this->syntheticReport('FB' . $tag, ['/s/dir' . $byte . 'more/evil.php', '/s/ok.php']);
            $thrown = null;
            try {
                (new PlantumlReporter())->build($report);
            } catch (\RuntimeException $e) {
                $thrown = $e->getMessage();
            }
            $this->assertNotNull($thrown, "forge byte {$tag} reached the PlantUML stream unrefused");
            $this->assertStringContainsString('PlantumlReporter', $thrown);
            $this->assertStringContainsString($tag, $thrown, 'the diagnostic must name the offending byte');
            $this->assertStringNotContainsString($byte, $thrown, 'the diagnostic must not re-embed the forge byte raw');
            $refused[] = $tag;
        }
        $this->assertCount(4, $refused, 'FORGE_BYTES set changed shape — re-derive the leg');
    }

    /**
     * once-S60 closure of the same finding: a name that is legal for the
     * boundary (no forge bytes) yet hostile for the grammar — a raw double
     * quote, directive-looking payload text, AND an invalid UTF-8 byte
     * (TPL-03's crafted-name class carried over to legacy encodings) —
     * still injects nothing top-level: every emitted class line is one
     * physical line carrying exactly its two label quotes, no line starts
     * with `!`, and the quote is softened while the opaque byte rides
     * visibly (the .puml artifact is plain renderer input: the injection
     * bar is the grammar characters, and those are closed).
     */
    public function testPlantumlLabelCarriesNonUtf8AndQuoteMixWithoutTopLevelStatement(): void
    {
        $hostile = '/s/caf' . "\xE9" . '"X!include.php';
        $report  = $this->syntheticReport('PUMLX', [$hostile, '/s/ok.php']);
        $puml    = (new PlantumlReporter())->build($report);

        $this->assertDoesNotMatchRegularExpression('/^!/m', $puml, 'a scanned name forged a top-level directive');
        $classLines = array_values(array_filter(
            explode("\n", rtrim($puml, "\n")),
            static fn(string $l): bool => str_starts_with($l, 'class '),
        ));
        $this->assertNotEmpty($classLines);
        foreach ($classLines as $line) {
            $this->assertSame(2, substr_count($line, '"'), $line);
            $this->assertMatchesRegularExpression('/^class F[0-9a-f]{8} as "[^"\n]*"$/', $line,
                'label escaped its quoted single-line slot');
        }
        $this->assertStringContainsString("caf\xE9'X!include.php", $puml,
            'quote softened to an apostrophe, name (incl. the opaque byte) kept honest');
        $this->assertStringNotContainsString('"!include', $puml);
    }

    /** @param list<string> $files */
    private function syntheticReport(string $id, array $files): Report
    {
        $members = [];
        foreach ($files as $f) {
            $stmts    = (new AstParser())->parseCode('<?php $x;');
            $members[] = new Block(
                file: $f,
                range: new LineRange(1, 1),
                kind: 'method',
                namespace: null, class: null, name: null,
                ast: $stmts[0],
            );
        }
        $cluster = new Cluster($id, $members, 1.0, false);
        return new Report(
            files: count($files), blocks: count($files), parseErrors: 0,
            clusters: [$cluster], config: Config::defaults([]),
        );
    }

    // ── output-S08 (php-dup-finder-output-012 / once-128): id + pattern
    //    tags ride the SAME quoted-label grammar as the member-path leg
    //    above. Forge bytes refuse at the boundary naming the field; a
    //    surviving bare quote is softened. No `"` or \n from these fields
    //    can reach the rendered document. ────────────────────────────────

    public function testPlantumlRefusesForgedClusterId(): void
    {
        // The acceptance's canonical payload: the id closes the package
        // label and opens a top-level !include at render time.
        $report = $this->taggedReport("x\"\n!include /etc/passwd\n\"", [], 1.0);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches(
            '/PlantumlReporter refused to embed cluster id containing a newline \(0x0A\)/',
        );
        (new PlantumlReporter())->build($report);
    }

    public function testPlantumlRefusalDoesNotReEmbedForgedBytes(): void
    {
        // Belt on the diagnostic itself: the refusal must render the
        // newline visibly (\x0A), never re-embed it raw.
        $report = $this->taggedReport("x\"\n!include /etc/passwd\n\"", [], 1.0);
        try {
            (new PlantumlReporter())->build($report);
            $this->fail('forged id must refuse');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('\\x0A', $e->getMessage());
            $this->assertStringNotContainsString("\n", $e->getMessage());
        }
    }

    public function testPlantumlRefusesForgeByteInPatternTag(): void
    {
        // Same grammar for stereotypes: a tag with a newline forges a
        // statement line exactly as a path does — recognizer vocabulary
        // is plain slugs, so the reject arm is the honest treatment.
        $report = $this->taggedReport('F0123456789abcdef', ["sql\n!include /etc/passwd"], 1.0);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches(
            '/PlantumlReporter refused to embed pattern tag containing a newline \(0x0A\)/',
        );
        (new PlantumlReporter())->build($report);
    }

    public function testPlantumlSoftensQuoteInIdAndTags(): void
    {
        // No forge bytes, only the quote-closure vector, in BOTH fields:
        // the labels must render softened (apostrophe) and the document
        // can never carry a top-level directive.
        $report = $this->taggedReport('F0123456789abcde"X', ['evil"!include'], 1.0);
        $puml   = (new PlantumlReporter())->build($report);

        $this->assertDoesNotMatchRegularExpression('/^!/m', $puml);
        $this->assertStringNotContainsString('"!include', $puml);
        $this->assertStringContainsString("F0123456789abcde'X", $puml, 'softened id stays honest');
        $this->assertStringContainsString("evil'!include", $puml, 'softened tag stays honest');

        foreach (explode("\n", $puml) as $line) {
            if (str_starts_with($line, 'package "')) {
                $this->assertSame(2, substr_count($line, '"'), $line);
            }
        }
    }

    public function testPlantumlMintableIdAndSlugTagsRenderVerbatim(): void
    {
        // Acceptance 2 (byte-identity): what the live pipeline actually
        // emits — F + 16-hex id, plain slug tags — must render exactly as
        // before the guards, character for character.
        $report = $this->taggedReport('F0123456789abcdef', ['sql-builder', 'db-op'], 13.0);
        $puml   = (new PlantumlReporter())->build($report);

        $this->assertStringContainsString(
            'package "F0123456789abcdef · impact 13" << sql-builder db-op >> {',
            $puml,
        );
    }

    public function testPlantumlSinkGuardsAreWiredSourceBelt(): void
    {
        // Acceptance 3 (grep-gone invariant): the sprintf that assembles
        // the package line may only ever see the rejected-then-softened
        // locals, never the raw $c->id / raw tag list.
        $src = file_get_contents(__DIR__ . '/../../../src/Reporting/PlantumlReporter.php');
        $this->assertStringContainsString(
            "ControlText::reject(\$c->id, 'PlantumlReporter', 'cluster id');", $src);
        $this->assertStringContainsString(
            "ControlText::reject(\$tag, 'PlantumlReporter', 'pattern tag');", $src);
        $this->assertStringContainsString('$idLabel, $c->impact, $stereotype,', $src);
        $this->assertStringNotContainsString('$c->id, $c->impact, $tags', $src,
            'raw sprintf args reintroduced — the sink boundary is open again');
    }

    // ── once-194 (E-84): PlantUML parses Creole INSIDE quoted labels
    //    (`[[target]]` links, `<color:red>` tags), and the stereotype
    //    rides unquoted `<< … >>` grammar where a '>' closes the token
    //    early. Labels neutralise the live sequences to inert visible
    //    lookalikes; stereotype tags REFUSE angle brackets (recognizer
    //    vocabulary never mints them, so the reject arm stays loud where
    //    a launder would hide a wiring breach). Reviewer premise
    //    disclosed: no renderer on this host — the guard is defensive. ──

    public function testPlantumlNeutralisesCreoleLinkInAQuotedLabel(): void
    {
        // The acceptance payload: a link-shaped identifier must not
        // render as a clickable hyperlink in the diagram a human reads.
        $report = $this->syntheticReport('PUMLL', ['/s/dir/[[http:-evil]].php', '/s/ok.php']);
        $puml   = (new PlantumlReporter())->build($report);

        $this->assertStringNotContainsString('[[', $puml, 'Creole link introducer reached the rendered document');
        $this->assertStringNotContainsString(']]', $puml);
        $this->assertStringContainsString("\u{FF3B}\u{FF3B}http:-evil\u{FF3D}\u{FF3D}.php", $puml,
            'the pair lands as visible fullwidth — neutralised, name kept honest');

        // Each class line still carries exactly its two label quotes.
        foreach (explode("\n", $puml) as $line) {
            if (str_starts_with($line, 'class ')) {
                $this->assertSame(2, substr_count($line, '"'), $line);
            }
        }
    }

    public function testPlantumlSingleBracketsStayVerbatim(): void
    {
        // Minimal-harm belt: only the DOUBLED run is the Creole link
        // introducer; `a[1].php` is a legal name and must survive intact.
        $report = $this->syntheticReport('PUMLB', ['/s/dir/a[1].php', '/s/ok.php']);
        $puml   = (new PlantumlReporter())->build($report);
        $this->assertStringContainsString('a[1].php', $puml);
    }

    public function testPlantumlNeutralisesAngleTagCreoleInAQuotedLabel(): void
    {
        // The finding's second payload: a `<color:red>`-shaped name
        // becomes no live format tag — no raw angle bracket survives
        // anywhere in the emitted document.
        $report = $this->syntheticReport('PUMLT', ['/s/dir/<color:red>.php', '/s/ok.php']);
        $puml   = (new PlantumlReporter())->build($report);

        $this->assertStringNotContainsString('<', $puml);
        $this->assertStringNotContainsString('>', $puml);
        $this->assertStringContainsString("\u{2039}color:red\u{203A}.php", $puml,
            'the tag lands as visible guillemets, name kept honest');
    }

    public function testPlantumlNeutralisesStereotypeShapeInsidePackageLabel(): void
    {
        // The acceptance's third payload: a `<<stere>otype>>`-bearing id
        // rides the QUOTED package label — the protected venue — so it
        // sanitises rather than refuses, and the package line keeps its
        // exact single-line, two-quote shape.
        $report = $this->taggedReport('F0<<stere>otype>>', [], 1.0);
        $puml   = (new PlantumlReporter())->build($report);

        $this->assertStringNotContainsString('<', $puml);
        $this->assertStringNotContainsString('>', $puml);
        $this->assertStringContainsString("\u{2039}\u{2039}stere\u{203A}otype\u{203A}\u{203A}", $puml);

        $packageLines = array_values(array_filter(
            explode("\n", rtrim($puml, "\n")),
            static fn(string $l): bool => str_starts_with($l, 'package "'),
        ));
        $this->assertCount(1, $packageLines);
        $this->assertSame(2, substr_count($packageLines[0], '"'), $packageLines[0]);
        $this->assertStringEndsWith(' {', $packageLines[0]);
    }

    public function testPlantumlRefusesAngleBracketsInPatternTags(): void
    {
        // The stereotype is the UNPROTECTED position: a '>' there closes
        // `<< … >>` early. Refusal names the byte; slug tags stay green.
        foreach (['>' => '0x3E', '<' => '0x3C'] as $byte => $hex) {
            $report = $this->taggedReport('F0123456789abcdef', ['evil' . $byte . 'tag'], 1.0);
            $thrown = null;
            try {
                (new PlantumlReporter())->build($report);
            } catch (\RuntimeException $e) {
                $thrown = $e->getMessage();
            }
            $this->assertNotNull($thrown, "stereotype byte {$hex} reached the document unrefused");
            $this->assertStringContainsString('PlantumlReporter refused to embed pattern tag', $thrown);
            $this->assertStringContainsString($hex, $thrown, 'the diagnostic must name the offending byte');
        }
    }

    public function testPlantumlCreoleVenuesAreWiredSourceBelt(): void
    {
        // The two quoted-label call sites may only ever see the shared
        // venue, never a re-forked recipe; the tag leg must keep the
        // angle-bracket refusal beside its control-byte reject.
        $src = file_get_contents(__DIR__ . '/../../../src/Reporting/PlantumlReporter.php');
        $this->assertStringContainsString('$idLabel = self::quotedLabel($c->id);', $src);
        $this->assertStringContainsString('return self::quotedLabel(basename($file));', $src);
        $this->assertStringContainsString('self::refuseStereotypeBytes($tag);', $src);
        $this->assertStringNotContainsString(
            "ControlText::substitute(str_replace('\"', \"'\", \$c->id))", $src,
            'the id venue bypassed Creole neutralisation');
        $this->assertStringNotContainsString(
            "ControlText::substitute(str_replace('\"', \"'\", basename(\$file)))", $src,
            'the path venue bypassed Creole neutralisation');
    }

    /** @param list<string> $tags */
    private function taggedReport(string $id, array $tags, float $impact): Report
    {
        $stmts   = (new AstParser())->parseCode('<?php $x;');
        $members = [new Block(
            file: '/scan/alpha.php',
            range: new LineRange(1, 1),
            kind: 'method',
            namespace: null, class: null, name: null,
            ast: $stmts[0],
        )];
        $cluster              = new Cluster($id, $members, 1.0, false);
        $cluster->impact      = (int) $impact; // public int field, Ranker-filled
        $cluster->patternTags = $tags;
        return new Report(
            files: 1, blocks: 1, parseErrors: 0,
            clusters: [$cluster], config: Config::defaults([]),
        );
    }
}
