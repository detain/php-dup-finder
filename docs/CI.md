# CI integration

phpdup ships first-class drop-in templates for the major CI platforms. Each
emits machine-readable artifacts that the platform's existing surfaces can
consume, so you don't have to roll your own report parsing.

| Platform        | Surface                                           | Artifact                  |
|-----------------|---------------------------------------------------|---------------------------|
| GitHub Actions  | Code Scanning (Security tab)                      | SARIF 2.1.0               |
| GitLab CI       | Vulnerability Report (MR Security tab)            | GitLab SAST v15           |
| Jenkins         | Warnings NG                                       | Checkstyle XML            |
| CircleCI        | Native test summaries (via Checkstyle conversion) | Checkstyle XML            |
| Travis CI       | Build log + downloadable artifacts                | JSON / HTML               |
| Anywhere        | Time-series dashboards (Prom / BigQuery / etc.)   | Prometheus / JSONL        |

> 🤖 **Native PR/MR comment threading** is **NOT** in scope. SARIF / SAST
> already surface findings inline on the platform's own UI, and a threading
> bot would add auth-token / rate-limit baggage for no new signal.

## Getting the tool: the materialize step

The integrations on this page run **inside your repository**, and your
repository does not contain phpdup. The first editions of these templates
pretended otherwise: they ran `composer install` in your project (installing
*your* dependencies) and then executed a non-existent `bin/phpdup` — the
integration could not run anywhere but in phpdup's own checkout
(php-dup-finder-once-017, fixed by once-S14). Every template here now
**materializes the tool into a scratch dir** before executing it, and fails
loudly when materialization breaks (a missing tool is a hard error, never a
silent skip). The canonical sequence, identical in the GitHub composite
action and the GitLab template:

```bash
TOOL_HOME="${TMPDIR:-/tmp}/phpdup-tool"           # $RUNNER_TEMP on Actions
rm -rf "$TOOL_HOME" && mkdir -p "$TOOL_HOME"
for ref in "refs/tags/$PHPDUP_VERSION" "refs/heads/$PHPDUP_VERSION" "$PHPDUP_VERSION"; do
  curl -fsSL --retry 3 -o "$TOOL_HOME/tool.zip" \
    "https://codeload.github.com/detain/php-dup-finder/legacy.zip/${ref}" && break
done
unzip -q "$TOOL_HOME/tool.zip" -d "$TOOL_HOME/src"
SRC=$(find "$TOOL_HOME/src" -mindepth 1 -maxdepth 1 -type d | head -n1)
composer install --no-dev --no-scripts --no-interaction --no-progress \
  --prefer-dist --working-dir "$SRC"
PHPDUP_BIN="$SRC/bin/phpdup"
php "$PHPDUP_BIN" --version                        # smoke; failure aborts the job
```

Reproducibility note (E-79): the GitHub zip/tar dist ships **composer.lock-free
by design** — `.gitattributes` `export-ignore`s the lock (since 3d212f5), so the
`composer install` above fresh-solves against `composer.json`, exactly as
packagist consumers do. The lock-bearing artifact is the PHAR, and
`composer validate --check-lock` runs in-clone (where the tracked lock exists).

