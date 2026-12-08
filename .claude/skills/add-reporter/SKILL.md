---
name: add-reporter
description: Adds a new output format under src/Reporting/ as a final class with writeTo(Report, string): void plus a pure build(Report) helper, then wires it through src/Pipeline/Stages/ReportStage.php and adds a matching --<name> flag in src/Cli/Command.php (with grouped-help entry and $reportArgs threading). Use when the user says 'add reporter', 'new output format', 'export to <format>' (e.g. junit, ndjson, yaml, xml), or when adding a file to src/Reporting/. Capabilities: scaffolding the reporter class, registering CLI flag, threading $reportArgs, and creating tests/Unit/Reporting/<Name>ReporterTest.php with a synthetic Report. Do NOT use for CliReporter verbosity tweaks (those go through --summary-only / --clusters), HTML/CSS-only changes inside HtmlReporter, new cluster sort keys (see src/Reporting/ClusterSort.php), or analyzers under src/Reporting/Coherence*/Architecture analyzers.
paths:
  - src/Reporting/**
  - src/Pipeline/Stages/ReportStage.php
  - src/Cli/Command.php
  - tests/Unit/Reporting/**
---
# add-reporter — new output format for phpdup

## Critical

- Every new reporter MUST be a single `final class` under `Phpdup\Reporting` in `src/Reporting/`. No interface, no abstract base — the project deliberately uses duck-typing across reporters.
- Every file-writing reporter MUST `use WritesReportFile;` (src/Reporting/WritesReportFile.php) and write through the venue: `writeTo()` calls `$this->writeFile($file, $this->build($report))`. **Never hand-roll `mkdir` + `file_put_contents` in a reporter** — the trait's `writeFile()`/`appendFile()`/`writeFileAtomic()`/`ensureDirectory()` are the fail-loud venue that replaced the old suppressed-mkdir preamble (the `CsvReporter` lines the earlier version of this skill cited are gone; the trait doc-comment names the survivors: `RefactorPatchReporterTest` greps the reporter sources for raw write primitives). A write either lands byte-for-byte or throws `ReportWriteException` — a throw from `writeTo()` is what keeps `ReportStage` from printing a false success line.
- Public surface: `writeTo(Report $report, string $file): void` is the contract `ReportStage` calls. `build(Report): string` is the pure renderer tests call; JSON-shaped reporters instead return `array` from `build()` and `json_encode` inside `writeTo()` (see `JsonReporter` / `SarifReporter` / `GitLabSastReporter`), and directory producers return a keyed array (`DiffReporter::build`). Only deviate from `writeTo` when the format genuinely produces multiple files: `DiffReporter` exposes `writeDir`/`writePatch`, and `HtmlReporter`/`RefactorPatchReporter`/`RefactorTestReporter` take a directory path (create it via the trait's `ensureDirectory()`; sweep stale generations via `sweepOwnedNames()`).
- `Report` is consumed read-only. Do NOT mutate `$report->clusters`, do NOT call the `Ranker` from inside the reporter — ranking already happened in `ReportStage` before reporters fire. Do NOT run any pipeline stage from inside a reporter.
- Wire the new reporter into **all four** sites, or the flag exists but does nothing:
  1. `ReportStage::__construct` named promoted parameter (`private readonly ?string $junitFile = null`).
  2. the guarded emit block inside `ReportStage::iter()` (the stage has been cooperative since once-S72 — `run()` merely drains `iter()`), **including its pump checkpoint**.
  3. `ReportStage::activeSinkCount()`'s `$sinks` list (progress accounting).
  4. `src/Cli/Command.php`: `addOption` + grouped-help cheat sheet + `$reportArgs` key + `new ReportStage(...)` named argument.
- **Tests never run the pipeline** (AGENTS.md, Testing): a reporter test consumes a hand-built `Report` of synthetic `Cluster` + `Block` instances — see Step 5.
- `composer.lock` is tracked (since once-S127) — if you change `composer.json`, regenerate via `composer update` and stage it. PHP 8.3 floor (no standalone `:null` returns).

## Instructions

### Step 1 — Pick the reporter name and CLI flag

Use `<Format>Reporter` as the class name (PascalCase) and `--<format>` as the CLI flag (lowercase, hyphenated). Examples that already exist: `src/Reporting/CsvReporter.php`/`--csv`, `src/Reporting/SarifReporter.php`/`--sarif`, `src/Reporting/GitLabSastReporter.php`/`--gitlab-sast`, `src/Reporting/PrometheusReporter.php`/`--prometheus`, `src/Reporting/AuditMdReporter.php`/`--audit-md`. Decide whether the output is a single file (default — use `writeTo`) or a directory of files (use the directory-sink shape of `DiffReporter`/`HtmlReporter`).

**Verify before next step:** Confirm the new reporter file does NOT already exist under `src/Reporting/`. If a similar format exists, extend it rather than duplicating.

### Step 2 — Create the reporter class under `src/Reporting/`

Use `src/Reporting/CsvReporter.php` as the template — it is the canonical single-file consumer of the trait. The skeleton (this exact class is exercised by the example test in Step 5):

```php
<?php
declare(strict_types=1);

namespace Phpdup\Reporting;

/**
 * JUnit XML: one <testcase> per cluster, marked as a <failure> whose
 * message lists the member file:start locations. Consumer: Jenkins /
 * GitLab CI test-report ingestion.
 */
