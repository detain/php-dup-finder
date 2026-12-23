# phpdup — plugin & extension contract

Status page for the extension surfaces **exactly as they exist on disk**
(audited 2026-12-04). It states what phpdup actually does to a plugin,
what the `serve` wire actually accepts, and which persistence semantics a
plugin author shares — no aspirational verbs. Every claim below is owned by
the named file; the hook-contract epochs are §2, the `once-211` citation
erratum is §5.

## 1. The runtime hook surface — one interface

`Phpdup\Normalization\NormalizationPlugin`
(`src/Normalization/NormalizationPlugin.php`) is the entire runtime hook
surface phpdup offers:

```php
interface NormalizationPlugin
{
    public function visit(Node $node, string $mode): void;
}
```

How it is actually invoked (all of this is `src/Normalization/Normalizer.php`
behavior, pinned by `tests/Unit/Normalization/`):

- **Once per node, in EVERY mode** — `strict`, `default` and `aggressive`
  all call `visit()`, each time AFTER that mode's built-in passes have run
  over the node: `strict` = identifier pass only; `default` = + literal and
  named-argument canonicalization; `aggressive` = + name and attribute
  passes. `$mode` names the built-in set the node was already put through —
  plugins self-gate on it (the docblock's law).
- **Match/switch**: the fold replaces nodes in a later `leaveNode` pass, so
  a plugin sees the original `Match_`/`Switch_` shape, never the synthetic
  `__MATCH__` call.
- **Mutations** to `$node` are picked up by the surrounding `NodeTraverser`.
- **Registration order is execution order.** There is no priority API.
- **Throwing is contained, never fatal** (php-dup-finder-once-140, exec-era
  step once-S69, commit `ba1f7b8`; surfaced from the worker leg by exec-era
  step E-05/once-014): each `visit()` runs inside a per-plugin
  try/catch; a thrower is quarantined for the remainder of THAT
  `normalize()` call (every call re-arms it), surviving plugins keep their
  cadence, and one skip-note (FQCN + first reason) rides the run's
  `summary.scan_notes` carrier. A degraded run completes with exit 0 and
  its notes. The containment is identical on the worker mint leg and the
  lazy AST-reload leg (`src/Extraction/BlockAstLoader.php`), which is what
  keeps structural hashes reproducible. Surfacing is identical too, on
  every posture: the master-side legs drain their notes in-process, and a
  forked worker ships its memoised notes to the parent as ONE terminal
  scalar-JSON `plugin_notes` row on the worker wire
  (`Phpdup\Util\Framing::ROW_PLUGIN_NOTES`, ingested into the same carrier
  with per-string dedupe — a plugin that throws on many files is named
  once, never spammed). A worker killed before its batch completes emits
  no row: a contained failure stays contained. Fork and serial runs agree
  on `summary.scan_notes` because they consume the same row stream.
- **Instances are per leg** (php-dup-finder-once-178): both renormalising
  legs build their own `PluginRegistry` — a plugin is instantiated per leg
  and must not carry state across visits; stateful drift between the legs
  surfaces as a reload-hash refusal (the member is excluded from the
  refactor leg).

### Loading, admission, and the trust boundary

- Plugins are named as FQCNs under `normalization.plugins` in the ROOT
  `phpdup.json` — the only admitted sub-key of `normalization`
  (`docs/config-schema.json`; `Config::normalizationPlugins`).
- **Root-only**: a per-directory `.phpdup.json` carrying `normalization` —
  one of the 46 keys in `ConfigLoader::REFUSED_PER_DIRECTORY` — is REFUSED
  loudly at discovery, together with 10 more root-only keys refused by
  dedicated era arms (`fingerprint_id_mode`, the `scope`/`score_mode`
  stances, the baseline/diff/debug-log write-and-reference family). Belt
  for the roster: `tests/Unit/Cli/PerDirOverrideBeltTest.php`; belt for
  this sentence's two counts and the docblock census equation, doc-vs-code
  in both directions: `tests/Unit/Cli/AdmissionTotalityDocblockBeltTest.php`.
  A scanned tree can never name plugin classes, cache dirs, write targets
  or suppression lists.
- Names must be **composer-autoloadable**; installing plugin code is a
  dependency-management act, not a phpdup config act.
- `PluginRegistry::fromClassNames()` gates BEFORE construction
  (`class_exists` → `is_subclass_of` → only then `new`): a non-plugin name
  never reaches a constructor, so arbitrary autoloadable classes cannot
  leak ctor side effects. Constructors must take **no arguments**; every
  failure is a `RuntimeException` naming the entry.
- The CLI's parent-process screen `PluginRegistry::screenClassNames()`
  (first-run-era numbering — see §5: php-dup-finder-once-075, step
  once-S66, commit `b5fe197`) runs the identical gate order
  once up front and COLLECTS failing entries — the run is rebuilt on the
  surviving names alone (degrade, never rc-255).
- The plugin roster is bound into the per-worker tooling key
  (`src/Parallel/PreprocessWorker.php` `$toolFor`) and reaches the
  `IndexStore` config-key header — plugin lists can never mix warm caches.

## 2. Hook-contract epochs (dated)

There is **no machine-readable version marker** — no manifest, no
`pluginApiVersion()`; this page and the interface docblock are the human
pin once-211 asked for. A formal epoch constant is deliberately not added
while the contract is stable (§2 rows after the first one are already-banked
history). A plugin written against Epoch 1 must be re-audited before it is
named in a config: it now also runs under `strict`/`default`.

| Epoch | Since | Contract as it changed |
|---|---|---|
| 1 (historical) | — | `visit()` sat behind the `strict`/`default` early-returns: plugins ran ONLY under `aggressive`; a throwing plugin killed the run (rc-255 on the reload leg). |
| 2 | 2026-11-22, commit `ee25b84` | Plugin loop relocated to close EVERY mode branch: once per node, post-builtin, per mode, self-gating on `$mode`. With no plugins registered the traversal is byte-identical to Epoch 1 in all three modes. (First-run-era plan numbering; the docblock cites that era's finding id — see §5.) |
| 2-containment | 2026-12-04, commit `ba1f7b8` (exec-era once-S69) | Per-call throw quarantine + skip-note carrier, deterministic on both renormalising legs. |
| 2-surfaced | 2026-12-23, exec-era E-05 (once-014) | Worker-side skip notes reach `summary.scan_notes` over the terminal scalar-JSON `plugin_notes` wire row; before it a FORKED run degraded in silence (contained, memoised, never minted outward). No `visit()` semantics moved. |
| 2-rostered | 2026-12-04, exec-era once-S99 | §4's wire roster: the inert-key family became refusal, not evaporation. No `visit()` semantics moved. |

## 3. What is NOT a plugin hook

So the surface can't be guessed at: phpdup has **no event dispatcher, no
`hooks.json`, no subscriber registration, no unload API, and no per-plugin
config bag** (constructors are argumentless by admission). Reporters,
pipeline stages, block kinds, pattern tags and `db_symbols` packs are
source-tree contributions (the "Adding things" recipes in `AGENTS.md`), not
runtime plugins. `db_symbols` and `profiles/db-aware-*.json` extend the
DATABASE-op vocabulary through data only — no code execution — and custom
op entries are validated, not consumed as written: `DbOpRegistry`'s
constructor routes every `customMethodOps`/`customFunctionOps` value
through `requireCanonicalOp()` — a non-canonical op throws, naming the
entry and listing the five valid ops (once-210, CLOSED in the exec era by
step once-S98, commit `afe3dfd`). The MCP surface
(`src/Server/ToolServer.php`, `docs/adr/0004-agent-tool-surface.md`) is a
built-in agent API, not an extension point.

## 4. serve wire contract — consumed keys and the inert roster

The `serve` wire (HTTP `POST /jobs` and the worker's RUN frame) consumes
EXACTLY:

- `paths` — required, non-empty list of in-root relative paths (confined
  and re-validated at both layers);
- `exact_only` — optional, real boolean (shape-gated 400; a non-bool is
  refused, never coerced).

Every other root-config key is refused with `400 "job payload must not
set: …"` BEFORE any job is minted — and the worker mirrors the verdict
byte-for-byte on RUN frames (`"RUN frame must not set: …"`). The shared
roster is `Application::REFUSED_PAYLOAD_KEYS` (single source of truth, both
layers), and since once-S99 it names the WHOLE family: every
`ConfigLoader::KNOWN_KEYS` member except `paths` — including
`normalization` (a job payload can never name plugin classes),
`cache_dir`, `apply`, `report`, `accepted`, `debug_log`, the `ml_pair_*`
and `llm_*` endpoint families, and every clustering/report posture key.
This is the wire twin of the per-directory totality roster (§1), pinned
mechanically the same way — a new config key that skips a wire decision
fails the suite.

Why loudly and not silently (the program's own lesson,
`docs/CLI.md`'s root-only-key table): before once-S99 a payload carrying
any of those keys got a green `202` and the keys evaporated — the client
believed it had set plugins/cache/apply on a job, while the worker ran
`Config::defaults($paths)`. Silent inertness was the vehicle of the
once-076 exploit class (first-run-era numbering — see §5); the roster
closes the same belief gap on the wire.

`ml_pair_url` and friends **stay fully functional where they were always
functional**: root `phpdup.json`, profiles and CLI flags. The refusal is
wire-scoped, never feature-scoped.

Loudly DEFERRED leg: `POST /analyze` still decodes `paths`/`exact_only`
and ignores everything else — arming the same roster there was outside
once-S99's lock (`src/Server/Application.php` roster leg only) and is
recorded here, so no one mistakes `/analyze` for admission-total. This
page is that deferral's permanent record: the decision lives in the prose
above, not in a lane report.

## 5. Cache semantics & the relocation note (cite correction)

Plugins participate in the same persistence ground truth every run rides:

- Four disk stores: `IndexStore`, `ClusterCache` (`src/Persistence/`) plus
  `AstCache`, `TokenCache` (`src/Parsing/`) — all four behind the ONE
  cache-dir trust guard `EnforcesPrivateCacheDir` (php-dup-finder-once-058,
  step once-S34): symlinked roots refused, group/world-writable roots
  stripped to 0755 or the store switches off, fresh roots land absolute
  0700, a refused store reads AND writes zero bytes.
- Every `unserialize()` of cache or worker-wire bytes rides
  `SerializedClassAllowList` (explicit class rosters + one shared
  blocked-class screen; the PhpParser family admitted by property, per
  engine-S39's curation rule), behind the shell-S11/S12 class-header byte
  gate that screens raw bytes BEFORE the bounded graph walk owns the
  verdict. Unknown classes decode to `__PHP_Incomplete_Class` and read as
  a miss — a poisoned replay cannot enter scoring.
- Warm semantics: `IndexStore`'s header (`parser_version`, `config_key`,
  `file_hash`) makes a miss cheap and binds the plugin roster into
  tooling/config keys; `ClusterCache::ID_SHAPE` pins the id species a
  replayed cache may carry. Cache-key-bound knobs are the CLI.md config
  table's business — the plugin-relevant fact is that plugins can never
  silently mix two cache worlds.

**The relocation note's true venue (correcting once-211's text).** The
finding text cites "the once-029 semantics relocation". In THIS rerun's
findings ledger — a working record that never ships with the tree —
once-029 is the SUPPLY-01 composer-lock finding, a cross-reference error
baked into the plan section and admitted there (once-S99 acceptance 1).
Re-derivation:

- The finding that actually minted the persistence semantics-relocation
  note is **php-dup-finder-once-023** — `BlockAstLoader::relocationDegrades()`
  skip notes (what a cache reload does when a block's lines moved):
  collected-but-unconsumed, fixed in the exec era by step **once-S07**
  (commit `daa8f48`, 2026-12-04), which wired them onto the
  `summary.scan_notes` carrier; the same seam then carried the plugin
  throw notes of once-140/once-S69 ("the seam once-023 built for
  relocations" is how once-140's fix names it).
- The PLUGIN invocation relocation (§2 Epoch 2) is a different, earlier
  event: first-run commit `ee25b84`, whose docblock cites
  "php-dup-finder-once-029" in the FIRST-RUN finding numbering. That
  docblock (in `src/Normalization/`) still spells the old number — both
  files are outside this step's locks; this §5 is the erratum's permanent
  record, and `src/Persistence/IndexStore.php` points back at it from its
  own cache-semantics docblock.
