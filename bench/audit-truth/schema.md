# audit-truth/1 — derived ground-truth payload shape

Both adapters (`extract-my.php`, `extract-phlix.php`) emit this JSON envelope:

```jsonc
{
  "corpus":         "home-my" | "phlix",
  "source_report":  "/abs/path/to/refactor.md",  // which prose report was parsed
  "source_sha256":  "…",                          // digest of those exact bytes
  "derived_by":     "bench/audit-truth/extract-<corpus>.php",
  "schema":         "audit-truth/1",
  // phlix envelope additions:
  "scan_pins":      {"server": "375f7992", "hub": "ba1ae3b8"},
  "heads_parsed":   138,
  "doc_claimed_findings": 149,
  "findings":       [ … ]
}
```

## Finding record

Shared keys: `id`, `class` (doc §2.1 taxonomy letter or `??`), `title`
(heading text; W6 currency stamps stripped), `members[]`, `drift` (bool seed),
`needs_llm_pass` (see below).

Per-corpus extras:
- **my**:   `lane` —; `label` (the report's free-form `Type:` text — canonical
  short values like `copy-paste` OR long prose); `claim` (size claim kept as a
  STRING — claims are claims, not truth); `drift_warning_markers` (int).
- **phlix**: `lane` (dossier letter A–H); `w6_stamps_stripped` (int, title+body);
  `lane_claim_counts` (the dossier's raw `## Counts:` line or null). No label/claim.

`needs_llm_pass`:
- phlix: `{"unresolved_tokens": […raw cite strings…], "zero_members": bool}`
- my:    `{"gap": bool}` plus `claimed_copies`/`ranged_members` ints when the
  claim cited a copy count (gap = claim ≠ mechanically materialized members).

## Member record

```jsonc
{
  "repo":     "phlix-server" | "phlix-hub",   // phlix only
  "file":     "include/Api/Vps/Start.php",     // repo-relative at the pinned commit
  "start":    24 | null,                       // 1-based inclusive; null = cite had no range
  "end":      41 | null,
  "origin":   "…",                             // how it was bound, below
  "verified": true | false | null              // file present in the pinned manifest (null = no manifest given)
}
```

`origin` enums:
- **my**: `explicit` (absolute or backticked path written out) | `relative`
  (continuation token, bound to last-seen directory — trust it less).
  Unbalanced-brace prose residues are dropped mechanically (their finding then
  surfaces zero-member = LLM tail).
- **phlix** (dialects, see extract-phlix.php header): `anchor-inline`,
  `side-tagged`, `basename`, `basename-manifest`, `path-manifest`,
  `path-last-side`, `path-basename-manifest`, `bare-last-anchor`.

## Mechanical/LLM split (honesty law)

Adapters are deterministic and never guess: ambiguous basenames (cross-side
twins), contextless bare lines, unbalanced-brace cross-products, and
prose-only findings land in `needs_llm_pass` / zero-member state instead of
fabricated paths. See `LLM-PASS.md` for the stage-2 operator work orders.

## Consumers

`bench/score-audit.php` reads a truth payload (this shape) and a phpdup `--json`
report; clusters and findings are linked by member overlap ONLY — cluster ids are
display-only, never match keys. The matching predicate mirrors
`Phpdup\Testing\BenchmarkScoreCalculator` (private there, re-derived locally in
`score-audit.php`): two members match when their files are equal AND BOTH
endpoints lie within ±`LINE_TOLERANCE` lines (2 — BenchmarkScoreCalculator.php:44;
`auditWithinTolerance()`, score-audit.php:103), and the link test is the
one-to-one tolerance-Kuhn maximum. The retired `floor(line/tol)` bucketing is
NOT used — it forgave 1-line parity errors while rejecting genuine ±2 shifts,
and quantized keys re-introduced straddle loss and inflation
(score-audit.php:13–16; BenchmarkScoreCalculator.php:31–33).

Obligation and admission gates, as the live scorer computes them: a member
creates a recall obligation only when `verified` is not `false`
(verified:false = truth-side path error at the scan pin — excluded from every
denominator, reported as a truth gap; score-audit.php:292–295), and RECALL is
ranged-only — a cluster merely touching a cited file is a file-level graze in
its own population. A ranged finding is detected when the tolerance-Kuhn
match reaches k, where k = ceil(n/2) for n ≥ 6 admitted ranged-unique members,
else max(1, min(2, n)) (score-audit.php:335).

Posture divergence (PD-BENCH-10 / once-204, stated rule once-S193): this k is
DELIBERATELY laxer than the synthetic bench's detection floor — `bench/score.php`
certifies a planted family only at ≥ `OVERLAP_FLOOR` = 60% one-to-one member
matches (BenchmarkScoreCalculator.php:45) — so audit recall and bench recall are
NOT comparable figures; cite each with its posture. Both postures are printed on
every run by the score-audit.md header `- rule:` / `- posture:` bullets
(score-audit.php:575–576) and argued in its file docblock.

The report's `schema_version` must carry the same major as
`JsonSchemaSpec::SCHEMA_VERSION` (hard error, exit 2); a differing minor only
warns and continues — N/N−1 bump survival (score-audit.php:222–231).

## FUTURE (reserved, f15 §7)

A `scope` field (`"php" | "template" | "sql" | "config"`) is reserved on member
records for the wave-3 template/SQL truth split. Additive — stays audit-truth/1.