final class JunitReporter
{
    use WritesReportFile;

    public function writeTo(Report $report, string $file): void
    {
        $this->writeFile($file, $this->build($report));
    }

    public function build(Report $report): string
    {
        $cases = '';
        foreach ($report->clusters as $cluster) {
            $members = [];
            foreach ($cluster->members as $member) {
                $members[] = $member->file . ':' . $member->range->start;
            }
            $cases .= '  <testcase name="' . htmlspecialchars($cluster->id, ENT_XML1, 'UTF-8') . '">' . "\n"
                . '    <failure type="duplicate">'
                . htmlspecialchars(implode(', ', $members), ENT_XML1, 'UTF-8')
                . '</failure>' . "\n"
                . "  </testcase>\n";
        }
        return '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<testsuite name="phpdup" tests="' . count($report->clusters) . '">' . "\n"
            . $cases
            . "</testsuite>\n";
    }
}
```

What `build()` may read off the payload (all live on `src/Reporting/Report.php` / `src/Clustering/Cluster.php` / `src/Extraction/Block.php`):
- each `Cluster`: `->id`, `->members` (list<Block>), `->similarity`, `->confidence`, `->impact`, `->signature` (?string), `->patternTags` (list<string>), `->holes`
- each `Block`: `->file`, `->range->start`, `->range->end`, `->kind`, `->namespace`, `->class`, `->name`
- top-level `Report`: `->files`, `->blocks`, `->parseErrors`, `->totalDuplicatedLines()`, `->config`

Escape every scanned-text value for the output context (`htmlspecialchars ENT_XML1` for XML families, `CsvReporter::escape`/'`defuseFormula`' venue for CSV-bound cells, `json_encode` flags for JSON). Scanned code and paths are untrusted input.

Do NOT inject `Config` separately — `$report->config` is already available. Do NOT add a constructor unless the reporter has tunable knobs (most don't; `src/Reporting/CliReporter.php` is the exception with `$verbosity`, and `$sourceText`-taking reporters mirror `JsonReporter`).

**Verify before next step:** `vendor/bin/phpstan analyse` and `vendor/bin/psalm` both clean for the new file.

### Step 3 — Wire into `src/Pipeline/Stages/ReportStage.php`

Four edits in this single file (depends on Step 2):

1. Add the `use` import in the top block (alphabetical), e.g. `use Phpdup\Reporting\JunitReporter;`.
2. Add a constructor parameter — copy the shape of an existing single-file reporter parameter (the promoted `?string` sink family in `__construct`):

   ```php
   private readonly ?string $junitFile = null,
   ```

   Place it next to a thematically-related parameter (CSV/Prometheus/Timeseries are grouped as machine-ingest formats; SARIF/Checkstyle/GitLab-SAST as static-analysis tooling formats).
3. Inside `iter()`, append a guarded block at the bottom of the existing `if ($this->xFile !== null) { ... }` emit chain (next to the `csvFile` block — keep the pump checkpoint; a sink without it starves the TUI repaint the cooperative stage exists to provide):

   ```php
   if ($this->junitFile !== null) {
       $state->currentTask = 'writing junit report';
       if ($pump() >= $pumpDue) {
           $state->stageProgress = min(0.999, ++$unitsDone / $unitTotal);
           yield Stage::Reporting;
           $pumpDue = $pump() + self::YIELD_BUDGET_SECONDS;
       }
       (new JunitReporter())->writeTo($report, $this->junitFile);
       $output->writeln("<info>phpdup</info> junit report → {$this->junitFile}");
   }
   ```

4. Add `$this->junitFile,` to the `$sinks` list in `activeSinkCount()` — the progress denominator counts every artifact sink.

**Verify before next step:** `vendor/bin/phpunit --testsuite Unit` still green.

### Step 4 — Add the CLI flag in `src/Cli/Command.php`

Four edits in this single file (depends on Step 3). Anchor on the code landmarks, not line numbers (they drift):

1. In `configure()`, in the `// ── Output / reports ──` block (the chain that carries `addOption('csv', …)`), add:

   ```php
   ->addOption('junit', null, InputOption::VALUE_REQUIRED, 'Write JUnit XML report to FILE for CI consumption')
   ```

   Order matters for `--help` grouping — keep machine-ingest formats together.
