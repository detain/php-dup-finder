# Glossary of tracker ids and internal citations

Reader-facing docs (`docs/CLI.md`, `docs/algorithms/*`) avoid internal
work-unit ids; `docs/adr/*` keep them because an ADR is the program's own
decision record. When an id does appear, it means one of the families below
and resolves here (for a doc-cited finding the meaning AS CITED in the
passage governs: numbers were minted independently by the 2026-11,
exec and 2026-12 waves (the last one's step ids are
`E-NN`/`eng-NN`/`O-NN`/`sh-NN`), so one number can carry up to three claims). Every
listed commit was verified reachable from
`origin/master`; era labels: **exec** = landed in the review→execute wave that closed
2026-12-05, **2026-11** = the first implementation wave (both still real
history, still in the log); 2026-12-wave fixes are named by their own step
id (`E-67 `2672b6a`` style), which its commit subject carries. This index
file was introduced by exec step once-S155 to close finding once-094
(internal tracker ids proliferated in user docs with no index).

## Id families

| Shape | What it is |
|---|---|
| `once-SNN`, `shell-SNN`, `engine-SNN`, `output-SNN`, `roster-SNN` (also bare `SNN`, `pre-SNN`) | Step (work-unit) ids of the review→execute program. Lane prefixes: `once` general, `shell` CLI/TUI/watch/parallel, `engine` parsing/scoring, `output` reporting, `roster` profile packs. They name the commit whose subject leads with the same id — each wave minted step numbers independently, so a re-minted number names two commits and the table resolves the one the docs cite. The 2026-12 wave names its steps `E-NN`, `eng-NN`, `O-NN`, `sh-NN` instead; those commits carry the step id as a trailing `(E-NN)` in the subject. |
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
| once-005 | Cited (RELEASE.md integrity preamble, spelled `php-dup-finder-once-005`): self:update's checks fail closed on a placeholder key, a missing manifest, or a tampered artifact | The cited claim: 2026-11 once-S05 `eb691b2` (fail-open → fail-closed integrity rebuild). DUAL NUMBER: the exec wave's once-005 = the stale known-gap#1 row in clustering.md, cured by E-61 `9873720` — that passage cites no id |
| once-010 | TUI detail pane rendered unbounded rows against the chrome budget | ADR-0005 UP-04 records its remediation dependency |
| once-011 | Cited (CLI.md stdout-sink passage + `report.json` row): the `-` / `/dev/stdout` spellings ride every single-file output flag | E-10 `67d3e5c`; the CLI.md sink paragraphs carry the rule |
| once-015 | Cited (clustering.md pair-mint paragraph, with engine-001): the exact-bucket pair ladder is budget-charged like the near lane's yield stream | eng-01 `9134bb1` (the finding was logged as engine-001's duplicate, adding the ≥16.5 GB budget-rerun evidence) |
| once-017 | ADR-0001 claimed a cancelled ClusterStage still wrote partial clusters | corrected in ADR-0001 prose chase, exec `fe043cb` |
| once-019 | anti-unification docs omitted the member cap routing + `__cap` sentinel | "Member cap: routed clusters" in `docs/algorithms/anti-unification.md` |
| once-020 | Cited (deep-dive naming guard): the `Greater_` phantom must not re-grow — the real class is `Expr\BinaryOp\Greater` and no class segment can ever appear in a holePath | The cited claim: exec once-S124 `3eaf903`. DUAL NUMBER: the 2026-12 wave's once-020 = UpdateCommand's hand-rolled symmetric-HMAC updater — its fix step (sh-01) is PARKED by owner ruling (2026-12-23), no doc cites that claim |
| once-023 | Cited (PLUGINS.md §5 true-venue correction): the persistence semantics-relocation note is minted by once-023's `BlockAstLoader::relocationDegrades()` carrier, not by once-029 | The cited claim: exec once-S07 `daa8f48` (carrier); the correction lands in exec once-S99 `9cfe828`. DUAL NUMBER: the 2026-12 wave's once-023 = the in-root cache trust gate never arms on Windows (step E-09) — not cited in the reader-facing docs |
| once-025 | Cited (SERVER.md reclamation passage, "Since E-08"): result reclamation was purely read-driven; the request-head sweep now reclaims without waiting for shutdown | E-08 `5eb3851` |
| once-026 | `lowMemory` missing from the cluster cache key | roster in `docs/algorithms/clustering.md`, 2026-11 `0be9629` |
| once-027 | low-memory detection honesty + per-mode plugin execution | `--max-blocks-per-file` row in `docs/CLI.md`, 2026-11 `ee25b84` |
| once-028 | DUAL NUMBER. Cited at `docs/RELEASE.md`: release round-trip gate made `self:update` unshippable (two-job split). Cited at ADR-0003: Clusterer docblock's stale "mirrored byte-for-byte" promise + `--ted-weights` fork-path closure | RELEASE.md leg (current ledger's claim): exec `5eb0458` (once-S126). ADR-0003 leg (2026-11 mint): 2026-11 `93bda0f` + rider `96ed958` |
| once-029 | Cited (PLUGINS.md §5): the finding whose text mis-cites "the once-029 semantics relocation" — the correction passage is named for this id | The cited claim: exec once-S99 `9cfe828` cite-correction — the true venue is once-023; the Normalizer docblock's `once-029` spellings are first-run numbering (`ee25b84` era, see the once-027 row). DUAL NUMBER: the exec wave's once-029 = the SUPPLY-01 composer-lock finding; the 2026-12 wave's once-029 = `--optional-blocks` refusal grammar misstated, cured by E-49 `2b156a1` — neither claim is cited in the reader-facing docs |
| once-031 | Cited (CLI.md precedence box): profile values merged into the CLI override dict rode the TOP tier, so `--profile` beat `--config` for every key a profile carries — the defect the precedence box names | The cited claim: 2026-11 `c4b746f` (once-S27). DUAL NUMBER: the exec wave's once-031 = verify-collect grace SIGTERMed already-completed slow workers, fixed by exec `5d78cc6` — not cited in the reader-facing docs |
| once-032 | Cited (CLI.md per-directory section): per-directory `exclude`/`exclude_reset` were admitted early but had no scan-side consumer — the keys are now applied at scan time | The cited claim: 2026-11 `3080cbb` (once-S28). DUAL NUMBER: the exec wave's once-032 = `--watch` ignored SIGINT, fixed by exec `6c62b35` (once-S13) — the Watch-behaviour section cites no id |
| once-034 | Cited (SERVER.md reclamation passage, with once-025): serve result files accumulated for the daemon's whole uptime | E-08 `5eb3851` |
| once-039 | hole-row bookkeeping needed id-keyed remap | remap paragraph in `docs/algorithms/anti-unification.md`, 2026-11 `205edf0` |
| once-041 | Cited (ML.md allow-private passage): "the once-041-era flagless posture" — `ml_pair_allow_private` was a root-config key before its argv leg was registered | The cited claim: an exec-era posture; the registration leg is shell-S43 `c9c5680a` (named by the passage). DUAL NUMBER: the 2026-12 wave's once-041 = AGENTS/CLAUDE contributor maps missing `src/Git/`, cured by E-59 `a958e7b` — not cited |
| once-044 | Cited (CI.md windows-smoke triage passage): a green workflow conclusion can still hide a red windows-smoke — triage reads the job, not the banner | The CI.md triage-consequence passage carries it; tolerance leg `838d5a98` (2026-12 wave, step E-63; the finding claimed CI.md had mis-rostered the continue-on-error steps) |
| once-046 | Cited (SERVER.md request-trust passage): serve closes the Host-trust surface at the HTTP layer before any body byte is awaited | The cited claim: 2026-11 once-S42 `78f7801`. DUAL NUMBER: the 2026-12 wave's once-046 = three doc sites denying that `--ml-pair-allow-private` has a CLI spelling, cured by E-71 `45be206` |
| once-047 | Cited (SERVER.md concurrency-posture passage, "(once-S43, php-dup-finder-once-047)"): fork-per-connection, worker-per-connection and an event loop were evaluated and rejected | The cited claim: 2026-11 once-S43 `dd35041` (the step id was later re-minted in the exec wave — see the steps table). DUAL NUMBER: the 2026-12 wave's once-047 = the serve startup notice rendering a lowercase sentence, cured by E-48 `5b8a259` — that passage cites no id |
| once-052 | Cited (CI.md cspell passage, "the enforcement half"): the lint job enforces the AmE-register decision | The cited claim: exec once-S130c `8afb6b72` (words list + CI gate leg). DUAL NUMBER: the 2026-12 wave's once-052 = markdown line-wrap merging the disclosure warning into the row, cured by E-65 `16ec16f` |
| once-055 | Cited (CI.md Composer-credentials passage, "verified against Composer's 03-cli environment documentation"): Composer honors no `GITHUB_AUTH_TOKEN` | The `838d5a98` COMPOSER_AUTH correction on both CI surfaces (2026-12 wave, step E-63) |
| once-058 | Cited twice. PLUGINS.md cache-guard passage ("`php-dup-finder-once-058`, step once-S34"): the four disk caches ride the one `EnforcesPrivateCacheDir` trust guard. JETBRAINS_PLUGIN.md 1.10 passages ("(E-25, once-058)"): the scanned-lines denominator joins the machine surface | The cited claims: exec-era guard step once-S34 (named by the passage); E-25 `787311d` (SCHEMA 1.9 → 1.10, `summary.total_lines`) |
| once-060 | no cache gc; indexes grew forever | `CacheGc`, clustering.md gc sentence, exec `9fb8872` |
| once-061 | Cited (ML.md batch-sizing and oversized-answer passages, both "php-dup-finder-once-061"): the serial ML lane sizes its batch flushes against the response ceiling, and a SIZE failure pages instead of storming per-pair dials | E-22 `adf1509` |
| once-063 | Cited (clustering.md known-gap passage, "(once-S39, php-dup-finder-once-063)"): the aggregate APTED budget closes the once-open "known gap #1" on both legs | The cited claim: the exec wave's aggregate-budget leg, named by the passage as once-S39 (caution: 2026-11 `2d42913` is a different step re-minting that number — the JETBRAINS contract regen). DUAL NUMBER: the 2026-12 wave's once-063 = the kind→AST-node predicate table hand-copied three times and already diverged (step E-32) — not cited |
| once-065 | Cited (ADR-0001): "256 streamed edges" mislabels the yield unit — it counts rows, not edges — the exec wave's mint, and the one docs cite | The cited claim: exec `fe043cb` (once-S121). DUAL NUMBER: the 2026-11 wave's once-065 = `/analyze` and the serve worker hard-coded `exactOnly` ("faking exact-only" posture), cured in that wave by `05a95c6` (once-S03) — cited since only in `src/Server/*` code comments, never in reader-facing docs |
| once-068 | placeholder grammar omitted the `__O` object family | Dated notes in `docs/algorithms/anti-unification.md` (2026-12-04 docs wave) |
| once-069 | degraded flag mis-described vs the descriptor sidecar | degraded paragraph + Dated notes, same wave |
| once-071 | "stream into union-find live" was wrong; rows batch at stream end | clustering.md "Scored rows batch at stream end", exec `7440443` (also DA-07 leg, ADR-0001 `fe043cb`-era) |
| once-072 | fork-gate prose named two of three arms | clustering.md three-arms section, exec `7440443` |
| once-075 | candidate-stream doc omitted forced-pair + fragment-suppression lanes | clustering.md sections after the F3 filter, exec `b406f40` |
| once-076 | the silent-inertness exploit vehicle closed by the inert-key refusal family | CLI.md inert-key admission posture; `ml_pair_url` shape validation landed under the same number, 2026-11 `11c69b4` |
| once-077 | per-directory config admission was partial | CLI.md admission paragraph ("Admission is **total**"), 2026-11 `08dd2d6` |
| once-078 | docs rendered documented-inert knobs as live | CLI.md Disposition column, exec `9bf196b` |
| once-081 | Cited (ADR-0005 UP-05 refresh line, "Refreshed 2026-12-23 (once-081)"): the "no upstream watcher" premise is stale — sugar-async landed its Watcher/PollingWatcher | E-69 `6f2dbb2` with rider `a2edfff` |
| once-083 | Cited (ML.md embedded-IPv4 parenthetical: "`64:ff9b::7f00:1` is `127.0.0.1` wearing IPv6 bytes"): the address screen must see through IPv4 embedded in IPv6 | The cited claim: exec engine-S19's shared IPv6 refuse law `b7028fc2`, atop the 2026-11 once-S54 opt-in-ranges passage `11c69b4` (whose subject names once-083). DUAL NUMBER: the 2026-12 wave's once-083 = the Util/Http consolidation stopping at the roadmap line, cured by E-23 `41f2a75` |
| once-084 | Cited (ML.md local-sidecar passage): the opt-in `ml_pair_allow_private` (root config only) stops refusing the documented local-sidecar topology | The cited claim: 2026-11 once-S54 `11c69b4` (its subject names once-084). DUAL NUMBER: the 2026-12 wave's once-084 = three bespoke containment gates re-inventing sugar-core's PathJail (step E-81) — not cited |
| once-088 | Cited (PLAYGROUND.md + SERVER.md: "the paste/upload route (finding once-088) is an open design decision"; the worker-less-phar passage "(once-S73, php-dup-finder-once-088)"): serve refuses async jobs when no worker exists; the paste/upload story was design, never shipped behavior | The cited claims: exec once-S111 `d10ee5a` (the live-503 posture passages) behind exec once-S73 `62a0310`'s door. DUAL NUMBER: the 2026-12 wave's once-088 = the 0700/0022 cache-mode law never passing on Windows (step E-09) — not cited |
| once-089 | exit-code table listed one code twice with different meanings | CLI.md exit-code table re-tabled (one code, one row) |
| once-092 | Cited (JETBRAINS_PLUGIN.md numeric-law blockquote, "class-docblock paragraph, once-092"): a declared float may ship integer JSON bytes when the value is integral — stated class-wide | E-41 `620fb46` documents the int-when-integral rule |
| once-099 | CLI.md stated config precedence three different ways | the single Configuration-precedence box in `docs/CLI.md`, exec `368abdb` |
| once-104 | Cited (ML.md guidance-naming sentence): failure guidance names BOTH spellings — `ml_pair_url (CLI: --ml-pair-url)` | E-53 `49c46e4` |
| once-110 | update transport predated deadline-honest HTTP | ADR-0004 roadmap row; original 2026-11 `afafed7`, consolidated exec `cd47047` |
| once-111 | Cited (RELEASE.md `phpdup.build.json` row, beside step once-S11): build-metadata provenance under the "Reproducible build" headings | E-46 `954af96` (UTC stamp, git-stamp sentinel, verify:phar staleness) |
| once-112 | Cited (ADR-0004, "birth of Util/Http" row): the ML HTTP twins re-implemented transport the shared `Util\Http` should own — folded | The cited claim: 2026-11 `12d837b` (once-S89). DUAL NUMBER: the exec wave's once-112 = `browser_download_url` fetched without scheme/host revalidation, fixed by exec `8a74c11` (once-S44, alongside once-109) — the old row misjoined that claim to `12d837b`, whose diff touches only the ML twins and `src/Util/Http.php`. The number re-mints once more in the 2026-12 wave: ADR-0001's 2026-12-23 amendment line ("E-67, once-112 + once-145") cites the 2026-12 once-112 = the retired `state->cancelled` vocabulary surviving in that ADR, closed by `2672b6a` — see the once-145 row |
| once-113 | Cited (ADR-0003's 2026-12-23 amendment line, "E-67, once-113 + once-145"): the threshold>0 pre-filter gating sentence was overstated for the APTED pre-filters — split per-gate to the `AptedDistance` reality | The amendment `2672b6a` (E-67) closes the cited claim. The exec-era mint (facade-copied defaults, `58ab104`) stays uncited — see the once-191 row |
| once-114 | Cited (RELEASE.md rollback-honesty passage, "php-dup-finder-once-114"): "rollback is automatic" was true for only half the failure shapes — a `--dev-allow-unsigned` install has no signed pin to re-check | The cited claim: 2026-11 once-S91 `cde66965` (status-honest update transport). DUAL NUMBER: the 2026-12 wave's once-114 = the stale YIELD_EVERY rule text in `.claude`, cured by E-73 `48c0b90` — not cited in the reader-facing docs |
| once-115 | Cited (ADR-0004 doctrines row; `src/Util/Http.php` docblock names it): the stream transport lacked total-transfer deadline honesty (declared-length refusal) | The cited claim: 2026-11 `9c8c525` (once-S92) + fix1 rider `2bbfdf8`. DUAL NUMBER: the exec wave's once-115 = bench renderer stamped false provenance, fixed by exec `f1fcbed` (once-S48) |
| once-118 | Cited (SERVER.md tokenless-notice and API-read passages): the enumeration consequence must be named, and 0700 stops a hand-read of the file, not an API read of it | The cited claim: exec once-S50 `027f405` (its subject names once-118). DUAL NUMBER: the 2026-12 wave's once-118 = stale admission-totality docblock counts, cured by E-66 `b3ac5b8` — that passage cites no id |
| once-119 | analyze's serial fallback was mute (serve printed a notice) | one WorkerPool home, exec `49a9857`; CLI.md serial-fallback row |
| once-140 | Cited (PLUGINS.md §2 "Throwing is contained, never fatal", naming "exec-era step once-S69, commit `ba1f7b8`", and the §5 seam pointer): each plugin `visit()` runs inside per-plugin containment feeding the scan-notes carrier | The cited claim: exec once-S69 `ba1f7b8` (the seam reuses once-023's carrier). DUAL NUMBER: the 2026-12 wave's once-140 = the `--limit` row mixing CLI-flag and config-key registers, cured by E-64 `4e608f9` — not cited |
| once-141 | `db_symbols` admitted per-directory despite stance family | CLI.md per-directory admission, exec `e4dafff` |
| once-142 | library-resident machinery should move upstream | ADR-0005 finding family (open roadmap, arms UP-01..UP-15) |
| once-143 | `Util/Http` existed yet six arms re-implemented transports | ADR-0004 dated roadmap row, exec `910539b` |
| once-145 | Cited (both ADRs' 2026-12-23 amendment lines, beside once-112/once-113): the amendment ledger did not close — ADR-0001 stacked two "Amended" label blocks; ADR-0003's header missed the later amendment | `2672b6a` (E-67) |
| once-146 | Cited (SERVER.md socket-leg passage, "(once-S73, php-dup-finder-once-146)"): the worker socket is private at birth — umask-guarded bind seam, stat-verified 0600 | The cited claim: exec once-S73 `62a0310` (its subject names once-146). DUAL NUMBER: the 2026-12 wave's once-146 = a stranded topic-jump sentence in README (step E-93) — not cited |
| once-150 | Cited (JETBRAINS_PLUGIN.md kind-row note): `kind` null ⇔ the empty member list — "the once-150 title's 'placement-armed' parenthetical is not the condition" | The cited claim: exec once-S168 `9327190` (its subject names once-150/once-151, restating the row against the emit path). DUAL NUMBER: the 2026-12 wave's once-150 = the block-size knob lacking a lines/tokens bridge for cpd converts (step E-64's sibling finding) — not cited |
| once-153 | Cited (ML.md transport-identity passage, "safety tier threaded by once-153"): the safety POST legs stamp the shared transport identity | E-53 `49c46e4` (`transportHeaders('ml-safety')`) |
| once-178 | Cited (PLUGINS.md "Instances are per leg"): both renormalizing legs build their own `PluginRegistry`; a stateful plugin diverges between legs | PLUGINS.md §2 law line carries it; E-91 `f42b9a9` states per-leg instances on the contract |
| once-188 | Cited twice, both live. ML.md transport-identity passage ("once-S82, php-dup-finder-once-188"): the pair/llm transports send a stable versioned User-Agent. RELEASE.md asset-census passages: releases were mutable, the six-asset census is now CI-enforced | The cited claims: exec once-S82 `13b95c35` (its subject names once-188) and E-94 `d0d698f` (the post-publish census leg, named by the passage as E-94) |
| once-189 | legacy stream post had no in-call deadline | update transports on wall-clock deadlines, exec `cd47047` |
| once-191 | Cited (ADR-0004 roadmap, with LEG-09; spelled `(f191)` there): `Application` and `AnalysisWorker` carried two near-identical serve pipeline drivers whose stage lists had already diverged | The cited claim: exec `af53457` (once-S84 — killed the diverged clone; sibling exec `58ab104` annotates its wiring-clone as "the once-S84 (once-191) convergence family"). The old row's facade-copied-defaults claim belongs to the exec wave's once-113 (`58ab104`) — uncited; ADR-0003's 2026-12-23 amendment line cites the 2026-12 wave's once-113 instead, a different claim (see the once-113 row) |
| once-200 | Cited (ADR-0005 killAllDirectChildren rows; the healthz readiness row "(once-S91, php-dup-finder-once-200, OBS-06)"): SignalHandler's /proc-PPID walk duplicates sugar-core's group-walk mechanism, the upstream arm stays queued on its landing, and `/healthz` is a readiness verdict not a heartbeat | The ADR rows carry it; E-69 rider `a2edfff` refreshes the S106 landed-status line; the healthz passage names step once-S91 (id re-minted across waves — the steps table resolves which) |
| once-201 | Cited (ADR-0005 CSI-run-fold and countNoun rows): three venues re-implement fleet-lib primitives; the local half folded into `Util\CountPhrase` | ADR-0005 rows (E-69 `6f2dbb2` + rider `a2edfff`); the fold venue is recorded in AGENTS.md's shared-text venues |
| once-210 | Cited (PLUGINS.md anti-aspiration passage, "once-210, CLOSED in the exec era by step once-S98, commit `afe3dfd`"): the MCP op surface validated nothing it claimed | The passage itself carries the closure — exec once-S98 `afe3dfd` |
| once-211 | Cited (PLUGINS.md §1 pointer and §5 heading): the hook-contract-epochs citation erratum — its finding text mis-cited once-029 | The cited claim: exec once-S99 `9cfe828` (its subject names once-211/PLUG-04; see the once-023 row for the venue tangle) |
| once-217 | Cited (CI.md audit-job passage, "dev-tier posture added by once-S104 / once-217"): composer audit must not starve its own substrate | The cited claim: exec once-S104 `0ddce6b` (its subject names once-217/SUPPLY-06) |
| engine-001 | Cited (clustering.md pair-mint paragraph, with once-015): the unbudgeted C(n,2) exact-bucket pair mint could OOM or hang large corpora | eng-01 `9134bb1`; the paragraph carries the arithmetic |
| engine-002 | aggressive-mode name stamps needed the single-slot variable pass | ADR-0003 normalization section, 2026-11 `4c543f3` |
| engine-006 | in-root AST-cache reads needed an explicit trust flag | `--trust-in-root-cache` row in `docs/CLI.md`, 2026-11 `c20beda` |
| engine-007 | Cited (CLI.md size-knob rows, "Quadratic honesty (engine-007)"): raising `max_block_size`/`max_ted_size` is not free — every admitted block re-enters quadratic pairing and the APTED verdict needed an internal ceiling | eng-05 `b764763`; the CLI.md binding sentences carry it |
| engine-015 | Cited (ML.md response-cap paragraph, as "engine-S19b/engine-015"): bodies larger than `MlClient::MAX_RESPONSE_BYTES` are refused mid-transfer | The cited claim: 2026-11 `engine-S19b` (named by the passage; its seam legs are `d085abc4`/`dda0d0a8`). DUAL NUMBER: the 2026-12 wave's engine-015 = `IrLifter::liftElseIfChain` per-elseif recursion (step eng-14) — not cited |
| engine-052 | medoid split rescanned degrees O(k²) | clustering.md medoid paragraph, 2026-11 `f30fe74` |
| engine-054 | never-mintable tier + bucket-coverage rule | clustering.md coverage rule + Dated errata, 2026-11 `d997604` |
| engine-057 | strict-mode fold/name leaks + arrow-block min-size exemption | CLI.md `min_block_size`/`max_block_size` row, 2026-11 `0cc01a2` |
| output-004 | Cited (CLI.md `--apply` posture row): control regions (`if`/`while`/`do`/`try`/`switch`/`match`) CAN be applied — a clean region hoists into the artifact and its site rewrites as the wrapped call | The cited claim: exec output-S04 `0256e817` (statement-region apply via the wrapped call). DUAL NUMBER: the 2026-12 wave's output-004 = ParamIntersection `typeKey` folding grammar-distinct types into one key, cured by O-04 `96ea0a2` — that passage cites no id |
| output-018 | hole rows were sparse and falsely "agreed" | anti-unification.md rows/degraded paragraphs, 2026-11 `0fa3207` |
| output-046 | Cited (CLI.md output-safety, package-name rule): scanned package names failing the name gate must not render — they are dropped as unnameable | 2026-11 `a68db03` (output-S19) landed both the cited gate leg and the sibling escape-scrub leg; the current ledger carries no `output-046` heading (a 2026-11-wave mint) |
| output-058 | Cited (JETBRAINS_PLUGIN.md field-wrap note, spelled `php-dup-finder-output-058`): the field is one line; consumers must not re-wrap it into fragmentation | The contract-doc regen carrying the note: 2026-11 once-S39 `2d42913` (beware the re-minted step id — cf. the once-063 row) |
| roster-033 | Cited (CLI.md text-tier disclosure passage, "roster-S64, fixes roster-033; OWNER ruling 2026-12-03, arm (a)"): the token tier ships raw-but-disclosed, never redacted | The cited claim: exec roster-S64 `985573c` |
| roster-062 | Cited (CLI.md max-df binding passage, "roster-S56, fixes roster-062"): the `--max-df` knob binds the token tier through `TextRunHarvester::effectiveDfCap` | The cited claim: exec roster-S56 `6b9c38b` |
| shell-004 | Cited (clustering.md five-knob binding line): the fork-zone scorer ignored `--ted-weights` while the serial Clusterer honored it — the cost model had to bind the pair-tier cache key | The cited claim: 2026-11 `93f6950` (shell-S14). DUAL NUMBER: the exec wave's shell-004 = `--diff-base` git children lacked a wall-clock deadline (the current ledger's claim) — not what clustering.md cites; that finding's bespoke-join leg in ScanningStage was deleted by exec `60a255a` |
| shell-018 | cluster cache ignored `--diff-base` scope | clustering.md cache section, 2026-11 `48f0039` |
| shell-019 | Cited (clustering.md five-knob binding line, with shell-004/018): `cacheConfigKey` omitted `scorer`, `irThreshold`, `mlPairUrl` and `mlPairThreshold` — the four-knob leg completing the pair-tier bind | The cited claim: 2026-11 `48f0039` (shell-S30 — its body names all three cache-binding legs). DUAL NUMBER: the exec wave's shell-019 = `ReportStage` skipped the `?ProgressListener` seam, fixed by exec `a1b6474` (shell-S18) — not by `48f0039`, whose diff never touches `ReportStage.php` |
| shell-040 | Cited (RELEASE.md download-scheme passage, spelled `php-dup-finder-shell-040`): a `php://` stream or plain `http://` URL is refused out loud, naming the scheme, before anything is opened or written | The cited claim: exec shell-S39 `a5f21c4` (its subject names shell-040; defense-in-depth behind the once-S44 trust door) |
| shell-042 | yield-constant rename + cancel-block reindent | ADR-0001, 2026-11 `537ce5f` |

## Steps cited inside `docs/adr/*` (kept there by design; resolved here)

| Id | What it landed | Commit |
|---|---|---|
| once-S32 | advertised-surface parity erratum (2026-11-21) | 2026-11 `0af9f99` |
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
| DA-09 | hole-kind vocabulary stale (`call` never emitted) | anti-unification.md kind bullet + Dated notes |
| DA-10 | `is_*` over-generalization of the structural-function list | ADR-0003's verbatim enumeration |
| DA-14 | size-delta pre-filter unit-cost proviso | ADR-0003 size-delta paragraph |
| LEG-09 | legacy transport twin claimed alongside once-191 | ADR-0004 roadmap row |
