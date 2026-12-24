# bench/results — committed raw benchmark artifacts

This directory's `s85-*` / future labelled files are the **evidence
chain for published numbers** (once-S85 / PD-BENCH-08 cure): every
measured figure cited in `bench/feature-matrix.md`, README, or docs
must be re-derivable from a raw JSON committed here.

## The law

1. **Figures cite artifacts.** A number enters a document only with a
   pointer to the raw JSON backing it. A claim with no committed run is
   either measured and committed, or labelled *not measured* — never
   silently quoted.
2. **UTC-stable.** Committed artifacts carry no wall-clock timestamps;
   provenance lives in `phpdup_sha` / `host` / `php_version` fields and
   in the git history of the commit that records them.
3. **Privacy gate.** audit-truth payloads (derived from private
   reports/trees) are NEVER committed — only aggregate counts and
   public fixture tables appear here (see `s85-audit-score-summary.md`
   and `bench/audit-truth/README.md`).
4. **Provenance / corpus state (disclosed twice).** These results are
   scored on the CURRENT corpus state at commit time: the synthetic
   corpus is the family-granular planter output of `bench/corpora.php`
   (once-S09 shape), and the home-my audit window was materialized at
   its scan pin `ad58b221c5` — while the report source on the recording
   host has drifted from its `bench/corpus-pins.txt` digest (pinned
   425580 B / `8d1a98f6…`, on-host 561172 B / `32c21348…`; S86's
   pin-enforcement row owns the cure). once-S86 re-pins corpora and
   RE-RENDERS these results — expect a second labelled commit event.
   SUPERSEDED by once-S165 (owner ruling arm a): the moving-doc byte
   pin is RETIRED, `s85-audit-score-summary.md`'s figures are retired
   to ranges until an optional owner refresh, and the verify-only CI
   leg (`bench-corpora-verify`) owns drift enforcement — not a promised
   re-render.
5. **Gitignore quirk.** `.gitignore` excludes `bench/results/*.json`
   and `*.md` (working renderings must not churn diffs); the committed
   exemplars here were added with `git add -f`. A follow-on
   `.gitignore` negation for labelled artifacts is owed — `.gitignore`
   was outside this lane's locks.

## Files

| File | What it backs |
|---|---|
| `s85-comparative-tests-fixtures.json` | raw single-shot comparative run (`php bench/comparative.php tests/Fixtures --timeout=120`) at sha `6ac5809c9…`, host+PHP recorded inside; the ONLY committed backing for wall-time/RSS/cluster figures in `bench/feature-matrix.md` |
| `s85-comparative-tests-fixtures.md` | the rendered table + mandatory fairness notes exactly as the script emitted them (re-derivation: run the command above on the pinned sha; expect same shape, drifting timing digits) |
| `s85-audit-score-summary.md` | aggregate-only before/after of the once-106 score-audit cure on the home-my `include/Api/Vps` window + the public ±tolerance matcher fixture proof |
| `self-scan-b6dd9010.json` | raw self-scan artifact backing the README banner figures **as of tip `b6dd9010`** (264 files · 8493 blocks · 98 clusters · 5813 duplicated lines · 3884 total impact; largest cluster EXACT on 59 members, impact 168) — `bin/phpdup analyze src --no-cache --no-incremental --json bench/results/self-scan-b6dd9010.json` at tip `b6dd9010` (E-75), byte-identical across two cold runs. The 2026-12-24 closeout sweep refreshed the README banner to later figures measured on a post-`b6dd9010` tree; this artifact's own-tip claim stands unchanged |

Unlabelled `run-*.json`, `latest.md`, `detection-rate.md` are working
output of `bench/run-all.sh` / `bench/score.php` and stay uncommitted
unless promoted by naming them here.

**Stale working artifacts on dev hosts (once-S93).** Some hosts still
carry the Nov-21 `once-S09.json` and a `detection-rate.md` rendered
before the provenance cure. They are gitignored leftovers, cited by
nothing in this table, and safe to delete at any time; on the
provenance selector they also behave honestly: `once-S09.json` carries
`generated_at` but no sha, so it ranks as a legitimate (old) generation
whose footer discloses "not recorded", while comparative-shaped files
(`phpdup_sha`, deliberately NO timestamp per law 2) are never default
candidates at all — `bench/score.php` refuses them with a documented
`[skip]` reason and an entry in the `detection-rate.md` provenance
footer. The two run-JSON producers differ on purpose: `bench/run.php`
mints (`phpdup_sha`, `generated_at`) into every run JSON (once-S93);
comparative's timestamp-free posture stands under law 2, and the score
chain treats the two shapes accordingly.

## Follow-on rows booked for closeout (once-S85 r1, M-3)

- `bench/audit-truth/schema.md` "Consumers" still advertises the RETIRED
  PD-BENCH-04 formula ("bucketed ±LINE_TOLERANCE lines"); reword to the
  live predicate — both endpoints within ±LINE_TOLERANCE, one-to-one
  tolerance-Kuhn. A re-implementer following it verbatim reintroduces the
  bug (the fixture proof above shows the divergence: T1 detected under
  the live matcher, missed under bucketing).
- `bench/README.md`: the CI section still claims `latest.md` /
  `detection-rate.md` "get committed periodically" — contradicted by the
  paragraph directly above; and its tree listing labels `results/`
  "(.gitignored)" while the labelled exemplars here are committed
  (`git add -f`, see law 5).

Both files are outside once-S85's lane lock paths — the full booking
(plus the src matcher-seam, nested/covers audit mode, and cmpTmp-scratch
riders) lives in `reviews/exec/once-S85.impl.md`.
