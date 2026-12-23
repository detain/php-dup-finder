# ADR 0004 — Agent tool surface on the HTTP server (item 8.3)

**Status**: accepted
**Date**: 2026-11

## Context

Item 8.3 of `docs/old/improve_logic.md` asks for "MCP tools for agents": give
an agent phpdup **as tools on top of the existing `phpdup serve`** —
*find clones of this function, list twins of this directory, census
this idiom, list re-implementations of this helper* — so the agent
starts "from complete recall instead of grep samples". The research
filing for this item ([f14] in `docs/old/improve_logic_info.md`)
additionally proposed a standalone stdio `phpdup mcp` command and a
parameter allow-list for the `analyze` tool; both are adjudicated below.

The server substrate predates the tool surface: `ServeCommand` opens
a serial accept loop over `Application::handle()`, whose allow-list
was the fixed set of serving method+path pairs with no agent route
among them, and `JobQueue` deliberately retains
only a **summary** per job ("never the full JsonReporter output",
JobQueue.php docblock). `Application::buildSummary()` discards the
decoded report after ack. Nothing on the server today can answer
"which cluster contains `lib2/pricing.php:11`?" — the raw report
bytes are simply not kept in memory.

## Decision

**HTTP JSON-RPC on the existing serve, armed by `--mcp`.** A new
`POST /mcp` route on `Application` speaks minimal MCP: `initialize`,
`ping`, `tools/list`, `tools/call`, and `notifications/*` (answered
`202`). The four letter-tools ship as `find_clones`,
`twins_of_directory`, `census_idiom`, `reimplementations_of_helper`,
plus `analyze` and `job_status` passthroughs so a session is
self-contained. Two adjudications frame the shape:

- **Transport.** The letter says "on top of the existing
  `phpdup serve`", which governs over [f14]'s standalone stdio
  command. A stdio MCP shim is a pure transport adapter over the same
  request handler and remains open as a future leg; nothing in
  `ToolServer` is HTTP-specific except the envelope mapper.
- **Recall substrate.** A new `ReportIndex` (`src/Server/`) retains a
  **reduced projection** of each completed job at the two decode
  seams (`Application` inline ack; async result-file reconcile):
  per-cluster rows with `id, kind, exact, similarity, impact,
  signature, pattern_tags, members[{file,start,end,kind,namespace,
  class,name}]`, plus `symbol-pair-*` architectural findings, and the
  optional `summary.idiom_census` / `summary.rollups` blocks when the
  producing run armed them. Caps mirror the queue's discipline:
  100 jobs, 5 000 clusters per job (lowest-impact tail trimmed,
  `meta.truncated` visible to the caller), one-hour TTL — and a
  lazy re-retain path reads the disk result file back when a job's
  index entry was evicted but its result file survives.

`--mcp` is **off by default** and off means byte-identical: the
server's route allow-list grows only under the flag, and an unarmed
`POST /mcp` falls through to the exact `404 {"error":"unknown
route"}` body every unknown route already returns.

The tool surface is **read-only**. The letter names four queries and
no mutations; `tools/call` with any other name answers the JSON-RPC
`-32602` unknown-tool error. Refactor application (`--apply`) stays
what it has always been: a deliberate CLI act under the existing
WindowApplyRefusal safety law, never an agent-callable tool.

## Schema posture (why no version bump)

Tool-result payloads are a **query layer over** the report, not the
schema-versioned report envelope itself: no `JsonReporter` or
`JsonSchemaSpec` code path moves a byte, no cluster or summary key in
the versioned report changes shape, and all three golden snapshots
stay frozen at their program authority hashes. `JsonSchemaSpec::
SCHEMA_VERSION` is therefore untouched and no golden regeneration is
owed. If a future leg reshapes the report itself, the existing
schema-bump ritual applies unchanged; this ADR grants no exemption.

## Deferred / silent-doc choices

Recorded here because the letter is silent:

- **Parameter allow-list** ([f14]). `tools/analyze` accepts exactly
  the same body fields as `POST /analyze` — `paths[]` plus optional
  `exact_only` — and inherits its gates verbatim: relative-only
  paths confined to `--serve-root`, the `REFUSED_PAYLOAD_KEYS`
  posture, and the workerless `503` refusal. A wider flag surface
  (arming `--rollups`, `--idiom-census`, `--symbols` through the
  tool) is deferred: `Application::buildAnalyzeConfig()` composes
  `Config::defaults()` only, so today every tool query against a
  served job lands on the fallback path. The producer legs of
  `twins_of_directory` / `census_idiom` /
  `reimplementations_of_helper` are implemented and will upgrade
  automatically the moment a retained payload carries
  `summary.rollups` / `summary.idiom_census` / `symbol-pair-*`
  findings (reachable now via `phpdup analyze` + the disk-result
  lazy re-retain, and later via an armed serve config).