2. In `buildGroupedHelp()`, extend the `Output / reports` cheat-sheet `{$item}` lines (the one that lists `--csv, --prometheus, --timeseries`) so the summary stays in sync. Example: tuck it next to `--csv` if it's a flat tabular format, or next to `--sarif` if it's CI-tool-targeted.
3. In `parseRuntimeOptions()`, inside the `$reportArgs` array (next to `'csvFile' => $input->getOption('csv'),`), add:

   ```php
   'junitFile' => $input->getOption('junit'),
   ```
4. In `buildPipelineFactory()`'s `new ReportStage(...)` named-argument call (the block that passes `csvFile: $opts['reportArgs']['csvFile']`), add:

   ```php
   junitFile: $opts['reportArgs']['junitFile'],
   ```

A new **CLI-only flag needs no `ConfigLoader`/`Config` change** — the file-sink knobs ride `$reportArgs`, not `Config`. Only touch `src/Cli/ConfigLoader.php` if you also want the setting in a config file; that is the `add-cli-flag` skill's six-edit-site territory.

**Verify before next step:** `bin/phpdup analyze --help` shows `--junit` listed under Output / reports. `bin/phpdup analyze tests/Fixtures/sql --junit=/tmp/out.xml` produces the file.

### Step 5 — Add a unit test under `tests/Unit/Reporting/`

Reporter tests do NOT run the pipeline (AGENTS.md, Testing: "build a synthetic `Report` with `Cluster` + `Block` instances"). The end-to-end carrier is `tests/Golden/GoldenTest.php`; a unit reporter test never scans files. Three tests at minimum, mirroring `tests/Unit/Reporting/CsvReporterTest.php` (depends on Step 2):

```php
<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Reporting;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\Config;
use Phpdup\Clustering\Cluster;
use Phpdup\Extraction\Block;
use Phpdup\Reporting\JunitReporter;
use Phpdup\Reporting\Report;
use Phpdup\Util\LineRange;

final class JunitReporterTest extends TestCase
{
    public function testEmptyReportEmitsValidXml(): void
    {
        $xml = (new JunitReporter())->build(new Report(0, 0, 0, [], Config::defaults([])));
        $doc = new \DOMDocument();
        $this->assertTrue($doc->loadXML($xml));
        $this->assertSame(0, $doc->getElementsByTagName('testcase')->length);
    }

    public function testSyntheticReportProducesOneTestcasePerCluster(): void
    {
        $doc = new \DOMDocument();
        $this->assertTrue($doc->loadXML((new JunitReporter())->build($this->syntheticReport())));
        $cases = $doc->getElementsByTagName('testcase');
        $this->assertSame(2, $cases->length);
        $this->assertStringContainsString('a1.php:1', $cases->item(0)->textContent);
    }

    public function testWriteToLandsBytesThroughTheVenue(): void
    {
        $tmp = sys_get_temp_dir() . '/phpdup-junit-' . uniqid() . '.xml';
        try {
            (new JunitReporter())->writeTo($this->syntheticReport(), $tmp);
            $this->assertStringContainsString(
                '<testsuite name="phpdup" tests="2">',
                (string)file_get_contents($tmp),
            );
        } finally {
            @unlink($tmp);
        }
    }

    /**
     * Hand-built report per the AGENTS.md reporter-test rule: synthetic
     * Cluster + Block instances, never a pipeline run.
     */
    private function syntheticReport(): Report
    {
        $member = static fn(string $file, int $start): Block => new Block(
            file: $file,
            range: new LineRange($start, $start + 4),
            kind: 'function',
            namespace: null,
            class: null,
            name: 'm',
            ast: new \PhpParser\Node\Stmt\Nop(),
        );

        $a         = new Cluster('F0000000000000021', [$member('a1.php', 1), $member('a2.php', 20)], 1.0, true);
        $a->impact = 10;
        $b         = new Cluster('F0000000000000022', [$member('b1.php', 5)], 0.9, false);
        $b->impact = 5;

        return new Report(3, 3, 0, [$a, $b], Config::defaults([]));
    }
}
```

Namespace MUST be `Phpdup\Tests\Unit\Reporting`. Class MUST be `final` and extend `PHPUnit\Framework\TestCase`. For richer payloads, copy the synthetic factories from the live carriers: `CsvReporterTest::syntheticTwoClusterReport()`/`reportWithPayload()` (clusters with signature/impact/patternTags over `Node\Stmt\Nop` blocks) and `JsonReporterTest::syntheticClusters()` (holes). Pin expected literals instead of re-deriving them from the same payload you handed to the emitter.