Why a **source zip** and not the other delivery channels, per the verified
cold-shell probes of 2026-12-05 (the install procedure itself is
single-homed in [README.md](../README.md#install) — this section carries the
CI-side consequences only):

- **Packagist / `composer require`** is not a supported integration route:
  the published `v1.0.0` metadata requires the `sugarcraft/*` deps at plain
  `dev-master`, and at the repo tip they are pinned `dev-master#<sha>` — dev
  versions do not resolve transitively into a stable-minimum runner project
  (measured 2026-12-05: resolution fails before install). (The zip route
  sidesteps this — inside the extracted tree those pins *are* root
  requirements, which is why `composer install --no-dev` there resolves.)
- **The `phpdup.phar` release asset** now exists: attached to `v1.0.0` on
  2026-12-05 (owner ruling) and re-attached the same day at the fix1 tip
  (`afc3f44`) — the first attachment carried a default-cache stat defect
  under the phar (once-S189 C1) that reddened every finding run; fixed at
  the Config-materialization boundary — together with its
  `phpdup.phar.sha256` sidecar (GNU coreutils two-space format, once-S12),
  so the composite's `tool: phar` mode verifies the sidecar on a real
  download today and runs the artifact via `php`, not exec. The tag-bound
  signed manifest + signature remain workflow-only attachments until the
  next `v*` tag ships through the release workflow. Naming wrinkle created
  by the attach: under the *same* release name, the phar asset is the
  December tip build while the git tag still marks the May-era `39b04ec`
  tree — the asset is runnable, the tag's source archive is not.
- **Do not pin `v1.0.0` as a source-route `version` ref**: that tag predates
  the once-S11 pin migration, and its code references the renamed
  `SugarCraft\*` packages — it installs but fatals at report time
  (`Class "SugarCraft\Kit\Theme" not found`, observed from the Packagist dist
  at once-S14). A full commit SHA at or after that migration is the runnable
  ref today: since once-S103 the composite's `version` input is REQUIRED with
  no default, and a moving branch ref passed deliberately only prints a
  warning (SUPPLY-05 — consumers no longer track `master` by accident).

Extension truth (once-S10): `hash` is core, `mbstring` is required, `gmp` is
an optional accelerator (byte-table fallback when absent) — CI images install
all three anyway because that is what this repo's own green matrix runs.

## GitHub Actions

### Repository CI

`.github/workflows/ci.yml` tests PHP **8.3, 8.4 and 8.5** on
`ubuntu-latest`, with the 8.3 leg carrying coverage, plus a static-analysis
job (PHPStan + Psalm) on 8.3. The 8.1/8.2 legs were dropped: every required
`sugarcraft/*` package (and phpdup itself) declares `"php": "^8.3"`, so
`composer install` cannot resolve below 8.3 — those legs could never pass.
The 8.5 leg needs a dev-resolvable toolchain: Psalm is pinned `6.20.9`, whose
`require.php` includes `~8.5.0` (the previous `6.0.0` pin capped at `~8.4.0`
and blocked the whole 8.5 install), and PHPStan's `^2.1` resolves to ≥ 2.1.32,
the first release with full PHP 8.5 support. Golden snapshots regenerate with
`serialize_precision=-1` pinned in `phpunit.xml` and whole-number score fields
emitted as JSON ints (`Num::json`), so snapshot bytes are box- and
version-independent; finding ids hash member paths relative to the configured
scan roots, so the same cluster mints the same id on any machine.

The Psalm leg is green at current master: zero baseline — fix, don't suppress.
The repo carries no baseline file and `psalm.xml` admits none, so every
reported finding is real and must be resolved in code. `vendor/bin/psalm
--no-cache` exits 0 against HEAD (re-verified for this document; 98.68% type
inference). Failure tolerance: no test leg swallows failures — the matrix
runs `fail-fast: false` (a red leg does not cancel its siblings but still
fails the workflow), and the tolerated non-green sites are exactly three.
Two are infrastructure `continue-on-error` steps: the Codecov upload in
ci.yml and the SARIF upload inside the consumer composite action
(`.github/actions/phpdup/action.yml`). The third is the `windows-smoke`
leg, which carries `continue-on-error` at JOB level by design — its own
header states the premise "NON-BLOCKING IS THE ACCEPTANCE CORE"
(once-S74): it is the first CI execution proof for the maintained
Windows/macOS surface, it runs on a cost-multiplier `windows-latest`
runner under a 15-minute ceiling, and a red leg there reports
completed-with-warnings so the workflow green bar stays ungated by
Windows; no job declares a `needs:` on anything in the file (zero
needs-keys), so it cannot cascade either. Triage consequence (once-044):
a green workflow conclusion can still hide a red windows-smoke — read
the job, not only the bar.

The workflow also carries a `docs-links` leg (once-S13): a fail-loud
anchor census that resolves every local link in `README.md` against the
docs tree — the target file must exist and any `#fragment` must match a
GitHub-style slug of a real heading outside fenced code. A docs edit
that breaks an href turns this leg red before merge.

### Spelling register (once-S130c)

The `spelling-register` job enforces the ONE-register law of the
2026-12-03 owner ruling (arm b): message text and prose are American
English — the sweeps landed as once-S130a (src/tests strings,
`423be9d` + fix1 `0863066`) and once-S130b (docs corpus, `6c18abd`).
This leg is the enforcement half (once-052): a step runs
`npx --yes cspell@8.19.4 lint --no-progress -c .cspell.json src tests
docs README.md CONTRIBUTING.md AGENTS.md CLAUDE.md CALIBER_LEARNINGS.md
.claude/skills .opencode/skills bench` on `ubuntu-latest` with
`setup-node@v7` (Node 24); no npm dependency is vendored into the repo
and the repo ships no `package.json`. The target set was widened by the
postclose-ci rider once the mirror guides were swept AmE and their
survivor rosters landed (postclose-docs, `f3038fd`). The step needs the
network plus a writable npx cache: CI runners are ephemeral so every run
regenerates it — like the jscpd comparator's per-run fetch — and on a
shared host `~/.npm` is regenerable scratch (this box reclaimed it
during the 2026-12-08 ENOSPC event; a re-run simply re-downloads). The
step is blocking: any finding exits 1 with the offending `file:line`
and the AmE fix suggestion.

**Config name.** The words list lives at `.cspell.json` (repo root) —
the name is kept because it is cspell's own default discovery name:
an editor integration or a bare `npx cspell` run picks the project
rules up with no path argument.

**Shape of the gate (verified against cspell 8.19.4, not assumed).**
The forbidden register is `flagWords` — v8 has no `blockWords` key —
and the schema-and-lab-verified precedence is
`ignoreWords` > `flagWords` > `words` > dictionaries. `flagWords`
matches case-insensitively (a planted `Analyse` fails like `analyse`).
Two mechanisms keep the leg a register check rather than a general
spell check: an `includeRegExpList` firewall restricts checking to
regions containing a blocked stem (`behaviou|analys|initialis|
normalis|canonicalis|colou|honou`, case-insensitive), so project
vocabulary outside those regions is never reported; and every entry
carries its AmE suggestion in `flagWords` format (`word:suggestion`),
which is what prints in the CI log. The blocked roster is the DW-12 §B
family set the sweeps adjudicated: **analyse, behaviour, initialise,
normalise, canonicalise, colour, honour** plus inflections
(-ised/-ises/-ising/-isation/-isations, -our/-ours, the re-/un-
compounds, `analyses`-the-verb excepted — see below). Out-of-DW-12
BrE families the S130a/b reports flagged but the ruling does not
(`recognise`, `organisation`, `defence`, `prioritise`, `summarise`)
are deliberately NOT blocked: they are on disk today (held by the
ruling's wording) and would break the tip tree if listed.

**Admitted vocabulary (owner ruling 14b, global).** The shipped
scorer/tier spelling `behavioural` — MatchTier's backed value, the
TIER_BEHAVIOURAL wire literal, the `Config.php:710` refusal roster,
the `config-schema` enum, and every docs quoting them — plus the
substantive plural `behaviourals` stay allowed everywhere: they are
vocabulary, not register errors. The noun plural `analyses` (of
`analysis`) is AmE-neutral and admitted through the dictionary
channel instead — a `words` entry rather than `ignoreWords`; same
outcome, different door — S130b R2
named it as the gate's noun/verb false-positive class, so it is
never blocked despite containing the `analys` stem.

**Per-file admissions (overrides).** Three adjudicated survivors are
admitted only where they actually live, so a plant elsewhere still
fails: `CONTRIBUTING.md` quotes phpstan's own subcommand literal
`phpstan analyse`; `docs/glossary.md:42` quotes the section NAME
`Watch-behaviour` from untracked review material; and this file
quotes the blocked words themselves — a register rule has to be able
to name what it blocks. Two further entries carry the per-directory
src/tests rosters described below, and a per-file admission keeps the
post-sweep `docs/PLUGINS.md:86` drift row green. The widening wave
(`f3038fd`) added sixteen filename-anchored entries for the newly
gated guides: fifteen admit only `analyse` — the phpstan subcommand
NAME (external API; rewriting it would teach agents a broken command)
at AGENTS.md/CLAUDE.md:26 and thirteen SKILL.md sites, the
`analyse-with-phpstan` skill-ID file among them — and the sixteenth
(`phpstan-developer`) admits one further `analyse`-family form — the
Analyzer-class token as PHPStan itself spells it in the scope
namespaces that skill teaches. A 2026-12-26 rider added the twenty-
third: the tracked self-scan artifact `bench/results/self-scan-b6dd9010.json`
is FROZEN EVIDENCE of a run at commit `b6dd9010` (owner ruling E-92/
RIDER-1, funded 2026-12-26), so its embedded scanned-source quotes —
exactly `behaviour` ×3 and `analyse` ×3 (inside `analyseSql` camelCase
identifiers), data captured verbatim from src at that tip — ride a
per-file admission naming those two forms instead of a regeneration
of immutable evidence; the same per-form discipline applies (a
planted `analysed` or `honour` inside that exact path still fails,
and any future artifact under a different name is fully gated —
re-proven at tip: exactly the planted findings, rc=1). Twenty-three
override entries total
(`json.load` census at tip), each limited to the forms its own file
was census-proven to contain: admissions are per-form, not per-stem —
a roster carrying `analyse` does NOT absorb a planted `analysed`
(re-proven: exactly one named finding, rc=1).

**Main-tree scratch belt (`ignorePaths`).** The root config excludes
`**/node_modules/**` and `**/bench/tools/**`. Why this is noise-control
and not a gate hole, measured on this repo's own dirty working tree:
the widened gate checked 2,228 files and found 34 issues in 14 files —
every finding under the gitignored `bench/tools/node_modules/` vendor
scratch (commander/jscpd/@babel READMEs), zero anywhere else — while a
clean CI checkout never carries those paths at all. A
`git ls-files` census confirms no TRACKED file matches either belt
pattern (the 22 tracked bench/ files live outside bench/tools/), and
the tip's post-belt run on the dirty tree is rc=0 at 996 files
checked. Teeth survive the belt in both directions: seven-family
plants at AGENTS.md, `.claude/skills/` and `bench/` (the tracked
bench scope) each still redden the run with named findings, while
violations planted inside `bench/tools/**` are skipped by design —
that tree is the jscpd comparator's installed vendor scratch, not
repo prose.

**src/ + tests/: the held comment corpus, with drift teeth.** S130a
R1/R2 ruled the comment/docblock register UNruled (arm-b governs
"string sites"), so src/tests hold ~340 + ~250 adjudicated BrE word
hits in comments, docblocks and identifiers. They are admitted by
per-directory `ignoreWords` rosters listing exactly each
directory's own surviving forms — currently 33 in src, 28 in tests —
derived by a per-directory word-exact findings census (fix1 trimmed
the original rosters, which were the cross-directory union: 6
src-side and 10 tests-side forms lived only in the other tree and
were quietly admitting drift). The roster is teeth-aware: a NEW
off-register form in src/tests — anything not on THAT directory's
survivor list — fails the leg and forces an explicit survivor-table
update, so the held corpus cannot silently grow (`honourable` and
`renormalising` fail in both dirs; `analysed` fails in
src but passes in tests, its real home).

**One disclosure — post-sweep drift:** `docs/PLUGINS.md:86` carries
`renormalising` in a changelog row added after the S130b sweep
(exec-era once-S69); S130b's `\b`-anchored census missed embedded
`ren-` compounds. It is admitted per-file to keep the tip tree green
and is report-rowed for a follow-up one-word sweep (the word should
read `renormalizing`; then the override retires).

**A second disclosure — resolved into coverage.** The root guides
`AGENTS.md`, its Caliber twin `CLAUDE.md` and `CALIBER_LEARNINGS.md`,
the mirror skill trees and `bench/*` prose once carried live
off-register text (`behaviourally`, `honoured`, `canonicalis*`,
`normalis*`) outside the leg's target set — the scope-not-silence note
of once-S130c. The postclose wave closed it: postclose-docs swept the
live prose to AmE and banked every genuine survivor as the per-file
rosters above (`f3038fd`), and this leg now gates
`AGENTS.md CLAUDE.md CALIBER_LEARNINGS.md .claude/skills
.opencode/skills bench` as a matter of course. The honest residue,
stated rather than hidden: `bin/golden-compare.php`/
`bin/golden-normalize.php` and the two ci.yml header-quote sites stay
OUTSIDE the target set — admitting them is a future widening with its
own survivor census, not a silent pass.

**Non-vacuity proofs (local, cspell 8.19.4 / Node 24.22.3).** At the
tip checkout the pre-widening args check 894 files with
`Issues found: 0`, exit 0, and the widened set checks 945 files clean
in a fresh clone (postclose-ci-rider re-proved both on 2026-12-08;
the dirty main tree post-belt runs rc=0 at 996). In a clean clone
with a planted scratch `docs/GATE-DEMAND.md`: 12 Forbidden-word
findings across all seven families, exit 1 — and the same run left
the planted exception control (`behavioural`, `behaviourals`,
`analyses`) and every docs quoting `--scorer=behavioural` green.

The `text-tier-bench` job (JLEG, item 7.1 interim comparator) gates the
native text tier's keyed recall on `bench/corpora/text-twins`:
`php bench/corpora.php --text-twins-only` materializes the deterministic
planter output under the `[text-twins]` pins (host-scoped `[reports]`
and host-repo verifiers are exempt under that flag, which keeps the
exact CI command green on dev boxes too);
`php bench/text-tier-acceptance.php` must report every keyed family
CAUGHT with zero false-positive clusters — any miss or negative-control
hit exits 1 and reddens the job. The jscpd columns it also prints are
informational deltas only (what the per-format competitor catches, what
it is blind to). The comparator is the self-contained jscpd 5.x Rust
release binary pinned by version + per-arch SHA256 in
`bench/corpus-pins.txt` `[jscpd-rust]`; the CI step resolves the asset
for the runner arch behind a graceful skip — if the download is
unreachable the step prints a `::notice::` and the leg still gates
native-only. A COMPLETE download whose digest does not match the pin is
the opposite posture: hard red, unverified bytes are never executed.
Knobs: `--jscpd=PATH` / `$JSCPD_BIN` force a binary, `--no-jscpd`
skips the comparator deterministically, `--corpus=DIR` points the gate
at an alternative planted root, `--out=FILE` writes the machine-readable
evidence JSON (the job uploads it as `text-tier-acceptance-evidence`).
The same gate is belted hermetically inside the Integration suite by
`tests/Integration/TextTierBenchAcceptanceTest.php`.

On a fresh checkout the bench corpora are NOT part of the commit tree, so
the Unit suite's corpus witness is vacuous until materialized: run
`php bench/corpora.php --synthetic-only` (deterministic planter, no
network) to plant `bench/corpora/synthetic-fuzz` before reading a local
`vendor/bin/phpunit` result as a real pass — corpus-dependent tests
self-skip while the bodies are absent, and skipped is not witnessed.

The `audit` job is the repo's dependency-advisory floor (once-S11,
dev-tier posture added by once-S104 / once-217). Three legs, one posture
per tier:

- **Install** takes the FULL graph (`composer install`, dev tier included)
  from a FRESH solve: the leg deletes the tracked `composer.lock` and runs
  `composer update --no-install` before installing, so the job doubles as
  standing proof that the `dev-master#<sha>` sugarcraft pins resolve cleanly.
  (S127-m2: once-S127 made the lock a committed file, so without this the leg
  would replay the locked graph and quietly retire the canary; with it, an
  upstream ref that dangles or moves can redden this job on its own — the
  canary working as designed, while the merge-gate jobs stay deterministic on
  the tracked lock.) Composer ≥ 2.9 refuses
  to *install* packages that carry published advisories; that resolver-level
  block is neutralized for this step (`composer config --global
  policy.advisories.block false`) because which advisories block the build is
  the decision of the explicit gate below — a dev-tool advisory must never
  redden the job inside `install`, before the visibility leg can even run.
- **Production tier is fail-closed**: `composer audit --no-dev` — any
  advisory on what a user actually installs reddens the job. The only
  sanctioned suppression is a dated justification entry in `composer.json`
  `config.audit.ignore` (empty today), never a per-run `--ignore` flag.
- **Dev tier + VCS graph is visibility, non-blocking**: the old shape
  (install `--no-dev` + audit `--no-dev`) discarded the dev toolchain
  entirely — a root-cause advisory in the phpunit/phpstan/psalm set could
  never surface (SUPPLY-06's class). Now a full-graph
  `composer audit --format=json` is diffed against the production set and
  every dev-only advisory is annotated as a `::warning::` — never red, never
  invisible. The sugarcraft/* packages resolve from VCS repos, which the
  PHP security advisories DB does not index, so for that graph the de facto
  advisory rule is printed instead: every package's resolved source ref
  against the root pin, with warnings for unpinned transitives (blind spots)
  and for any pin mismatch. Tracking `composer.lock` (once-S127, owner
  ruling #7b) turns those blind spots into diffable facts; until then every
  run surfaces them.

The job fires on every push/PR **and** on the weekly cron declared in
`on:` (ci.yml), so a newly published advisory is caught even on a quiet
repo.

**Reproducibility posture, stated honestly (once-S105, SUPPLY-07's class).**
Every direct `sugarcraft/*` dep is pinned `dev-master#<sha>` in the root
manifest (the pin census — direct pins, registered VCS repos and the lock's
resolved sugarcraft set — is derived and pinned by
`tests/Unit/Build/PinCensusBeltTest.php`, E-80), and the audit census above
prints every resolved source ref against those pins — so a resolve that
*ignores a root pin* turns visible.
The lock is tracked now (once-S127, owner ruling #7b); while it
stayed gitignored no CI leg could prove an *installed tree* matches a
chart record, because no committed lock existed to compare against
— and a dev host's `vendor/` can still legitimately disagree with any
lock it was not produced from. That drift is live on this repo's own box: the on-disk
Nov-27 lock records `sugarcraft/sugar-charts` at `56b0c395` as requiring
cellbuffer/core/style (dashboard only in `suggest`), while the installed
`vendor/sugarcraft/sugar-charts/composer.json` at that same ref additionally
requires `sugarcraft/sugar-dashboard` — two artifacts naming one reference, a
manifest apart, so the local tree and that lock are not children of the same
resolve. CI is structurally unaffected (every leg resolves fresh on its own
runner), but local verification — the designated battery, golden comparisons —
then runs against a dep set no other host can reconstruct: re-run
`composer install` from the lock before reading a local verdict as comparable
to CI's. The tracked-lock ruling has landed (once-S127, owner ruling #7b):
the lock is now a committed, diffable fact, every CI install leg runs
`composer install` from it, and the verify leg added with the landing —
`composer validate --check-lock` in the test job, ahead of the install —
fails the build the moment the tracked lock no longer matches
`composer.json`. The prove step this paragraph documented as owed, not as
existing, now exists.

### Consumer composite action

A maintained composite action lives at `.github/actions/phpdup/action.yml` in
this repo. From your workflow (as of once-S103 both refs below are *yours* to
pin — the `uses:` ref and the `version:` input each name the same kind of
immutable choice: a released tag once the release workflow publishes one,
otherwise a full 40-char commit SHA; no `master` defaults any more, SUPPLY-05):

```yaml
- name: phpdup
  uses: detain/php-dup-finder/.github/actions/phpdup@<full-commit-sha>   # tag once released — never @master
  with:
    paths: 'src lib'
    version: <full-commit-sha>   # REQUIRED since once-S103 (no 'master' default; branch refs warn)
    min-impact: 20
    fail-on-impact: 100      # fail (exit 3) if any cluster's impact ≥ 100
    upload-sarif: true       # default; surfaces findings in the Security tab
```

The action:

- Pins PHP via `shivammathur/setup-php` (default 8.3 — phpdup requires
  `^8.3`; configurable) with `hash, mbstring, gmp`.
- **Materializes phpdup before executing it** (see the section above):
  `version` is **required** (once-S103 — no floating default; released tag or
  full commit SHA, branch refs print a warning), `tool: zip` (default) fetches
  the source zip of the `version` ref and runs
  `composer install --no-dev` inside it, in `$RUNNER_TEMP`; `tool: phar`
  fetches the release's `phpdup.phar` asset, verifies the attached
  `phpdup.phar.sha256` sidecar (present since the 2026-12-05 attach on
  `v1.0.0`), and runs `php phpdup.phar`. Your own `composer.json` /
  vendor dir is never involved, and your tree is never mutated. The materialize
  step echoes the `tool-ref` output so the ref your reports were built from is
  recorded per run.
- Caches Composer downloads keyed on the **tool** install
  (`phpdup-composer-${PHP}-${tool}-${version}`) and the phpdup AST/index dir
  (`phpdup-cache-${OS}-…`) so successive runs reuse parsed ASTs.
- Generates **all** report formats: JSON, SARIF, HTML, Checkstyle, CSV,
  Prometheus, timeseries-JSONL — each is uploaded as a workflow artifact.
- Runs the tool under `set -euo pipefail` and **propagates phpdup's original
  exit code** into the job (see the table below), with a `::error::` line
  naming what the code means. The analyze pipeline sits in an if-condition
  head so the mapping still executes under the runner's implicit errexit
  (`bash --noprofile --norc -eo pipefail`).
- Optionally uploads SARIF to GitHub Code Scanning so findings appear under
  *Security → Code scanning alerts*.
- Optionally gates on impact: `fail-on-impact: N` fails the step with
  **exit 3** when any cluster's impact ≥ N — the per-cluster maximum. This is
  the ONE canonical `--fail-on-impact` formula, identical on both surfaces:
  the CLI's own `--fail-on-impact N` gate (available through the tool's
  standard flags in the GitLab/Jenkins/… snippets) uses the same per-cluster
  maximum with `>=`, not a total (the two once disagreed — unified at
  once-S15; the action re-checks the JSON report in its own step only so
  pinned tool refs without the native CLI flag still act as gates). A missing
  JSON report while gating is ON is an error, not a pass; the old silent
  `exit 0` when `jq` was unavailable is gone — the gate and the
  `clusters` output parse the JSON with PHP itself, so no external `jq` is
  required anywhere in the action anymore.

### Outputs

| Output     | Meaning                                    |
|------------|--------------------------------------------|
| `json`     | Path to JSON report                        |
| `sarif`    | Path to SARIF report                       |
| `html`     | Path to HTML report directory              |
| `clusters` | Cluster count from the run (no `jq` needed) |

## Exit-code mapping (all platforms)

The meanings of every code are defined exactly once, in the
single source-of-truth table at
[docs/CLI.md § Exit codes](CLI.md#exit-codes) — that block is not
restated here. What this section maps is only how each CI-reachable
code surfaces in a job (the contract was verified live against the
materialized tool at once-S14: unknown option → 1, malformed config →
2, `--fail-on-impact` over budget → 3, clean run with findings → 0):

| Code | GitHub action             | GitLab job              |
|------|---------------------------|-------------------------|
| `0`  | continues to artifacts    | job passes              |
| `1`  | step fails with `::error` | job fails               |
| `2`  | step fails with `::error` | job fails               |
| `3`  | step fails with `::error` | job fails               |
| `4`  | step fails with `::error` | job fails               |

A scan that merely *finds* clones exits 0 — gate on the report, or set a
gate flag, exactly as documented for the CLI.

## GitLab CI

Drop-in pipeline snippet at `.gitlab/phpdup-ci.yml`. From your project's
`.gitlab-ci.yml`:

```yaml
include:
  # once-S103 / SUPPLY-05: pin this include ref to a full commit SHA (released
  # tag once one exists) — @master here would float the whole recipe.
  - remote: https://raw.githubusercontent.com/detain/php-dup-finder/<full-commit-sha>/.gitlab/phpdup-ci.yml

variables:
  PHPDUP_PATHS: "src lib"
  PHPDUP_MIN_IMPACT: "20"
  PHPDUP_VERSION: "<full-commit-sha>"   # override the template default (see below)
```

- **Materializes the tool into scratch** (`/tmp/phpdup-tool`) from the
  `PHPDUP_VERSION` ref's source zip and runs `composer install --no-dev`
  there, then smoke-tests it; any failure aborts the job. Your checkout is
  only scanned.
- The `php:8.3-cli` base image already ships `mbstring` but **not** `gmp`
  (and its trixie edition has no libgmp headers, so the snippet apt-installs
  `libgmp-dev` before `docker-php-ext-install` — verified in a container at
  once-S14). The extension step installs whatever of `mbstring gmp` the
  chosen image lacks, and hard-errors if a non-official image has neither
  `mbstring` nor `docker-php-ext-install`.
- Variables: `PHPDUP_PATHS`, `PHPDUP_MIN_IMPACT`, `PHPDUP_WORKERS`,
  `PHPDUP_PHP_IMAGE`, `PHPDUP_VERSION` (materialized ref — the template still
  defaults it to `master`, so **set it to a full commit SHA** in your
  `variables:`; flipping the template default itself rides the release-wave
  ordering, same once-S103 rationale, SUPPLY-05),
  `PHPDUP_FAIL_ON_IMPACT` (native CLI gate — canonical per-cluster maximum,
  trip at ≥ N, default `0` = off; a
  trip exits 3 and fails the job). Runners behind GitHub's anonymous API
  ceilings: set `COMPOSER_AUTH` (masked CI variable — the JSON auth
  document Composer reads, e.g. `{"github-oauth":{"github.com":"<token>"}}`;
  the `github-oauth` entry is Composer's documented lift for GitHub's
  IP-based API ceilings), pin `PHPDUP_VERSION`, and add a composer
  `cache:` to the job; the dependency pins are `dev-master#<sha>`-exact,
  so cached resolutions never drift. Composer has no `GITHUB_AUTH_TOKEN`
  handling (once-055, verified against Composer's 03-cli environment
  documentation and the 2.10 source): the composite's materialize step
  exports its workflow token under that inert name today, so it lifts no
  ceiling; the action-side flip to `COMPOSER_AUTH` rides a follow-up row.
- Emits the GitLab SAST v15 report at `gl-sast-report.json` (registered under
  `artifacts:reports:sast` **and** kept in `paths:`) so findings appear in
  the **MR Security tab → Vulnerability Report**.
- Publishes an HTML report under `public/phpdup/` — combine with the
  `pages` job to expose it as a browseable per-cluster site.
- Triggers on MRs and on the default branch by default; tweak `rules:`
  to fit your team's policy.

No MR comment threading — the SAST surface covers the same use case
without the auth-token / rate-limit baggage.

## Jenkins

The Warnings NG plugin reads phpdup's Checkstyle output. Materialize first
(each `sh` step runs in a fresh shell; to share a variable, use one `sh`
block — export the path once inside it):

```groovy
stage('phpdup') {
  steps {
    sh '''
      TOOL=/tmp/phpdup-tool
      rm -rf "$TOOL" && mkdir -p "$TOOL"
      # once-S103/SUPPLY-05: fetch an immutable commit — replace <full-commit-sha>
      # with the SHA you pin (or a released tag once assets exist); never refs/heads/master.
      curl -fsSL -o "$TOOL/tool.zip" https://codeload.github.com/detain/php-dup-finder/legacy.zip/<full-commit-sha>
      unzip -q "$TOOL/tool.zip" -d "$TOOL/src"
      SRC=$(find "$TOOL/src" -mindepth 1 -maxdepth 1 -type d | head -n1)
      composer install --no-dev --no-scripts --no-interaction --working-dir "$SRC"
      php "$SRC/bin/phpdup" analyze src \
        --min-impact 20 \
        --json out/phpdup.json \
        --checkstyle out/phpdup-checkstyle.xml
    '''
  }
  post {
    always {
      recordIssues(
        tools: [checkStyle(pattern: 'out/phpdup-checkstyle.xml')],
        qualityGates: [[threshold: 1, type: 'TOTAL', criticality: 'UNSTABLE']],
      )
      archiveArtifacts artifacts: 'out/phpdup.json'
    }
  }
}
```

## CircleCI

```yaml
version: 2.1

jobs:
  phpdup:
    docker: [{ image: cimg/php:8.3 }]
    steps:
      - checkout
      - run: |
          TOOL=/tmp/phpdup-tool
          rm -rf "$TOOL" && mkdir -p "$TOOL"
          # once-S103/SUPPLY-05: pin an immutable commit SHA (or released tag),
          # never refs/heads/master — see the Jenkins note.
          curl -fsSL -o "$TOOL/tool.zip" https://codeload.github.com/detain/php-dup-finder/legacy.zip/<full-commit-sha>
          unzip -q "$TOOL/tool.zip" -d "$TOOL/src"
          SRC=$(find "$TOOL/src" -mindepth 1 -maxdepth 1 -type d | head -n1)
          composer install --no-dev --no-scripts --no-interaction --working-dir "$SRC"
          mkdir -p reports
          php "$SRC/bin/phpdup" analyze src \
            --min-impact 20 \
            --json reports/phpdup.json \
            --checkstyle reports/phpdup-checkstyle.xml
      - store_artifacts: { path: reports }
      - store_test_results: { path: reports }
```

(`cimg/php` images carry `mbstring`; add `sudo apt-get install -y libgmp-dev`
+ pecl-style setup only if you want the `gmp` accelerator.)

## Travis CI

```yaml
language: php
php: '8.3'
install:
  # once-S103/SUPPLY-05: pin an immutable commit SHA (or released tag),
  # never refs/heads/master — see the Jenkins note.
  - curl -fsSL -o /tmp/phpdup.zip https://codeload.github.com/detain/php-dup-finder/legacy.zip/<full-commit-sha>
  - mkdir -p /tmp/phpdup-src && unzip -q /tmp/phpdup.zip -d /tmp/phpdup-src
  - SRC=$(find /tmp/phpdup-src -mindepth 1 -maxdepth 1 -type d | head -n1)
  - composer install --no-dev --no-scripts --no-interaction --working-dir "$SRC"
script:
  - php "$SRC/bin/phpdup" analyze src
      --min-impact 20
      --json dupes.json
      --html phpdup-report
after_success:
  - tar czf phpdup-artifacts.tgz dupes.json phpdup-report/
deploy:
  provider: releases
  file: phpdup-artifacts.tgz
  on: { tags: true }
```

## Local dry-run plan (manual check rows)

Both workflow templates are plain shells; the plan below mirrors every step on
one machine (it is what once-S14 executed before landing; adapt paths).

1. **Composite action mirror** — with `RUNNER_TEMP` pointing at a scratch
   dir, run the canonical materialize block from *Getting the tool*, then the
   exact analyze line the action assembles:

   ```bash
   php "$PHPDUP_BIN" analyze src --min-impact 20 --workers 0 \
     --json phpdup-report.json --sarif phpdup-report.sarif --html phpdup-report \
     --checkstyle phpdup-checkstyle.xml --csv phpdup-report.csv \
     --prometheus phpdup-metrics.prom --timeseries phpdup-history.jsonl --plain
   ```

   Expect exit 0 on a clean/finding scan, the seven report files present, and
   `php -r '$j=json_decode(file_get_contents("phpdup-report.json"),true); echo $j["summary"]["clusters"];'`
   to print the count the action exposes as its `clusters` output.
2. **Gate legs** — `--fail-on-impact 1` against any corpus with clones must
   exit 3; the action's `fail-on-impact` input enforces the same canonical
   per-cluster-maximum formula, exits 3 on a max-impact hit and exits 1 when
   gating is ON and the JSON report is missing or unparseable.
3. **GitLab mirror** — drive the template's `before_script` + `script` strings
   verbatim inside the default image against a fixture project:

   ```bash
   python3 - "$repo" <<'PY'
   import sys, yaml
   d = yaml.safe_load(open(f"{sys.argv[1]}/.gitlab/phpdup-ci.yml"))
   open("/tmp/step.sh", "w").write("set -e\n" + "\n".join(d["phpdup"]["before_script"] + d["phpdup"]["script"]))
   PY
   docker run --rm -v "$PWD":/e2e -e PHPDUP_PATHS=src -e PHPDUP_MIN_IMPACT=20 \
     -e PHPDUP_WORKERS=0 -e PHPDUP_VERSION=master -e PHPDUP_FAIL_ON_IMPACT=0 \
     php:8.3-cli bash -c 'cd /e2e/project && bash /e2e/step.sh'
   ```

   Expect: apt + ext step green, tool materialized + `--version` smoke, the
   analyze run green, `gl-sast-report.json` (and the other artifact paths)
   present afterwards.
4. **YAML parse gate** — `python3 -c 'import yaml; yaml.safe_load(open(".github/actions/phpdup/action.yml"))'`
   and the same for `.gitlab/phpdup-ci.yml` must exit 0; both files are
   additionally parse-checked by any consumer that `include:`s or `uses:`
   them (this repo ships no such consumer — there is no root `.gitlab-ci.yml`
   and no workflow runs the composite — so the manual gate above is the only
   one that executes here).

## Time-series dashboards

The `--prometheus` and `--timeseries` reporters target two different
ingest paths:

- **Prometheus** — push the `*.prom` file to a pushgateway in CI, scrape
  it via your existing Prometheus + Grafana stack. Useful for displaying
  cluster count / total impact over time on a real-time dashboard.
- **Timeseries JSONL** — append the per-run line to a long-lived JSONL
  file (per branch / per repo) and ingest into ClickHouse, BigQuery, or
  Elasticsearch for ad-hoc analysis. Each row carries the commit SHA, a
  timestamp, and the corpus shape.
