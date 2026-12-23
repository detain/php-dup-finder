---
name: add-cli-flag
description: Adds a new CLI flag in src/Cli/Command.php::configure() and threads it through ConfigLoader (load + validate + shapeOverrides), Config constructor (with range check), docs/config-schema.json, and docs/CLI.md. Use when the user says 'add flag', 'new CLI option', 'add --<name>', or 'expose <config> on the command line'. Enforces the kebab-case CLI / snake_case override-key / camelCase Config-property naming convention and the five configure() flag groups (Configuration, Detection tuning, Output/reports, Performance/runtime, Interactive/UI) plus the CI/Baseline help heading. Do NOT use for renaming an existing flag (breaking change - propose an alias instead) or for adding a new subcommand (different scaffold under SymfonyCommand).
paths:
  - src/Cli/Command.php
  - src/Cli/ConfigLoader.php
  - src/Cli/Config.php
  - docs/config-schema.json
  - docs/CLI.md
  - tests/Unit/Cli/ConfigLoaderTest.php
  - tests/Unit/Cli/PerDirOverrideBeltTest.php
  - tests/Unit/Cli/ConfigSchemaParityTest.php
  - profiles/*.json
---
# add-cli-flag

## Critical

- **Naming convention is non-negotiable (Config-persisted flags)**: kebab-case on the CLI (`--min-block-size`), snake_case as the override-dict key and JSON-schema key (`min_block_size`), camelCase as the `Config` property (`$minBlockSize`). `OverrideResolver` only honors keys that sit on the `$flatKeys` roster in `ConfigLoader::load()`, so a kebab/snake mismatch or an unrostered key means the value is silently dropped and the default is used — no error is raised anywhere.
- **Six edit sites per Config-persisted flag** (this is the AGENTS.md "Adding things → CLI flag" roster — keep the two lists in lockstep):
  1. `Command::configure()` — `addOption(...)` appended inside the matching group's comment divider.
  2. `Command::buildGroupedHelp()` — the hand-maintained heredoc: list the bare flag under its group heading.
  3. `Command::parseCliOverrides()` — a `'snake_name' => $input->getOption('kebab-name'),` row in the `array_filter` block (or the `parseRuntimeOptions()` route for output-only/render-only flags — see the carve-outs below).
  4. `ConfigLoader::load()` — three rows: the `$flatKeys` roster, the `OverrideResolver::resolve()` defaults map (`'snake_name' => $base->camelName`), and the `new Config(...)` read (`camelName: $flat['snake_name']` for numeric keys, direct-leg shape otherwise). Numeric flags additionally need a `ConfigLoader::NUMERIC_KEYS` row — that const is the one coercion boundary for every CLI/file value.
  5. `ConfigLoader::validate()` — the admitted-key whitelist IS the public const `ConfigLoader::KNOWN_KEYS` (validate() opens with `$known = self::KNOWN_KEYS;`); membership there is what stops `Unknown config key 'x'` refusals. Add an `array_key_exists`-guarded `$assertInt/$assertFloat01/$assertEnum/$assertListOfStrings` call so config-file values get the message channel.
  6. `src/Cli/Config.php` — constructor-promoted `public readonly` property with default, plus a range check in the constructor body (both layers defend: `Config` is also built directly by tests and by `withOverrides()`).
  Two doc sites ride along in the same commit: `docs/config-schema.json` + `docs/CLI.md`.
- **Exit-code truth (the real gate table)** — `docs/CLI.md`'s "Exit codes" section is the single source of truth; codes are `0`/`1`/`2`/`3`/`4`/`130`:
  - **Invalid input → exit 2.** A non-numeric or out-of-domain value for a numeric option is refused by the shared coercion door (`ConfigLoader::coerceNumerics()` against `NUMERIC_KEYS`) and by `validate()`; both surface through the `execute()` load-catch (`catch (\RuntimeException | \InvalidArgumentException | \TypeError $e)`) as one `phpdup: <message>` line and code 2. Do NOT hand-roll a `<error>` + `return 2` block for a domain the loader already pins — that is how the pre-once-S140 version of this skill ended up claiming `--max-clusters must be >= 1` at exit 2 while the shipped flag happily accepts `0` and refuses only negatives.
  - **CI gates → exit 3, AFTER analysis.** The gate family (`--fail-on-impact`, `--max-clusters`) lives in `Command::runAnalysis()`: the value domain is `int >= 0` where `0` means "gate disabled" (sentinel, valid input), and when the measured count crosses the threshold the gate prints `<error>phpdup: --<flag> gate tripped — …</error>` and returns `['exit' => 3, …]`. It is not a parse-time check. A new gate flag must add its decision block there and extend the exit-3 row in `docs/CLI.md`.
  - `--baseline` new-clusters → 4; `--validate-config` schema failure → 2 (its own door refuses `--validate-config` without `--config=FILE`); unknown option → Symfony's 1, only the missing-value class translates to the eager 2 door.
- **Render-only / presentation-flag carve-out (the `runtimeOptions` route)**: `--limit`, `--min-safety` and `--max-memory` are NOT `Config` properties and take none of the six sites. The `NUMERIC_KEYS` docblock (the `coerceRuntimeInt()`/`coerceRuntimeFloat()` passage beside it) documents them as "render-only presentation settings" that stay out of the override dict and never travel through `load()`/`OverrideResolver`. Thread them via `runtimeOptions` instead: `Command::parseRuntimeOptions()` parses each value through `ConfigLoader::coerceRuntimeInt()` / `ConfigLoader::coerceRuntimeFloat()` and hands the typed result straight to the stage constructors (the `reportArgs`/`limit` block it returns). Wiring one of these flags into `$overrides`, `KNOWN_KEYS`, `Config`, or `docs/config-schema.json` re-creates the default-shadowing failure `CliDefaultShadowingTest` pins and contradicts the documented exemption. Every remaining section of this skill describes **Config-persisted** flags only.
- **Per-directory law (`shapeOverrides()` — read before Step 8)**: `ConfigLoader::shapeOverrides()`'s loop IS the per-directory admit list, and `tests/Unit/Cli/PerDirOverrideBeltTest.php` pins both the exact emitted set and the totality equation `KNOWN_KEYS = admitted ∪ refused ∪ dedicated-arm keys`. Adding a knob that has no real per-file reader to `shapeOverrides()` BREAKS that belt (the emitted set is pinned; a key that only vanishes into the per-file copy is exactly the once-S67 crime the belt hunts). New root-only flags — every gate, report stance, path/ref-bearing key — therefore go into `ConfigLoader::REFUSED_PER_DIRECTORY` (with the belt's `refusedKeyValues()` matrix row and the pinned `assertCount` numbers bumped), never into `shapeOverrides()`. Only knobs whose value a per-file consumer actually reads are admitted there, and the roster is the full `shapeOverrides()` surface (admitted per-file key name + the emitted override-dict name): `allowed_kinds`, `db_aware`, `exclude`, `exclude_reset`, `kinds`, `low_memory`, `max_block_size`, `min_block_size`, `ngram_size`, `normalization_mode`, `trinity_collapse` — a per-directory `kinds` is emitted into the override dict under the name `allowed_kinds`, and `PerDirOverrideBeltTest` pins both sides (10 admitted parents, 10 flat emitted keys).
- **Schema drift is caught now**: `tests/Unit/Cli/ConfigSchemaParityTest.php` asserts `ConfigLoader::KNOWN_KEYS` equals `docs/config-schema.json`'s `properties` in BOTH directions (plus per-key type/default parity legs). A key admitted without its schema row, or documented without admission, fails the suite — the old "divergence will not be caught automatically" posture is false since shell-S31.
- **Renames are breaking**: this skill never renames an existing flag — propose adding the new name as an alias and emitting a deprecation warning when the old one is used.
- **PHP target floor is 8.3** (per `composer.json`): no standalone `:null` return type (use `?T`). See `CALIBER_LEARNINGS.md` `[gotcha]`.
- **`composer.lock` is tracked** (since once-S127): change `composer.json` → regenerate via `composer update` and stage the lock.

## Instructions

### Step 1 — Decide the flag group and shape

Classify the new flag into exactly one group, matching the comment dividers in `Command::configure()` (`// ── <Group> ──`). `buildGroupedHelp()` mirrors the dividers but adds one help-only heading (`CI / Baseline`):

| Group | configure() divider | Help heading | Examples |
|---|---|---|---|
| Configuration | `// ── Configuration ──` | `Configuration` | `--config`, `--validate-config` |
| Detection tuning | `// ── Detection tuning ──` | `Detection tuning` | `--min-block-size`, `--mode`, `--similarity`, `--max-df`, `--candidate-budget`, `--profile`, `--fail-on-impact`, `--max-clusters`, `--min-safety`† |
| Output / reports | `// ── Output / reports ──` | `Output / reports` | `--html`, `--json`, `--sarif`, `--diff`, `--limit`†, `--sort`, `--stats`, `--scope` |
| CI / Baseline | (lives in Detection tuning / Output divider) | `CI / Baseline` | `--baseline`, `--baseline-out` |
| Performance / runtime | `// ── Performance / runtime ──` | `Performance / runtime` | `--workers (-j)`, `--no-cache`, `--max-memory`†, `--low-memory`, `--stage`, `--diff-base` |
| Interactive / UI | `// ── Interactive / UI ──` | `Interactive / UI` | `--tui`, `--plain`, `--theme`, `--watch` |

† Render-only presentation flags (the carve-out above): they appear in `addOption()` + the grouped-help builder only, then route through `parseRuntimeOptions()` → `runtimeOptions` → stage constructors — no `$overrides` row, no `KNOWN_KEYS`/`NUMERIC_KEYS` entry, no `Config` property, no schema key.

Decide the flag's value shape:
- `InputOption::VALUE_NONE` — boolean toggle (no `=value`).
- `InputOption::VALUE_REQUIRED` — typed scalar (int/float/string/enum). The raw Symfony string MUST reach the shared coercion door (`NUMERIC_KEYS` for Config-bound numerics, `coerceRuntimeInt/Float` for render-only); do not sprinkle ad-hoc `(int)` casts in `execute()`.
- The trailing 5th `addOption()` argument is the default surfaced in `--help`; only set it for human-visible render defaults (the `--limit … 50` precedent). Config-persisted defaults belong in `src/Cli/Config.php` and are interpolated into the description from `$defaults->camelName` so the file path and help text can never drift.

**Verify** the group classification before proceeding: `grep -n "── " src/Cli/Command.php` for the live dividers, then search `git log --oneline -- src/Cli/Command.php` for the most recent flag in the same group and mirror its shape. Do not invent a new group.

### Step 2 — Add `addOption(...)` to `configure()`

Edit `src/Cli/Command.php`. Append to the end of the matching group's chained `->addOption()` calls (the group's last entry keeps the trailing `;`). Template (Detection tuning CI-gate family, VALUE_REQUIRED):

```php
            ->addOption('max-holes', null, InputOption::VALUE_REQUIRED, 'Exit code 3 when any single cluster carries more than N anti-unification holes. ' . $defaults->maxHoles . ' = disabled. CI gate for per-cluster hole count.')
```

For a boolean toggle:

```php
            ->addOption('no-color', null, InputOption::VALUE_NONE, 'Disable ANSI colors in CLI output')
```

For a short alias (rare — top-level frequently-used flags only), follow the `->addOption('workers', 'j', …)` precedent inside the Performance divider.

**Verify**: `bin/phpdup analyze --help | grep max-holes` shows the flag (Symfony's auto-generated list) before you touch the cheat-sheet heredoc in Step 3.

### Step 3 — Update `buildGroupedHelp()`

In the same file, edit the heredoc inside `buildGroupedHelp()`. Add the bare flag name (no description) under the matching group heading. Keep wrap width consistent with neighbours (break onto a new `{$item}` line when the existing one would sprawl).

```
 Detection tuning
   --min-impact, --min-safety, --fail-on-impact, --max-clusters, --max-holes,
```

**Verify**: `bin/phpdup analyze --help | grep -A4 'Detection tuning'` shows the new flag in the group block. If the flag advertises a `Config` default (`(default: N)` prose or the gate family's `N = disabled.` prose), add its row to `ConfigDefaultHelpBeltTest`'s hand-maintained `$advertised` map too — that belt rebuilds the needle from `Config::defaults()` and fails when help and code drift.

### Step 4 — Read the flag in `execute()` and route it

Config-persisted flags are read ONCE in `Command::parseCliOverrides()` — the flat `array_filter` block that maps kebab option → snake override key:

```php
        $overrides = array_filter([
            'min_block_size'              => $input->getOption('min-block-size'),
            // ... existing rows ...
            'max_clusters'                => $input->getOption('max-clusters'),
            'max_holes'                   => $input->getOption('max-holes'),
        ], fn($v) => $v !== null);
```

Three routes, pick by flag class:
- **Path A — Config-persisted (detection/gate/perf knobs)**: a `parseCliOverrides()` row as above; the value reaches `Config` through `ConfigLoader::load()`. No hand-rolled validation belongs here: out-of-domain raw strings (e.g. `--max-holes=-1`, `--max-holes=hot`) ride the loader's doors and surface at exit 2 via the `execute()` load-catch, messages owned by the coercion boundary (`max_holes must be >= 0`, `max_holes must be an integer, got 'hot'`).
- **Path B — report-file sinks / presentation**: `--html`/`--json` ride a DEDICATED Config leg (`$overrides['html'] ?? $report['html']` → `Config::$htmlReportDir`, under the `report` parent key); the remaining sink flags (`--sarif`, `--csv`, `--diff`, `--apply` targets…) and the presentation knobs parse inside `Command::parseRuntimeOptions()` into the `reportArgs`/`runtimeOptions` arrays threaded into `ReportStage(...)`, and never touch `$overrides` or `Config`. `--limit`-style coercion uses `ConfigLoader::coerceRuntimeInt/Float`. Copy the nearest shipped sibling before inventing a fourth route.
- **CI-gate flags**: Path A carries the value into `Config`; the GATE ITSELF is a post-analysis block in `Command::runAnalysis()`, beside the shipped ones, and it exits 3, not 2:

```php
        if ($config->maxHoles > 0) {
            $maxHoles = 0;
            foreach ($state->clusters as $cluster) {
                $holes = count($cluster->holes);
                if ($holes > $maxHoles) {
                    $maxHoles = $holes;
                }
            }
            if ($maxHoles > $config->maxHoles) {
                $output->writeln('<error>phpdup: --max-holes gate tripped — max cluster holes ' . $maxHoles . ' > ' . $config->maxHoles . '.</error>');
                return ['exit' => 3, 'state' => $state];
            }
        }
```

Mirror the sentinel posture of the neighbours: `$config->maxClusters > 0 && count($state->clusters) > $config->maxClusters` (gate disabled at `0`) and `fail_on_impact`'s canonical per-cluster `>=` comparison. Never re-write the gate formula into `execute()`'s preamble and never invent an `exit 2` refusal for a value the domain check would have answered.

**Verify**: `bin/phpdup analyze src --max-holes=-1; echo $?` → `2` (domain door); `bin/phpdup analyze src --max-holes=1; echo $?` → `3` (gate tripped, named line); `bin/phpdup analyze src --max-holes=0; echo $?` → normal run. Invalid input must print one `phpdup:` line — never an uncaught throw, never the boxed usage dump.

### Step 5 — If the flag is profile-seedable

There is no per-key roster in `Command` anymore: `resolveProfile()` deposits every value the selected profile carries into the `$profileOverrides` intermediate tier as-is (the once-S27 tier law — `defaults < profile < config file < CLI flags`), and `ConfigLoader::load()` merges that tier under the file. For a profile to be able to seed the new flag you only need the snake key in the `$flatKeys` roster + `KNOWN_KEYS` (Steps 6–7); then add the key to any `profiles/*.json` that should set it. A key outside the roster is inert to the resolver even when a profile names it.

### Step 6 — Wire the override into `ConfigLoader::load()`

Edit `src/Cli/ConfigLoader.php`. Three rows, plus one for numerics:

1. The `$flatKeys` roster (the array handed to `new OverrideResolver($flatKeys)`), e.g. the line `'low_memory', 'fail_on_impact', 'max_clusters',` gains `'max_holes',`.
2. The defaults map passed as the third argument to `$resolver->resolve($overrides, $dataTier, [...])`: `'max_holes' => $base->maxHoles,`.
3. The `new Config(...)` call:

```php
            maxClusters:                   $flat['max_clusters'],
            maxHoles:                      $flat['max_holes'],
```

4. Numeric flags additionally need the domain row in the `NUMERIC_KEYS` const — the ONE coercion boundary every CLI/file numeric crosses (`'int'|'float', min, max|null`):

```php
        'max_clusters'         => ['int',   0,    null],
        'max_holes'            => ['int',   0,    null],
```

String/boolean flags that skip the roster (the `ml_pair_url` family shape) read directly in the `Config(...)` call — `(string)($overrides['ml_pair_url'] ?? $data['ml_pair_url'] ?? $base->mlPairUrl)` — and nested bags (`report`, `db_symbols`, `drift_flags`) have dedicated `extract*()` legs; copy the nearest sibling in the same tier class, do not invent a fourth shape.

### Step 7 — Admit + validate the key in `ConfigLoader::validate()`

1. Add the snake_case key to `ConfigLoader::KNOWN_KEYS` (the public const; there is no private `$known` array to edit — `validate()` aliases the const). This is what stops `phpdup: Unknown config key 'max_holes' in phpdup.json`.
2. Add the message-channel assertion, guarded by `array_key_exists` so absent keys never trip it:

```php
        if (array_key_exists('max_holes', $data)) {
            $assertInt($data['max_holes'], 'max_holes', 0);
        }
```

(`$assertInt($v, $path, $min, $max = null)`, `$assertFloat01($v, $path)`, `$assertEnum($v, $path, $allowed)`, `$assertListOfStrings($v, $path)` — defined inside `validate()`; mirror the shipped `max_clusters`/`fail_on_impact` blocks.)

**Verify**:

```bash
printf '{"max_holes": -1}' > /tmp/bad.json && bin/phpdup analyze --config /tmp/bad.json --validate-config; echo $?   # 2, "max_holes must be >= 0 in /tmp/bad.json"
printf '{"max_holes": 2}' > /tmp/ok.json && bin/phpdup analyze --config /tmp/ok.json --validate-config; echo $?     # 0, "config OK"
```

(`--validate-config` without `--config=FILE` is itself a `phpdup: --validate-config requires --config=FILE` exit 2.)

### Step 8 — Decide the per-directory stance (belt law — do not skip)

Ask: does a real per-file reader consume the derived `Config` copy for this key? Readers live in the preprocessing worker tooling (`PreprocessWorker::processStream()`'s `$toolFor` keys), `BlockAstLoader`, and `FileScanner`'s exclude overlay. Then:

- **Yes (rare)**: add the key to the `shapeOverrides()` emit list AND give `Config::withOverrides()` an isset-consumption leg, AND add the live-behavior arm to `tests/Unit/Cli/PerDirOverrideBeltTest.php`. The belt pins the emitted set by name — an emitted key that no per-file reader observes fails `PerDirOverrideBeltTest` even though the property "moves" in `withOverrides()` (the once-S67 admitted-but-inert class).
- **No (every gate, report stance, whole-run knob)**: do **NOT** touch `shapeOverrides()`. Add the key to `ConfigLoader::REFUSED_PER_DIRECTORY` with a one-line rationale comment (cite the family it joins), then update the SAME belt: a `refusedKeyValues()` row carrying a schema-valid root value (`'max_holes' => 3,`) so the refusal-voice matrix and `testShedAndRootOnlyKeysShapeToNothing` cover it, and bump the two pinned `assertCount` numbers (KNOWN_KEYS and refused) with their provenance clauses extended. The totality equation `KNOWN_KEYS = admitted ∪ refused ∪ dedicated-arm` must hold in both directions — a new key that is neither admitted nor refused fails the belt just as loudly as a dropped refusal.

Whole-run stances (`similarity_threshold`, `sort`, `fail_on_impact`, `max_clusters`, `candidate_budget`, `max_holes`, …) are REFUSED by design: per-directory discovery walks the scanned tree, so a subtree choosing the gate would make one report carry member-dependent stances.

### Step 9 — Add the `Config` property and constructor check

Edit `src/Cli/Config.php`. Constructor-promoted readonly property with the default, then the body check (second defensive layer — `Config` is built directly by tests, and the belt's per-file `effectiveFor()` path re-runs `withOverrides()`):

```php
        // CI gate: exit code 3 when any single cluster carries more than N
        // anti-unification holes. 0 = disabled. CLI: --max-holes.
        public readonly int $maxHoles = 0,
```

```php
        if ($maxHoles < 0) {
            throw new \InvalidArgumentException("max_holes must be >= 0");
        }
```

`withOverrides()` carries an isset-cast leg per numeric stance (`maxHoles: isset($overrides['max_holes']) ? (int)$overrides['max_holes'] : $this->maxHoles,`) — mirror the `max_clusters` row. If Step 8 refused the key per-directory, the leg is precedent-consistent and harmless; the refused key must never GAIN a per-file reader.

### Step 10 — Update `docs/config-schema.json`

Add the top-level `properties` entry mirroring the validator exactly (type / minimum / default / description), including the ROOT CONFIG ONLY sentence when Step 8 refused per-directory — the shipped `max_clusters` property is the template:

```json
        "max_holes": {
            "type": "integer",
            "minimum": 0,
            "default": 0,
            "description": "CI gate: exit code 3 when any single cluster carries more than N anti-unification holes. 0 = disabled. CLI: --max-holes. ROOT CONFIG ONLY: a per-directory .phpdup.json carrying this key fails the load (it gates the one final report)."
        },
```

This is belt-mandatory, not courtesy: `ConfigSchemaParityTest` fails (set equality + type/default legs) unless the row matches admission.

### Step 11 — Update `docs/CLI.md`

Add the one-line row to the matching flag table (lead with the flag, mirror neighbour phrasing; state the sentinel). For a gate flag also extend the exit-3 row's enumeration in the "Exit codes" section — that table is the repo's single source of truth for codes and lists every tripping gate by name.

### Step 12 — Add `ConfigLoaderTest` coverage and run the gates

Edit `tests/Unit/Cli/ConfigLoaderTest.php`. Mirror the shipped gate-family trio (default / override-precedence / domain rejection):

```php
    public function testValidateRejectsMaxHolesBelowZero(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('max_holes must be >= 0');
        (new ConfigLoader())->validate(['max_holes' => -1]);
    }

    public function testMaxHolesDefaultsToZero(): void
    {
        $config = (new ConfigLoader())->load(paths: ['src'], configFile: null);
        $this->assertSame(0, $config->maxHoles);
    }

    public function testMaxHolesOverrideTakesPrecedence(): void
    {
        $config = (new ConfigLoader())->load(
            paths: ['src'],
            configFile: null,
            overrides: ['max_holes' => 2],
        );
        $this->assertSame(2, $config->maxHoles);
    }
```

**Verify** — gating commands (run the suite ONCE into a saved file per the house rule, then inspect):

```bash
vendor/bin/phpunit --filter 'ConfigLoaderTest|PerDirOverrideBelt|ConfigSchemaParity|ConfigDefaultHelpBelt|CliDefaultShadowing' </dev/null > /tmp/flaggates.out 2>&1   # expect OK
vendor/bin/phpstan analyse src/Cli/Command.php src/Cli/ConfigLoader.php src/Cli/Config.php --no-progress   # expect clean on touched files
vendor/bin/psalm --no-cache
bin/phpdup analyze src --max-holes=1; echo $?     # 3 (gate tripped — named line printed)
bin/phpdup analyze src --max-holes=-1; echo $?    # 2 (max_holes must be >= 0)
```

`vendor/bin/phpstan analyse` over the whole `src/` must exit 0 with `[OK] No errors` — the tree carries no standing phpstan findings and there is no baseline file; if flag work introduces one, fix it at source.

## Examples

**User**: "Add a `--max-holes=N` flag that fails CI when a cluster is too fragmented."

**Classification**: CI-gate family (like `--max-clusters`) — a gate is NOT a render cap: the report still prints, the run exits 3 naming the tripped gate. Domain is `int >= 0` with `0 = disabled`; the value is Config-persisted (CI gates must be settable from `phpdup.json`).

**Actions** (each quoted snippet below is the exact code that landed when this example was executed end-to-end on a /tmp copy of the repo at `5cc1f0c` — see the Result):
1. `Command::configure()` — append the `->addOption('max-holes', null, InputOption::VALUE_REQUIRED, 'Exit code 3 when any single cluster carries more than N anti-unification holes. ' . $defaults->maxHoles . ' = disabled. …')` row to the Detection tuning chain (Step 2 template).
2. `buildGroupedHelp()` — extend the `--min-impact, --min-safety, --fail-on-impact, --max-clusters,` line with `, --max-holes,` (Step 3); `ConfigDefaultHelpBeltTest` — add `'--max-holes' => ['max-holes', $defaults->maxHoles . ' = disabled.'],` to its `$advertised` map so the interpolated default stays pinned.
3. `parseCliOverrides()` — add `'max_holes' => $input->getOption('max-holes'),` (Step 4 Path A — no bespoke exit-2 block).
4. `ConfigLoader::load()` — roster `'max_holes'`, defaults map `'max_holes' => $base->maxHoles`, `Config(...)` row `maxHoles: $flat['max_holes']` (Step 6 items 1–3).
5. `ConfigLoader::NUMERIC_KEYS` — `'max_holes' => ['int', 0, null]` (Step 6 item 4).
6. `ConfigLoader::KNOWN_KEYS` — add `'max_holes'`; `validate()` — the `$assertInt($data['max_holes'], 'max_holes', 0)` block (Step 7).
7. Per-directory stance — REFUSE: add `'max_holes'` to `REFUSED_PER_DIRECTORY` (gates the one final report — whole-run stance family with `fail_on_impact`/`max_clusters`) and update `PerDirOverrideBeltTest`'s `refusedKeyValues()` + pinned counts (Step 8 "No" arm). Do NOT touch `shapeOverrides()`.
8. `src/Cli/Config.php` — `public readonly int $maxHoles = 0,` + `if ($maxHoles < 0) throw new \InvalidArgumentException("max_holes must be >= 0");` + the `withOverrides()` isset leg (Step 9).
9. `Command::runAnalysis()` — the gate block from Step 4, after the `--max-clusters` gate (exit 3, named line).
10. `docs/config-schema.json` — the `max_holes` property (Step 10); `docs/CLI.md` — flag-table row + exit-3 row extension (Step 11).
11. `tests/Unit/Cli/ConfigLoaderTest.php` — the three tests from Step 12.

**Result** (live transcript from executing this example on a /tmp copy — setup: `git worktree add --detach /tmp/flag-lab HEAD` + `.phpdup-cache` untouched, then **copy** `vendor` into the lab: a symlinked `vendor` poisons the experiment, because Composer's `autoload_psr4.php` resolves `$baseDir` from the file's REALPATH, so the lab would autoload the untouched repo's `src/` and every example edit would be invisible to the gates):

```
$ bin/phpdup analyze src --max-holes=1   ; echo rc=$?   # tripped
phpdup: --max-holes gate tripped — max cluster holes 18 > 1.
rc=3
$ bin/phpdup analyze src --max-holes=0   ; echo rc=$?   # sentinel = disabled, normal run
rc=0
$ bin/phpdup analyze src --max-holes=-1  ; echo rc=$?
phpdup: max_holes must be >= 0
rc=2
$ bin/phpdup analyze src --max-holes=hot ; echo rc=$?
phpdup: max_holes must be an integer, got 'hot'
rc=2
$ bin/phpdup analyze --config /tmp/ok.json  --validate-config ; echo rc=$?   # {"max_holes": 2}
phpdup config OK: /tmp/ok.json
rc=0
$ bin/phpdup analyze --config /tmp/bad.json --validate-config ; echo rc=$?   # {"max_holes": -1}
phpdup: max_holes must be >= 0 in /tmp/bad.json
rc=2
$ bin/phpdup analyze /tmp/with-per-dir-dotfile ; echo rc=$?   # .phpdup.json {"max_holes": 5}
phpdup: max_holes is not a per-directory key (root phpdup.json only): …/.phpdup.json
rc=2
```

`vendor/bin/phpunit --filter 'ConfigLoaderTest|PerDirOverrideBelt|ConfigSchemaParity|ConfigDefaultHelpBelt|CliDefaultShadowing'` → `OK (135 tests, 1528 assertions)` (run from the lab AFTER the twelve edits above); psalm green; phpstan clean on the touched files; `tests/Golden` md5sums byte-identical before/after (gate flags must not perturb report bytes — Golden is the canary that they didn't).

## Common Issues

- **`phpdup: Unknown config key 'max_holes'` from `--validate-config`** after Step 10: Step 7.1 was skipped — add the snake_case key to `ConfigLoader::KNOWN_KEYS` (validate() enforces that const; there is no separate whitelist). The same miss in the OTHER direction — `KNOWN_KEYS` member without the schema property — fails `ConfigSchemaParityTest`, so both edits are mandatory in one commit.
- **CLI flag silently ignored, default always used**: kebab/snake mismatch, or the key is missing from the `$flatKeys` roster in `load()` (the resolver never sees unrostered keys), or the defaults-map row is absent. `parseCliOverrides()` drops `null`s by design, so an option name typo in `getOption('…')` looks identical to "flag not passed".
- **Gate fires on every run / never fires**: the sentinel is `0 = disabled`; the gate block must guard `> 0` (or `>= 1` where the domain demands a real threshold) exactly like the `--max-clusters`/`--fail-on-impact` neighbours, and compare with the operator the finding's semantics call for (`>` for counts, `>=` for the impact family). A `0` gate value that exits 3 is a sentinel inversion; a gate that ignores its own value is the missing `> 0` guard.
- **Wrong exit code for a bad gate value** (e.g. exiting 2 from a hand-written `>= 1` block, or 3 during admission): do not hand-roll validation. Out-of-domain values exit 2 through `NUMERIC_KEYS`/`validate()`; exit 3 is reserved for post-analysis gate trips and the pre-pipeline safety-gate family. Re-read the Critical exit-code bullet.
- **`PerDirOverrideBeltTest` red after adding a key**: the belt caught a stance leak — either the key went into `shapeOverrides()` without a per-file reader (move it to `REFUSED_PER_DIRECTORY` + `refusedKeyValues()` + count bumps), or the totality equation broke because you admitted/refused inconsistently. Refused keys must never gain per-file readers.
- **`CliDefaultShadowingTest` red**: a render-only flag (`--limit`/`--min-safety`/`--max-memory` family) got wired into `$overrides`/`Config`. Route it through `parseRuntimeOptions()` + `coerceRuntimeInt/Float` instead (Critical carve-out).
- **`--help` shows the flag in Symfony's list but not the grouped cheat-sheet**: Step 3 was skipped — `buildGroupedHelp()` is hand-maintained.
- **PHPStan finding after your change**: fix it — `vendor/bin/phpstan analyse` is expected to exit 0 on the whole `src/` (no standing findings, no baseline file to hide behind).
- **Profile flag stays at default after `--profile=laravel`**: the key is not on the `$flatKeys` roster (profile tier only feeds rostered keys), or the `profiles/*.json` you expected doesn't carry it; profiles are plain key/value JSON — see Step 5.
- **`composer.lock` shows up in `git status`**: only because `composer.json` changed — regenerate via `composer update` and stage it (tracked since once-S127).
- **Stale line numbers in this skill**: anchors here are SYMBOL landmarks (`ConfigLoader::KNOWN_KEYS`, `Command::runAnalysis()`) on purpose — the once-078 postmortem showed numeric line anchors rot within a wave. Grep for the symbol; do not renumber.
