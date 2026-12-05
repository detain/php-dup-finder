---
name: add-pattern-tag
description: >-
  Adds a new pattern-recognizer tag to phpdup's refactor stage by implementing
  a private detector on src/Refactor/PatternRecognizer.php that looks up the
  single-pass MemberFacts dict, registering it in tag() and the class
  docblock's tag inventory, and adding a matching scenario in
  tests/Unit/Refactor/PatternRecognizerTest.php. Use when the user says
  'add pattern tag', 'recognise <archetype>', 'tag clusters as <pattern>',
  'detect <framework idiom>', or wants a new structural/domain/framework
  archetype added to the existing list (sql-builder, controller-action,
  db-op, …). Capabilities: facts-lookup detection over MemberFacts structs
  collected once per member by collectFacts() (output-042 traversal policy —
  detectors never run their own NodeFinder walks), hole-kind inspection over
  Cluster->holes, fully-qualified-name/path matching on
  Block->class/->namespace/->file, fail-closed `$f === null` skips for
  unloaded ASTs, the docblock-inventory parity belt, and the output-S18
  fixed-vocabulary roster idiom. Do NOT use for: architectural findings
  (those live in src/Architecture/Analyzers/), CLI flags to filter tags
  (none exist — tags are always emitted on Cluster->patternTags), modifying
  signature output (that's src/Refactor/SignatureBuilder.php), or clustering
  thresholds (Clusterer.php).
paths:
  - src/Refactor/PatternRecognizer.php
  - tests/Unit/Refactor/PatternRecognizerTest.php
---
# add-pattern-tag

## Critical

- **Pattern tags are advisory.** They never change clustering, scoring, or signature output — they are a `string[]` label list assigned to `Cluster->patternTags` by `tag()` and rendered by reporters (`CliReporter::renderTags`). Do NOT thread a CLI flag through `src/Cli/Command.php` or `src/Cli/Config.php` to gate emission; the existing tags are always emitted.
- **One collecting walk — detectors do NOT walk (output-042 traversal policy).** `tag()` collects each loaded member AST exactly once into a `MemberFacts` struct via `PatternRecognizer::collectFacts()`, and hands every AST-based detector the `array<int,?MemberFacts>` dict. Your detector is a LOOKUP over those structs. Never `new NodeFinder()` inside a detector — that re-adds the ~15-traversals-per-cluster hot loop the class docblock legislates out (the "Traversal policy" law, `src/Refactor/PatternRecognizer.php` :27-37; the run-scoped WeakMap memo in `collectFacts()` keeps one walk shared with `SolidAnalyzer` — do not bypass it).
- **Fail-closed AST policy (output-021 evidence law).** A `null` entry in the facts dict marks a member whose AST was never loaded — no evidence, no tag: skip it (`if ($f === null) continue;`). Class-name / file-path / member-name / hole-kind detectors read metadata that survives lazy parsing (`$m->class`, `$m->file`, `$m->name`, `$m->namespace`, `$cluster->holes`) and need no facts at all. A detector that inspects the member's ROOT node directly (the `isTrivialAccessor` pattern) still guards `if ($m->ast === null) continue;` first. Tags feed `SafetyScorer::TAG_DELTAS` and user-visible JSON `pattern_tags` / CLI/HTML chips, so every tag must be backed by evidence, never by the mere absence of an AST.
- **The class docblock inventory is load-bearing, not optional.** The header carries `Full tag inventory, matching what tag() emits:` (:53) listing every tag under three family headings, and `testHeaderDocblockMatchesTagEmissionInventory` (`tests/Unit/Refactor/PatternRecognizerTest.php` :316) asserts the inventory equals the `$tags[] = '…'` lines in `tag()`. Register a tag without its inventory line (or vice versa) and the suite fails.
- **PHP-Parser 5 quirks.** `Node\Stmt\Throw_` does NOT exist — match a throw via `$stmt instanceof Node\Stmt\Expression && $stmt->expr instanceof Node\Expr\Throw_` (see `isValidationChain`). `Node\Identifier` exposes `->name` (a string); only `Node\Name` takes `->toString()` — `isHttpCall` shows the split.
- **Strict types, final class, PHP 8.3 floor** (`composer.json`). `PatternRecognizer` is `final` with `declare(strict_types=1);` at file top. New detectors are `private` and return `bool` (no nullable returns).
- **No baseline to hide in.** PHPStan (level 6) and Psalm (errorLevel 6) run over `src/` only and Psalm has NO baseline file (deleted at once-S83) — every finding is a hard error. Fix issues at source; do not re-baseline, and do NOT widen either tool to `tests/Fixtures/`.
- **Run the existing suite before claiming done.** `vendor/bin/phpunit --testsuite Unit` must stay green (`failOnWarning` and `failOnNotice` are ON in `phpunit.xml` — any deprecation fails the build).

## Instructions

Line citations below are spot-verified; in this repo they drift — locate anchors by their symbol/token (method name, heading text), not by assuming the number is stable.

### Step 1 — Pick the tag name and category

Tag names are lowercase, hyphenated, singular nouns (`sql-builder`, `controller-action`, `db-op`, `loop-map`). Choose among the four live detector families (exemplars inside `tag()`, :190-228):

- **Hole-shape** (exemplars `isStrategy` :247, `isConfigDriven`, `hasOptionalSegments`): reads `$cluster->holes` only (kinds `literal`, `name`, `call`, `optional_block`). No facts, no AST.
- **Name-based** (exemplars `isServiceProvider` :568, `isCrudHandler`, `isControllerAction`, `isMigration`, `isRepositoryMethod`, `isEventListener`, `isEloquentModel`): reads `$m->class`, `$m->namespace`, `$m->file`, `$m->name`. No facts, no null-guard; works whether or not member ASTs are loaded.
- **Facts-based** (exemplars `isLoopMap` :586, `isSqlBuilder`, `isSqlQuery`, `isHttpCall`, `isErrorHandler`, `isBuilderChain`, `isStateMachine`, `isValidationChain`, `isQueryBuilderChain` :840, `isDbOp` :869): iterates the `array<int,?MemberFacts>` dict — pure lookups over collected buckets.
- **Hybrid name+facts** (exemplars `isContainerRegistration` :813, `isTrivialAccessor` :896): gates on member metadata while iterating `$cluster->members as $i => $m`, then requires shape evidence from `$facts[$i]` (skipping when it is `null`).

Verify before proceeding: confirm the new tag is NOT already an architectural finding (those live under `src/Architecture/Analyzers/` and emit `Finding` objects, not `patternTags`).

The `MemberFacts` buckets you may read (constructor :1072, all in document order):

| field | type | notes |
|---|---|---|
| `ifs` | `list<Node\Stmt\If_>` | |
| `switches` | `list<Node\Stmt\Switch_>` | |
| `matches` | `list<Node\Expr\Match_>` | v5 arms: default has `conds === null` |
| `foreaches` | `list<Node\Stmt\Foreach_>` | |
| `tries` | `list<Node\Stmt\TryCatch>` | |
| `methodCalls` | `list<Node\Expr\MethodCall>` | |
| `funcCalls` | `list<Node\Expr\FuncCall>` | |
| `staticCalls` | `list<Node\Expr\StaticCall>` | |
| `strings` | `list<string>` | `String_` literal values only — interpolation parts are `Node\InterpolatedStringPart` in v5, NOT `String_`, and are excluded |
| `hasConcat` | `bool` | any `BinaryOp\Concat` in the body |
| `hasDbOpAttribute` | `bool` | any node carrying the `phpdup.dbOp` attribute |
| `lowerMethodNames` | `list<string>` | lower-cased names of Identifier-named method calls — scan THESE with `str_contains`/`str_starts_with`/`in_array` (output-S18: every lower-casing happens once in the walk, never per detector call) |
| `lowerFuncNames` | `list<string>` | lower-cased full names of Name-named function calls; qualified names keep separators (`\DBAL\prepare` → `"dbal\prepare"`) |

`methodNames()` (:1100) is the accessor `SolidAnalyzer` uses — same list as `lowerMethodNames`.

### Step 2 — Add the detector method to `src/Refactor/PatternRecognizer.php`

Append a `private` method named `is<TagCamelCase>` (e.g. `isMessageHandler`, `isLoggerCall`) at the end of the class, alongside the existing detectors. Boilerplate per family:

**Name-based template** — model after `isServiceProvider` :568:

```php
/**
 * One-line description matching the existing docblock style.
 */
private function isMyTag(Cluster $cluster): bool
{
    foreach ($cluster->members as $m) {
        $cls = (string)$m->class;
        if (!str_ends_with($cls, 'MySuffix')) continue;
        $name = (string)$m->name;
        if ($name === 'handle' || $name === '__invoke') return true;
    }
    return false;
}
```

**Facts-lookup template (the AST-shape family's ONLY form)** — model after `isLoopMap` :586, which reads `$f->foreaches` instead of traversing:

```php
/** @param array<int,?MemberFacts> $facts */
private function isMyTag(Cluster $cluster, array $facts): bool
{
    static $verbs = ['debug', 'info', 'notice']; // fixed vocabulary: scan the rosters, already lower-cased
    foreach ($facts as $f) {
        if ($f === null) continue; // unloaded AST: no evidence, no tag
        foreach ($f->lowerMethodNames as $name) {
            if (in_array($name, $verbs, true)) return true;
        }
        foreach ($f->methodCalls as $mc) { // node-level shape predicates read the stored nodes directly
            // e.g. if ($mc->name instanceof Node\Identifier && $mc->args !== []) return true;
        }
    }
    return false;
}
```

**Hybrid template** — model after `isContainerRegistration` :813: iterate `$cluster->members as $i => $m`, gate on `$m->name`, then read `$facts[$i]` and `if ($f === null) continue;` (its `str_starts_with($name, 'register')` arms are the output-S18 prefix idiom). For ROOT-shape predicates (whole-body forms) mirror `isTrivialAccessor` :896: guard `$m->ast === null` and inspect `$m->ast` / its immediate `stmts` — no descent below one level unless the node families you need are already buckets.

**Hole-shape template** — model after `isStrategy` :247:

```php
private function isMyTag(Cluster $cluster): bool
{
    if (count($cluster->holes) !== 1) return false;
    return $cluster->holes[0]->kind === 'call';
}
```

**If your shape needs a node family the struct does not carry** (e.g. `New_` expressions): do NOT write a second walk in the detector — add ONE bucket to `computeFacts()` (:965, inside the existing `$nodes` loop, document order) and a matching constructor parameter on `MemberFacts` (:1049). The walk is shared with `SolidAnalyzer` and memoized per run; extend it once, never per-detector. Regexes stay only where a real character class is needed (compare `isSqlBuilder` :309's `\b(FROM|INTO)\s+\w*` arm); fixed vocabularies become `str_contains`/`in_array` over the pre-lower-cased rosters, with a length guard for fixed prefixes like `isSqlQuery` :649.

Verify before proceeding: the method is `private`, returns `bool`, carries the `@param array<int,?MemberFacts> $facts` line whenever it takes facts (match the neighbours' one-liner docblock style), and contains no `NodeFinder` / `Traverser` usage.

### Step 3 — Register in the `tag()` loop

Edit `tag()` (`src/Refactor/PatternRecognizer.php` :190-228). Append ONE line inside the matching group, aligned with its neighbours:

- Hole-shape detectors: first block (after `hasOptionalSegments`, :206).
- Framework-aware name/facts detectors: the IX.A block (after `isQueryBuilderChain`, :216).
- Domain-pattern detectors: the I.A.2-7 block (after `isTrivialAccessor`, :226 — bottom of the loop, just above `$cluster->patternTags = $tags;`).

Exact line format — pass `$facts` whenever your detector takes it:

```php
if ($this->isMyTag($cluster, $facts))         $tags[] = 'my-tag';
```

Do not add a `return` or break — every detector runs unconditionally and `$tags` accumulates; `patternTags` is assigned fresh on each `tag()` call (there is no merge with previous state and no dedup pass — a duplicate registration would duplicate the tag, and one registration line is all you need).

Verify before proceeding: grepping `'my-tag'` in `src/Refactor/PatternRecognizer.php` shows exactly TWO hits — the `tag()` registration line and (after Step 6) the docblock inventory line — one each. The detector method itself does not reference the tag string.

### Step 4 — Add tests in `tests/Unit/Refactor/PatternRecognizerTest.php`

The test file lives at `tests/Unit/Refactor/PatternRecognizerTest.php`. Namespace: `Phpdup\Tests\Unit\Refactor`. Class is `final class PatternRecognizerTest extends TestCase`.

Per the output-064 mandate (section banner at :340): every tag gets its own detection scenario — ONE positive test (required) plus ONE absence test (strongly recommended; absence tests are what keep advisory tags honest). Choose the helper by category:

**Hole-shape test** — model after `testStrategyTagWhenSingleNameHole`:

```php
public function testMyTagWhenSomeHoleShape(): void
{
    $cluster = new Cluster('TEST', $this->dummyMembers(), 1.0, false);
    $cluster->holes = [
        new Hole('__P0', 'call', ['fooBar()', 'bazQux()']),
    ];
    (new PatternRecognizer())->tag($cluster);
    $this->assertContains('my-tag', $cluster->patternTags);
}
```

**Name-based test** — model after `testRepositoryMethodTag`:

```php
public function testMyTagFromClassSuffix(): void
{
    $blocks = $this->dummyMembers('handle');
    foreach ($blocks as $b) {
        $b->class = 'AcmeMySuffix';
    }
    $cluster = new Cluster('TEST', $blocks, 1.0, false);
    (new PatternRecognizer())->tag($cluster);
    $this->assertContains('my-tag', $cluster->patternTags);
}
```

**Facts-shape test** — model after `testLoopMapTag` / `testSqlBuilderTagFromConcatAndQueryChain` (:344), which feed real parsed code through `blocksFromCode()`:

```php
public function testMyTagFromFactsShape(): void
{
    $blocks  = $this->blocksFromCode('<?php function f($logger) { $logger->info("ping"); }');
    $cluster = new Cluster('TEST', [$blocks[0], $blocks[0]], 1.0, false);
    (new PatternRecognizer())->tag($cluster);
    $this->assertContains('my-tag', $cluster->patternTags);
}
```

**Fail-closed absence arm** — pin the output-021 law for a facts/hybrid detector: `Block::$ast` is public-mutable, so setting `$blocks[0]->ast = null;` on the member simulates an unloaded AST; assert the tag is ABSENT.

Use the existing helpers — `blocksFromCode()` (:412, `AstParser` + `BlockExtractor(minSize: 1)`), `dummyMembers(string $name = 'someMethod')` (:838, two identical parsed blocks), `blockWithDbCall()` (:811, the escape hatch for synthetic AST attributes — mirror it only when you need one; do NOT hand-roll a `Block` otherwise).

Verify before proceeding: no new imports beyond those already at the top of `PatternRecognizerTest.php` unless you truly need one.

### Step 5 — Run static analysis and tests

From the repo root, sequentially. ANY failure is fixed in your code — there is no psalm baseline to add to:

```bash
vendor/bin/phpunit --testsuite Unit
vendor/bin/phpunit --testsuite Golden
vendor/bin/phpstan analyse
vendor/bin/psalm
```

If your detector fires on the Golden fixtures' clusters, the snapshots' `pattern_tags` arrays shift: refresh deliberately with `UPDATE_SNAPSHOTS=1 vendor/bin/phpunit --testsuite Golden`, then re-run the suite WITHOUT the env var to prove green, and disclose the snapshot diff in the commit body. Never let a golden move silently.

Verify before claiming done: all four exit 0. If `failOnNotice` triggers from a PhpParser deprecation, fix the API usage (typically a `Node\Identifier` string cast).

### Step 6 — Add the docblock inventory line (belt-enforced, not optional)

Add ONE line to the `Full tag inventory, matching what tag() emits:` list (class docblock, :53-107) under the family heading that matches your detector (`--- hole-shape based (no AST needed) ---`, `--- name-based (no AST needed) ---`, or `--- AST-based (require loaded member ASTs) ---`). Exact shape — a bare tag, padding to the description column, then an em dash `—`, matching its neighbours' alignment:

```
 *   my-tag              — one-line description of the evidence
```

`testHeaderDocblockMatchesTagEmissionInventory` (:316) parses `^ \*   ([a-z][a-z-]+) +—` from the docblock and compares, order-free, against tag()'s `$tags[] = '…'` lines — wrong indent, wrong dash, or a missing line fails the suite. Do not edit `docs/CLI.md` (no flag exists) or `docs/config-schema.json` (no schema field exists).

## Examples

### Example 1 — Name-based tag: dispatcher classes

**User says:** "Add a pattern tag `message-handler` for classes whose name ends in `Handler` and whose member is `__invoke` or `handle`."

**Actions taken:**

1. Name-based tag — no facts needed, no null-guard, works with unloaded ASTs.
2. Add `isMessageHandler(Cluster $cluster): bool` per the Step 2 name-based template (guard `str_ends_with($cls, 'Handler')`, then whole-name `__invoke`/`handle` check).
3. Register in the IX.A block of `tag()`, next to `isEventListener`:
   ```php
   if ($this->isMessageHandler($cluster))            $tags[] = 'message-handler';
   ```
4. Add the inventory line under `--- name-based (no AST needed) ---`.
5. Add `testMessageHandlerTag()` mirroring `testEventListenerTag` (positive + absence), run the Step 5 gates.

**Result:** Clusters whose first member is `App\MessageHandler\SendInvoiceHandler::__invoke` now carry `message-handler` in `$cluster->patternTags`, rendered by `CliReporter::renderTags` and surfaced in HTML/JSON reports.

### Example 2 — Facts-lookup tag: logging calls

**User says:** "Recognise clusters that wrap logger calls (`debug`/`info`/`notice`/`warning`)."

**Actions taken:**

1. Facts-based tag. Add `isLoggerCall(Cluster $cluster, array $facts): bool` using the Step 2 facts template — scan `$f->lowerMethodNames` (already lower-cased in the walk, output-S18) with `in_array` against a `static $verbs`; no traversal, no per-call `strtolower`.
2. Register in the I.A.2-7 block:
   ```php
   if ($this->isLoggerCall($cluster, $facts))       $tags[] = 'logger-call';
   ```
3. Add the inventory line under `--- AST-based (require loaded member ASTs) ---`.
4. Add `testLoggerCallTag()` via `blocksFromCode()` plus the fail-closed absence arm (`$blocks[0]->ast = null;` → assert ABSENT).
5. Run the Step 5 gates; re-pin goldens only if a fixture cluster fires the tag.

**Result:** Logger-wrapper clusters are tagged `logger-call` in reports — and the run still performs exactly one facts walk per loaded member AST.

## Common Issues

**"I need a node family MemberFacts doesn't collect"**
— Extend `computeFacts()` (:965) + the `MemberFacts` constructor (:1049) with one more document-order bucket inside the existing single walk. Never add a second traversal per detector — that is the exact hot loop the docblock law (:27-37) forbids, and it would double-count against the `factWalks()` memo observability seam (:185).

**"Call to undefined method PhpParser\Node\Identifier::toString()"**
— `Node\Identifier` exposes `->name` (a `string`), not `->toString()`. Use `$node->name->name` for method-name checks and `$node->name->toString()` only for `Node\Name` (FQNs / function calls). See the split in `isHttpCall` :685-698.

**"Class PhpParser\Node\Stmt\Throw_ not found"**
— PHP-Parser 5 removed `Stmt\Throw_`. Match via `$stmt instanceof Node\Stmt\Expression && $stmt->expr instanceof Node\Expr\Throw_` (see `isValidationChain` :296).

**Psalm: "PossiblyNullPropertyFetch on Block::$ast" / detector tags nothing**
— Facts detectors never touch `$m->ast`; they iterate the dict and skip `null` entries (`if ($f === null) continue;`). Only the ROOT-shape family (after `isTrivialAccessor` :899) reads `$m->ast` directly — there the `=== null` guard is mandatory before any property fetch.

**PHPUnit: "assertContains 'my-tag' not in patternTags"**
— Four failure modes: (1) you forgot to register the detector in `tag()` — the grep in Step 3 must show the registration line; (2) you registered it but every member's AST is unloaded and your detector is facts-based — fail-closed means no evidence, no tag; (3) `blocksFromCode()` returned the wrong block (assert `assertNotEmpty($blocks)`); (4) in a hybrid detector, `$facts[$i]` is mispaired — you must iterate `$cluster->members as $i => $m` so indices line up (see `isContainerRegistration` :816).

**PHPUnit: parity belt `testHeaderDocblockMatchesTagEmissionInventory` fails**
— Your `tag()` registration and the class-docblock inventory line must exist as a pair (Step 3 + Step 6). Check the inventory line's exact shape: `*   ` + tag + spaces + em dash `—`.

**phpunit `failOnNotice` fails on a deprecation from PhpParser**
— You're using a removed Node accessor. Run `vendor/bin/phpunit --testsuite Unit --display-deprecations` to see the exact deprecation and fix the call site. Do not silence with `@` or `error_reporting()` — `phpunit.xml` will still fail.

**Tag appears twice in `patternTags`**
— You registered it in two groups inside `tag()`. There is no dedup pass — `tag()` builds the list and assigns it once — so one registration line is all you need. Remove the duplicate.