**Verify before next step:** `vendor/bin/phpunit --testsuite Unit --filter JunitReporterTest` passes.

### Step 6 — Final verification gates

Run all three before declaring done:

```bash
vendor/bin/phpunit --testsuite Unit   # all unit suites green
vendor/bin/phpstan analyse            # level 6, src/ only — must be clean
vendor/bin/psalm                      # errorLevel 6, src/ only — must be clean
bin/phpdup analyze tests/Fixtures/sql --junit=/tmp/out.xml   # smoke test
```

If the new reporter is only reachable behind its own flag, `tests/Golden/` output is unchanged — verify the golden suite stays byte-identical (`vendor/bin/phpunit --testsuite Golden`); never refresh snapshots as part of adding a reporter.

## Examples

**User says:** "Add a JUnit XML reporter so we can publish duplicate clusters to Jenkins as test failures."

**Actions taken:**
1. Create `src/Reporting/JunitReporter.php` per Step 2: `use WritesReportFile;`, `writeTo` delegating to `writeFile($file, $this->build($report))`, `build` emitting `<testsuite name="phpdup">` with one `<testcase>` per cluster wrapping a `<failure type="duplicate">` carrying the member file:line list (XML-escaped).
2. Edit `src/Pipeline/Stages/ReportStage.php` per Step 3: `use` import, `?string $junitFile = null` constructor param, the guarded block (with pump checkpoint) in `iter()`'s emit chain calling `writeTo` and printing `<info>phpdup</info> junit report → ...`, and the `$sinks` row in `activeSinkCount()`.
3. Edit `src/Cli/Command.php` per Step 4: `->addOption('junit', null, InputOption::VALUE_REQUIRED, 'Write JUnit XML to FILE for CI consumption (Jenkins/GitLab)')`, `--junit` in `buildGroupedHelp()`'s Output / reports list, `'junitFile' => $input->getOption('junit')` in `$reportArgs`, `junitFile: $opts['reportArgs']['junitFile']` in `buildPipelineFactory()`'s `new ReportStage(...)`.
4. Create `tests/Unit/Reporting/JunitReporterTest.php` per Step 5 — synthetic Report, three tests, no pipeline.
5. Run the Step 6 gates.

**Result:** `bin/phpdup analyze src/ --junit=build/phpdup.junit.xml` writes the file; CI consumes it like any other test report; a read-only directory makes the run exit loudly (`ReportWriteException` → `phpdup:` line) instead of printing a success line over absent bytes.

## Common Issues

- **`Class "Phpdup\Reporting\JunitReporter" not found`** when running `bin/phpdup`: the autoloader is stale. Run `composer dump-autoload`. PSR-4 root is `Phpdup\\` → `src/` per `composer.json`; the file path MUST be under `src/Reporting/` (case-exact).
- **Flag is accepted but the file is never written**: you forgot one of the four wire-ups in Step 4 (most commonly the named-argument in `buildPipelineFactory`, so the constructor parameter stays at its default `null`). Grep `src/Cli/Command.php` for the existing `csv` flag — every reference site needs a sibling for your new one.
- **PHPStan: `Property Phpdup\Pipeline\Stages\ReportStage::$junitFile is never read, only written`**: the emit block in `iter()` is missing. Step 3.3.
- **`InvalidArgumentException` from `Symfony\Component\Console`** at `bin/phpdup --help`: duplicate `addOption('junit')` — you added it twice. Each option name is unique across the command.
- **`file_put_contents(...): Failed to open stream: No such file or directory`** reaching the user instead of a `phpdup:` line: you bypassed the venue (raw `file_put_contents` in `writeTo`). The trait's `writeFile()` creates the parent directory via `ensureDirectory()` and converts every failure into `ReportWriteException`. Move back onto the trait; do not re-add a hand-rolled mkdir.
- **`ReportWriteException` never fires on a disk-full parent dir in your new test**: your reporter doesn't use the trait (or suppresses errors). The venue captures the stream diagnostic and throws with the byte delta — copy `CsvReporter::writeTo` exactly.
- **TUI stops repainting during the report tail**: your emit block skipped the pump checkpoint (Step 3.3). The checkpoint belongs between `currentTask` and the `writeTo` call, mirroring the `csvFile` block.
- **Golden test diff after wiring**: a single flag-only reporter does not change any golden payload. If `tests/Golden/*.json` moved, something upstream changed shape — that is a `JsonSchemaSpec::SCHEMA_VERSION` conversation (see AGENTS.md schema-bump rule), not a routine snapshot refresh.
- **`bin/phpdup analyze --validate-config` rejects a config with the new key**: if you also added a config-file knob, update `src/Cli/ConfigLoader.php`'s schema validator. For CLI-flag-only reporters (the common case) no config change is needed — leave `src/Cli/ConfigLoader.php` alone.
