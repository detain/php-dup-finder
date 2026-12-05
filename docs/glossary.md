# Glossary of tracker ids and internal citations

Reader-facing docs (`docs/CLI.md`, `docs/algorithms/*`) avoid internal
work-unit ids; `docs/adr/*` keep them because an ADR is the program's own
decision record. When an id does appear, it means one of the families below
and resolves here (for a doc-cited finding the meaning AS CITED in the
passage governs: numbers were minted independently by the 2026-11 wave and
the current execution wave, so one number can carry two claims). Every
listed commit was verified reachable from
`origin/master`; era labels: **exec** = landed after the current execution
wave's base, **2026-11** = the prior implementation wave (still real
history, still in the log).

## Id families

| Shape | What it is |
|---|---|
| `once-SNN`, `shell-SNN`, `engine-SNN`, `output-SNN`, `roster-SNN` (also bare `SNN`, `pre-SNN`) | Step (work-unit) ids of the review→execute program. Lane prefixes: `once` general, `shell` CLI/TUI/watch/parallel, `engine` parsing/scoring, `output` reporting, `roster` profile packs. They name the commit whose subject leads with the same id — each wave minted step numbers independently, so a re-minted number names two commits and the table resolves the one the docs cite. |
| `once-NNN`, `shell-NNN`, `engine-NNN`, `output-NNN`, `roster-NNN` (often spelled `php-dup-finder-once-NNN`) | Numbered review findings — the defect or stale-doc claim. Citations keep them as provenance; the table below maps each one in the docs. |
| `DA-NN` | Doc-audit observation tags from the first review wave. Numbering drifted between the raw reports, so the surrounding corrected text is authoritative; each cited occurrence resolves below. |
| `LEG-NN` | Legacy-survey raiser tag (ADR-0004's roadmap provenance). |
| `UP-NN` | Upstream-homesteading census items, `docs/adr/0005-upstream-homesteading.md` (roster UP-01..UP-15; adjudicated arms carry `### UP-NN` sections). |
| `[fNN]` / `fNN` | `fNN` written beside a finding id (e.g. ADR-0004's `once-191 (f191)`) is that finding's alias in the research-file citation style — not a separate id family. The research filing series itself (in `docs/old/improve_logic_info.md`) runs `f01`–`f15`. |
| `§N.N`, `item N.N` | Numbered item of `docs/old/improve_logic.md` (the plan) or section of `docs/old/improve_logic_info.md` (the research ledger), e.g. §5c shared-mining substrate, §8.4 re-run rule, item 3.4. |
| `F3` | The named winner filter in `docs/old/improve_logic_info.md` §3 ("F3 exact multiset upper-bound filter"). |
| `S1-46`, `S1-58`, `B-12` | Corpus case tags inside `docs/old/improve_logic.md` item 3.4 (symbol-duplication exemplar families). |
| "phlix-style corpora" | Bench corpora taken from the `/home/sites/phlix` trees, named in `docs/old/improve_logic_info.md`'s corpus header. |
| "the letter" (ADR-0004) | The item 8.3 proposal text in `docs/old/improve_logic.md` quoted in ADR-0004's Context. |
| `ADR-NNNN` | `docs/adr/000N-*.md`. |

## Findings cited in the reader-facing docs and ADRs

| Id | What it claimed | Resolution |
|---|---|---|
| once-010 | TUI detail pane rendered unbounded rows against the chrome budget | ADR-0005 UP-04 records its remediation dependency |
| once-017 | ADR-0001 claimed a cancelled ClusterStage still wrote partial clusters | corrected in ADR-0001 prose chase, exec `fe043cb` |
| once-019 | anti-unification docs omitted the member cap routing + `__cap` sentinel | "Member cap: routed clusters" in `docs/algorithms/anti-unification.md` |
| once-026 | `lowMemory` missing from the cluster cache key | roster in `docs/algorithms/clustering.md`, 2026-11 `0be9629` |
| once-027 | low-memory detection honesty + per-mode plugin execution | `--max-blocks-per-file` row in `docs/CLI.md`, 2026-11 `ee25b84` |
| once-028 | DUAL NUMBER. Cited at `docs/RELEASE.md`: release round-trip gate made `self:update` unshippable (two-job split). Cited at ADR-0003: Clusterer docblock's stale "mirrored byte-for-byte" promise + `--ted-weights` fork-path closure | RELEASE.md leg (current ledger's claim): exec `5eb0458` (once-S126). ADR-0003 leg (2026-11 mint): 2026-11 `93bda0f` + rider `96ed958` |
| once-031 | Cited (CLI.md precedence box): profile values merged into the CLI override dict rode the TOP tier, so `--profile` beat `--config` for every key a profile carries — the defect the precedence box names | The cited claim: 2026-11 `c4b746f` (once-S27). DUAL NUMBER: the exec wave's once-031 = verify-collect grace SIGTERMed already-completed slow workers, fixed by exec `5d78cc6` — not cited in the reader-facing docs |
| once-032 | Cited (CLI.md per-directory section): per-directory `exclude`/`exclude_reset` were admitted early but had no scan-side consumer — the keys are now applied at scan time | The cited claim: 2026-11 `3080cbb` (once-S28). DUAL NUMBER: the exec wave's once-032 = `--watch` ignored SIGINT, fixed by exec `6c62b35` (once-S13) — the Watch-behaviour section cites no id |
| once-039 | hole-row bookkeeping needed id-keyed remap | remap paragraph in `docs/algorithms/anti-unification.md`, 2026-11 `205edf0` |
| once-060 | no cache gc; indexes grew forever | `CacheGc`, clustering.md gc sentence, exec `9fb8872` |
| once-065 | Cited (ADR-0001): "256 streamed edges" mislabels the yield unit — it counts rows, not edges — the exec wave's mint, and the one docs cite | The cited claim: exec `fe043cb` (once-S121). DUAL NUMBER: the 2026-11 wave's once-065 = `/analyze` and the serve worker hard-coded `exactOnly` ("faking exact-only" posture), cured in that wave by `05a95c6` (once-S03) — cited since only in `src/Server/*` code comments, never in reader-facing docs |
| once-068 | placeholder grammar omitted the `__O` object family | Dated notes in `docs/algorithms/anti-unification.md` (2026-12-04 docs wave) |
| once-069 | degraded flag mis-described vs the descriptor sidecar | degraded paragraph + Dated notes, same wave |
| once-071 | "stream into union-find live" was wrong; rows batch at stream end | clustering.md "Scored rows batch at stream end", exec `7440443` (also DA-07 leg, ADR-0001 `fe043cb`-era) |
| once-072 | fork-gate prose named two of three arms | clustering.md three-arms section, exec `7440443` |
| once-075 | candidate-stream doc omitted forced-pair + fragment-suppression lanes | clustering.md sections after the F3 filter, exec `b406f40` |
| once-076 | the silent-inertness exploit vehicle closed by the inert-key refusal family | CLI.md inert-key admission posture; `ml_pair_url` shape validation landed under the same number, 2026-11 `11c69b4` |
| once-077 | per-directory config admission was partial | CLI.md admission paragraph ("Admission is **total**"), 2026-11 `08dd2d6` |
| once-078 | docs rendered documented-inert knobs as live | CLI.md Disposition column, exec `9bf196b` |
| once-089 | exit-code table listed one code twice with different meanings | CLI.md exit-code table re-tabled (one code, one row) |
| once-094 | internal tracker ids proliferated in user docs with no index | this glossary + the CLI.md/algorithms purge (step once-S155 — the commit that introduces this file) |
| once-099 | CLI.md stated config precedence three different ways | the single Configuration-precedence box in `docs/CLI.md`, exec `368abdb` |
| once-110 | update transport predated deadline-honest HTTP | ADR-0004 roadmap row; original 2026-11 `afafed7`, consolidated exec `cd47047` |
| once-112 | Cited (ADR-0004, "birth of Util/Http" row): the ML HTTP twins re-implemented transport the shared `Util\Http` should own — folded | The cited claim: 2026-11 `12d837b` (once-S89). DUAL NUMBER: the exec wave's once-112 = `browser_download_url` fetched without scheme/host revalidation, fixed by exec `8a74c11` (once-S44, alongside once-109) — the old row misjoined that claim to `12d837b`, whose diff touches only the ML twins and `src/Util/Http.php` |
| once-115 | Cited (ADR-0004 doctrines row; `src/Util/Http.php` docblock names it): the stream transport lacked total-transfer deadline honesty (declared-length refusal) | The cited claim: 2026-11 `9c8c525` (once-S92) + fix1 rider `2bbfdf8`. DUAL NUMBER: the exec wave's once-115 = bench renderer stamped false provenance, fixed by exec `f1fcbed` (once-S48) |
| once-119 | analyze's serial fallback was mute (serve printed a notice) | one WorkerPool home, exec `49a9857`; CLI.md serial-fallback row |
| once-141 | `db_symbols` admitted per-directory despite stance family | CLI.md per-directory admission, exec `e4dafff` |
| once-142 | library-resident machinery should move upstream | ADR-0005 finding family (open roadmap, arms UP-01..UP-15) |
| once-143 | `Util/Http` existed yet six arms re-implemented transports | ADR-0004 dated roadmap row, exec `910539b` |
| once-189 | legacy stream post had no in-call deadline | update transports on wall-clock deadlines, exec `cd47047` |
| once-191 | Cited (ADR-0004 roadmap, with LEG-09; spelled `(f191)` there): `Application` and `AnalysisWorker` carried two near-identical serve pipeline drivers whose stage lists had already diverged | The cited claim: exec `af53457` (once-S84 — killed the diverged clone; sibling exec `58ab104` annotates its wiring-clone as "the once-S84 (once-191) convergence family"). The old row's facade-copied-defaults claim belongs to once-113 (`58ab104`) — that id is cited nowhere in the docs, so it is not a row here |
| engine-002 | aggressive-mode name stamps needed the single-slot variable pass | ADR-0003 normalization section, 2026-11 `4c543f3` |
| engine-006 | in-root AST-cache reads needed an explicit trust flag | `--trust-in-root-cache` row in `docs/CLI.md`, 2026-11 `c20beda` |
| engine-052 | medoid split rescanned degrees O(k²) | clustering.md medoid paragraph, 2026-11 `f30fe74` |
| engine-054 | never-mintable tier + bucket-coverage rule | clustering.md coverage rule + Dated errata, 2026-11 `d997604` |
| engine-057 | strict-mode fold/name leaks + arrow-block min-size exemption | CLI.md `min_block_size`/`max_block_size` row, 2026-11 `0cc01a2` |
| output-018 | hole rows were sparse and falsely "agreed" | anti-unification.md rows/degraded paragraphs, 2026-11 `0fa3207` |
| output-046 | Cited (CLI.md output-safety, package-name rule): scanned package names failing the name gate must not render — they are dropped as unnameable | 2026-11 `a68db03` (output-S19) landed both the cited gate leg and the sibling escape-scrub leg; the current ledger carries no `output-046` heading (a 2026-11-wave mint) |
| shell-004 | Cited (clustering.md five-knob binding line): the fork-zone scorer ignored `--ted-weights` while the serial Clusterer honoured it — the cost model had to bind the pair-tier cache key | The cited claim: 2026-11 `93f6950` (shell-S14). DUAL NUMBER: the exec wave's shell-004 = `--diff-base` git children lacked a wall-clock deadline (the current ledger's claim) — not what clustering.md cites; that finding's bespoke-join leg in ScanningStage was deleted by exec `60a255a` |
| shell-018 | cluster cache ignored `--diff-base` scope | clustering.md cache section, 2026-11 `48f0039` |
| shell-019 | Cited (clustering.md five-knob binding line, with shell-004/018): `cacheConfigKey` omitted `scorer`, `irThreshold`, `mlPairUrl` and `mlPairThreshold` — the four-knob leg completing the pair-tier bind | The cited claim: 2026-11 `48f0039` (shell-S30 — its body names all three cache-binding legs). DUAL NUMBER: the exec wave's shell-019 = `ReportStage` skipped the `?ProgressListener` seam, fixed by exec `a1b6474` (shell-S18) — not by `48f0039`, whose diff never touches `ReportStage.php` |
| shell-042 | yield-constant rename + cancel-block reindent | ADR-0001, 2026-11 `537ce5f` |

