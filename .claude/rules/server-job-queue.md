---
paths:
  - src/Server/**
  - tests/Unit/Server/**
---

# Server job queue

- `JobQueue` is bounded: `MAX_JOBS` (100) is a hard ceiling + `JOB_TTL_SECONDS` (3600) TTL on completed/failed jobs. Keep both as `public const` so `Application` and tests can reference them.
- `evictStale()` runs ahead of every queue operation that mutates or sweeps (`enqueue`, `markRunning`, `markCompleted`, `markFailed`, `dequeue`, `ack`, `nack`, `list`); it purges only TTL-expired `STATUS_COMPLETED`/`STATUS_FAILED` rows. TTL purges are time-based expiry, not capacity displacement — they are never eviction-ledger events.
- At `MAX_JOBS` capacity `enqueue()` calls `makeRoomAtCap()`, whose victim is picked by `oldestEvictable()` — the eviction ladder runs by class preference: oldest terminal row first (aged by `completed_at`, falling back to `created_at`), then oldest pending, and only when every row is live work the oldest running job. The historic single-victim posture (only terminal rows were ever displaced; pending/running were never auto-evicted and the queue appended past the cap) is gone — it let a flood grow the queue unboundedly (once-002 hard ceiling, closed by the bounded-ceiling redesign in `7bc8a30`).
- Every capacity displacement is visible: the admitting request's response carries the displaced ids via `lastEvictions()`, polling an evicted id explains the eviction through `evictionNote()` (the HTTP layer surfaces it in the 404 body), and the bounded `evictions()` ledger (oldest note first, ring-capped at `MAX_EVICTION_NOTES`) archives recent displacements. Unknown ids and TTL purges keep the plain not-found story.
- Raw payloads are never retained: `enqueue()` reduces each to a `{digest, bytes}` descriptor — the SHA-256 of the wire frame (the exact bytes the async dispatch leg writes to the worker socket, serialized in insertion order so the digest is key-order sensitive) plus its length. Anything needing payload contents after admission must snapshot at dispatch time; `payloadDigest()` lets a result writer prove the frame it ran matches the descriptor the queue kept.
- Store result **summaries only** — `markCompleted()` receives `{files, blocks, clusters, config}` built by `Application::buildSummary()` from the decoded `JsonReporter` payload; never store the full report.
- Use the `now()` clock seam (`protected`, `microtime(true)`) for time — override it in tests to exercise TTL eviction deterministically; do not call `microtime()`/`time()` directly inside queue logic.
- `JobQueue::cleanup()` force-evicts all terminal jobs regardless of TTL. It is method-only — there is no `/jobs/cleanup` HTTP route.
- Route surface is the fixed allow-list `ServeCommand::ROUTE_ALLOW_LIST` (method + path-pattern pairs, paths regex-matched): `GET /healthz`, `POST /analyze`, `POST /jobs`, `GET /jobs/[0-9a-f]+`, `GET /api/jobs`, `GET /api/jobs/[0-9a-f]+`, `GET /api/jobs/[0-9a-f]+/result`. The `--mcp` flag arms exactly one extra pair: `ServeCommand::isAllowedRoute()` appends `POST /mcp` only while the JSON-RPC tool surface is live (Application dispatches it only when its `ToolServer` is configured); unarmed, the historic table is byte-identical. `Application` answers each pair separately — a path the route table admits but dispatch does not handle is a bug in one of the two lists.
- Server behaviour is documented in `docs/SERVER.md`; cover queue invariants in `tests/Unit/Server/JobQueueTest.php` and route/summary wiring in `tests/Unit/Server/ApplicationTest.php`.