- **`blocked_on` annotations** ([f14] risk "false authority"). Moot
  as specified — every named producer (2.2 corpus rollups, 3.1 idiom
  census, 3.2/3.4 symbol surfaces) has landed in the execution
  program. The honest-result guard ships in its place: every
  tool-result body carries `source` (`corpus_rollups`,
  `cluster-cooccurrence-fallback`, `idiom_census`,
  `pattern-tags-fallback`, `symbol_findings+name-cohort`,
  `name-cohort-fallback`, `report_index`) plus
  `missing_producers[]` and a human-readable note whenever a
  fallback served the query. An agent can never mistake
  cluster-co-occurrence pairs for coverage-weighted twin pairs.
- **Job-id guard.** Query tools take the hex16 job id; unknown,
  expired, or never-completed ids answer an MCP **error result**
  (`isError: true`) whose text tells the caller to re-run
  `analyze` — protocol-level recovery, not a JSON-RPC fault.
- **Protocol version.** `initialize` pins `2025-06-18`,
  `tools.listChanged: false`, `serverInfo.name: phpdup-serve`. Notifications are
  answered `202 Accepted` with no body and no content-type header, as
  the Streamable-HTTP binding mandates (amended r1: the first shipping
  cut answered `204`; the binding prescribes `202` and strict clients
  may check it — corrected rather than documented around).

## Consequences

- Two new server classes (`ReportIndex`, `ToolServer`), one new
  constructor parameter (`$mcpTools`) on `Application`, one new
  flag (`--mcp`) on `serve`, one new route row in docs/SERVER.md and
  docs/CLI.md. Existing request/response behavior is untouched when
  the flag is off.
- Bearer-token and origin-trust gates run **before** routing, so
  `/mcp` inherits the full existing security posture; the tool
  layer adds no new path-ingestion surface (query paths are matched
  against retained data only; `analyze` paths go through
  `enqueueJob`).
- Memory: at most 100 reduced projections per server process, each
  strictly smaller than its report (pairs/holes/template/evidence
  bytes are never retained). The counter `evictions()` exists so
  tests and operators can see churn.
- Agent ergonomics gain the letter's promise: one admitted job is
  enough to answer clone/twin/census/re-implementation queries
  across its whole report — complete recall, no grep sampling.

## Follow-ups

- **2026-12 — HTTP transport consolidation roadmap**
  (`php-dup-finder-once-143`; raiser family: the UP-09…UP-15 scout
  notes' transport half + `LEG-09`). Six arms still re-implement
  transport mechanics that `src/Util/Http.php` already owns with
  deadline-honest semantics — the class was born from the pre-base
  once-S89 ML-twins fold (`12d837b`, finding `once-112`) and carries
  the once-115/once-189 total-deadline doctrine on its face:

  1. **Server keep-alive parsing** — `ServeCommand`'s hand-rolled
     HTTP/1.1 admission loop (`headerEnd`, `contentLengths`, the
     first-byte-vs-read timeout pair) — UP-15's server side.
  2. **Framed worker server** — `AnalysisWorker`'s Unix-socket
     request-line loop over `Framing::readLineBounded` — UP-15.
  3.–4. **Twin pipeline drivers** — `Application` and `AnalysisWorker`
     each inline the Scanning→Preprocess→Cluster→Refactor drive,
     already diverged on cache posture — `LEG-09` / `once-191 (f191)`.
  5.–6. **Update transport twins** — `UpdateCommand::fetchJson` and
     `UpdateCommand::downloadFile`/`pipeStream` — moved onto the
     shared `Util/Http` deadline doors in the `once-110 (f110)` era
     (once-S43, `cd47047`), yet still opening their own stream
     contexts.

  **Destination shape:** one in-app `Util/Http` home — client legs via
  a GET arm + write-callback cap (UP-12's near-term leg), the server
  mechanics (header admission, bounded read, framed loop) as its
  server-side siblings (UP-15's donor note). Cap and pin policies
  stay caller-injected and the SSRF doors stay app-side, exactly
  today's split; the family-side hosts (sugar-core `Util/Http`, a
  `sugar-http-server` library) remain UP-12(b)/UP-15 proposals, and
  the security surfaces are explicitly not to be unified by
  copy-paste. The consolidation pattern is already twice proven in
  this program: the `f110` twins landed on `Util/Http` (once-S43,
  `cd47047`) and the `f230` store-writer twins landed on
  `src/Util/AtomicFileWriter` (once-S108, `2205222`).

  **Roadmap only:** no code moves with this entry — the driver fold
  rides `f191` and the server-leg consolidation rides future work.
  Posture per UP-15: the shipped server stacks are correct and
  self-contained, so nothing blocks; this row exists so the next
  fork of these stacks lands on one home instead of nine.