## Steps cited inside `docs/adr/*` (kept there by design; resolved here)

| Id | What it landed | Commit |
|---|---|---|
| once-S32 | advertised-surface parity erratum (2026-11-21) | 2026-11 `0af9f99` |
| once-S33 | candidate windows streamed; budget halts pre-materialization; apply backups inherit source mode | 2026-11 `c447249` (budget story) |
| once-S37 | shared `WritesReportFile` venue for report sinks | exec `033a241` |
| once-S43 | update transports on wall-clock deadlines | exec `cd47047` |
| once-S61 | display-cell truncation for observed summaries | exec `927adf2` |
| once-S68 | the doc-truth wave — clustering/anti-unification truth rewrite; the 2026-11-22 amendments in ADR-0001/0002/0003 cite this step | 2026-11 `64730f0` ("checkpoint 2"). DUAL NUMBER: the exec wave re-mints the step id at exec `60a255a` — diff-cohort delegation (fixes once-139), not the doc wave the ADRs cite |
| once-S74 | shared Framing wire cap (also reused later for the windows-smoke CI job `531b774`) | 2026-11 `b917d5e` |
| once-S89 | chmod refusals join the aggregate store counter | exec `5972b3f` |
| once-S106 | pool KILL-rung census + re-fork route (UP-04/UP-05 rider) | exec `9bc4430` |
| once-S108 | one atomic tmp+rename+chmod home for store writers | exec `2205222` |
| once-S121 | ADR-0001 prose chase (partials discarded; rows-not-edges) | exec `fe043cb` |
| once-S163 | LSH candidate tier wired (`--lsh-tier`, owner ruling 2b — cited by ADR-0003's 2026-12-04 amendment) + total-admission trim restore | exec `8b0edb0` (tier) + `5cc1f0c` (trim-restore rider) |
| once-S166 | upstream-homesteading ruling executed (ADR-0005) | exec `5658942` |
| shell-S12 | class-header byte gate on cache loads | exec `433c2f1` |
| shell-S13 | writeRecord partial-write handling (torture pins re-homed by `5658942`) | 2026-11 `b690863` |
| shell-S14 | `--ted-weights` threaded into the fork-zone scorer | 2026-11 `93f6950` (the later exec `shell-S14` repaint-floor step `d0bf907` is unrelated) |
| shell-S37 | ToolServer encode inside JsonException handling | exec `851dc87` |
| engine-S02 | flush terminator requires receiver evidence | exec `6745ad1` |
| engine-S02a | name-stamped aggressive sentinels | 2026-11 `4c543f3` |
| engine-S10 | aggregate APTED cost budget (serial tier) | 2026-11 `c84fe05` (the exec `engine-S10` casing sweep `592c65e` is unrelated) |
| engine-S15 | tier honesty — first-wins vocabulary, refuted-lane rescue | 2026-11 `d997604` (the exec `engine-S15` depth pre-flight `5c0ed14` is unrelated) |
| engine-S31a / engine-S31c | catalog docblock truth-pass / TokenCache status truth | 2026-11 `d18e26a` / `87887a0` |
| output-S25 | `Util\TextTruncator`/`Util\Location` venue DRY | exec `75443c8` |
| output-S26 | dense positional hole rows (also reused later for the SARIF uri fix `10fff31`) | 2026-11 `0fa3207` |

## Doc-audit tags

| Id | Claim as cited | Corrected at |
|---|---|---|
| DA-06 | `min_segment_length` admitted/validated/threaded but never READ | CLI.md + `docs/config-schema.json` inert-knob disclosure (`64730f0` wave; Disposition column `9bf196b`) |
| DA-07 | "edges stream into union-find live" | same leg as once-071 (`7440443`); ADR-0001 note |
| DA-09 | hole-kind vocabulary stale (`call` never emitted) | anti-unification.md kind bullet + Dated notes |
| DA-10 | `is_*` over-generalization of the structural-function list | ADR-0003's verbatim enumeration |
| DA-11 | candidate-stream omitted the forced-pair/fragment lanes | clustering.md sections (once-075 leg, `b406f40`) |
| DA-14 | size-delta pre-filter unit-cost proviso | ADR-0003 size-delta paragraph |
| LEG-09 | legacy transport twin claimed alongside once-191 | ADR-0004 roadmap row |
