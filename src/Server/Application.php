<?php
declare(strict_types=1);

namespace Phpdup\Server;

use JsonException;
use Phpdup\Cli\Config;
use Phpdup\Pipeline\CacheTrustGate;
use Phpdup\Pipeline\PipelineFactory;
use Phpdup\Pipeline\PipelineState;
use Phpdup\Reporting\JsonReporter;
use Phpdup\Util\Json;
use Symfony\Component\Console\Output\NullOutput;

/**
 * HTTP application handler — pure PHP, transport-agnostic.
 *
 * Takes a method+path+body and returns an associative response array
 * `{status, headers, body}`. The serve command wraps this in a
 * stream_socket_server loop; the same Application is testable without
 * any networking stack.
 *
 * Routes:
 *   GET  /healthz               → readiness verdict (once-S91): 200 plain
 *                                 "ok" while this deployment can admit
 *                                 jobs; 503 with a path-free reason line
 *                                 when the async worker is dead or a
 *                                 worker-less deployment 503s POST /jobs
 *   POST /analyze               → run phpdup synchronously on a posted
 *                                 paths[] payload, return JSON report
 *   POST /jobs                  → enqueue an analysis, return job id
 *   GET  /jobs/{id}             → fetch job status / result
 *   GET  /api/jobs              → list all jobs
 *   GET  /api/jobs/{id}         → fetch job status (status-only)
 *   GET  /api/jobs/{id}/result  → fetch job result file
 *   POST /mcp                   → JSON-RPC 2.0 agent tool surface
 *                                 (item 8.3) — armed only via the
 *                                 `mcpTools` constructor flag; unarmed,
 *                                 the route is the ordinary 404.
 *
 * When a worker socket is configured (async mode), POST /jobs dispatches
 * to the background worker and returns 202 immediately. The dispatch only
 * waits for the worker's ACCEPT-ack (shell-032: the worker answers `OK
 * <jobId>` the instant it admits the frame, before running the job), never
 * for the analysis itself — so a job that takes longer than any socket
 * timeout is no longer mistaken for a dispatch failure. A frame that is
 * fully written to a live-but-busy worker (it answers nothing within
 * {@see self::DISPATCH_ACK_TIMEOUT_SECONDS} because it is still running an
 * earlier job) is likewise an admission, not a failure: the request
 * returns 202 and the row honestly stays `pending` (once-002: no false
 * 500 while the worker is alive). The dispatch connection is held open
 * after the exchange, and every status/result read asks it for the
 * worker's terminal event — a late `OK` (buffered admission now running),
 * an `ERR`/`FAIL` frame (failed with the worker's own reason), or the
 * close itself ("the worker ended without publishing a result") — so
 * worker death is an observed fact reported immediately, not a timeout
 * inference. Completion is still primarily the result file appearing:
 * every read first reconciles the queue row against the results
 * directory, transitioning the job to completed the moment its result
 * file is present. The {@see self::ASYNC_RESULT_DEADLINE_SECONDS}
 * absence-deadline remains the backstop for channels that stay open yet
 * silent (a wedged worker). Without a worker socket there are two
 * honest shapes (once-S73, php-dup-finder-once-088): an embedded host
 * that constructs this class sync-only by choice runs each `POST /jobs`
 * inline before answering (the library contract, unchanged), while a
 * `serve` DEPLOYMENT whose worker could not come up REFUSES the route —
 * with {@see self::$refuseJobsWithoutWorker} wired, every job request
 * answers 503 with {@see self::asyncUnavailableError()} before any row
 * is minted. The secret full-pipeline-on-the-request-loop fallback is
 * gone: a shipped phar and a failed startup spawn both land in the
 * loud-refusal shape, never a stall-then-maybe inline run.
 *
 * `GET /healthz` carries that admission verdict (once-S91,
 * php-dup-finder-once-200): it is the READINESS leg, not a process-exists
 * heartbeat. An async deployment reads the same one live-listener question
 * the lifecycle legs already trust ({@see AnalysisWorker::socketHasLiveListener()},
 * a zero-byte silent probe the worker's documented empty-connection posture
 * makes harmless); a dead or never-spawned worker flips it green→red with
 * the honest reason, and the worker-less loud-refusal deployment answers 503
 * with the VERBATIM {@see self::asyncUnavailableError()} sentence its
 * `POST /jobs` carries, so the two routes can never disagree to monitoring.
 * Details in {@see self::readiness()}.
 *
 * Queue-capacity admissions (once-002): at {@see JobQueue::MAX_JOBS}
 * the queue evicts the oldest row (terminal first, then pending, then
 * running) to admit the new job; the dispatch response body carries an
 * `evicted` list naming the displaced ids, and polling an evicted id
 * answers 404 with the eviction note instead of a bare "job not found".
 *
 * Async reclamation (E-08, php-dup-finder-once-025 / once-034): the
 * request-head {@see self::sweepAsyncJobs()} pass makes every route a
 * reclamation beat. Terminal rows older than {@see JobQueue::JOB_TTL_SECONDS}
 * are forgotten, rows past the absence-deadline fail and are forgotten
 * whether or not anyone polls them, landed result files are ingested,
 * and every dropped row's `<id>.json` is unlinked (draining the queue's
 * row→id reclaim ledger, plus a directory scan for files published after
 * their row's eviction) — disk mirrors the queue, and a late poll of a
 * reclaimed job answers the pre-existing honest refusals on every route
 * (see {@see self::getJobResult()}). Capacity displacements reclaim their
 * file on the eviction beat itself ({@see self::absorbQueueEvictions()}).
 *
 * Security notes
 * --------------
 * - All JSON parsing uses {@see JSON_THROW_ON_ERROR} and converts
 *   malformed payloads into a 400 response (no silent fallthrough).
 * - The route table is a fixed allow-list; methods/paths outside the
 *   table return 404 *before* the body is decoded.
 * - {@see Application::MAX_BODY_BYTES} caps decoded JSON to a sane
 *   ceiling so a misbehaving client cannot eat unbounded memory.
 *   ServeCommand applies the matching limit at the HTTP layer.
 * - The transport ceiling behind every request handled here is owned by
 *   `ServeCommand`: an accepted connection rides a TOTAL per-request
 *   deadline anchored at accept, clamping every header/body read window
 *   ({@see \Phpdup\Cli\ServeCommand::CLIENT_REQUEST_DEADLINE_SECONDS},
 *   E-30 php-dup-finder-once-065), so a 1-byte-per-4s dribble can never
 *   hold the serial accept loop past it. A request that reaches
 *   {@see self::handle()} has therefore been fully admitted under that
 *   budget; the async dispatch legs below add their own worker-channel
 *   deadlines on top of it.
 * - When a token is configured, all requests must present a matching
 *   `Authorization: Bearer <token>` header. Missing or mismatched
 *   tokens result in a 401 response.
 * - The shipped `serve` posture is documented-local (once-S71): the
 *   default bind carries no token — an Application built without one
 *   authenticates nothing, and a loopback address confines the network,
 *   not the other users of the machine — so `ServeCommand` prints the
 *   exposure warning at startup and docs/SERVER.md "Security" owns the
 *   full contract. An embedded host that needs authentication supplies
 *   the token here; every route, health probe included, then gates
 *   behind the bearer header.
 * - When {@see $trustedAuthorities} is non-empty — the loopback `serve`
 *   posture once-S42 wires — every request passes the
 *   Host/Origin/Content-Type trust gate ({@see self::requestTrustViolation()}):
 *   a `Host` outside the allow-list (including a missing one, which
 *   HTTP/1.1 forbids a browser to omit) answers 400, an `Origin` that is
 *   not a trusted `http` authority answers 403, and a `POST` whose
 *   `Content-Type` media type is not exactly `application/json`
 *   (including an absent one) answers 415. This is the
 *   php-dup-finder-once-046 fix: a cross-site page can neither ride a
 *   DNS-rebound `Host` into the loopback daemon nor smuggle a
 *   `text/plain` simple-form POST past a JSON endpoint. `ServeCommand`
 *   runs the identical verdict at the HTTP layer before any body byte is
 *   awaited; this class re-runs it as the authoritative gate an embedded
 *   host cannot skip. An Application built without trusted authorities
 *   defers trust to its hosting layer — the {@see $serveRoot} `null`
 *   no-confinement precedent — which is also why a public bind (token
 *   mandated by `--bind-public`) keeps the gate unenforced: no
 *   cross-site form can set the bearer header, and the daemon never
 *   sends CORS, so no foreign origin can read a response body.
 * - The reverse-proxy workflow on a loopback bind (once-S164, NET-02):
 *   {@see $trustedProxies} declares the IP addresses of the operator's
 *   fronting proxies. A request whose TCP peer matches one of them AND
 *   carries an `X-Forwarded-Host` attestation has that attested
 *   authority join the Host/Origin allow-list, and an `https` Origin
 *   naming any listed authority is admitted (the proxy terminated TLS;
 *   the daemon's own wire stays plaintext). The forwarded header is
 *   read ONLY for a declared peer — the same request from any other
 *   origin keeps the existing 400/403 refusals verbatim, and with the
 *   list empty (the default) nothing about the gate's behaviour moves.
 * - Every request-gate refusal writes exactly one audit line to
 *   `error_log` (once-066): `phpdup serve: refusal: <verdict> peer=<peer>`
 *   covering the 401 bearer door and the 400/403/415 trust verdicts
 *   alike. The line carries the verdict token and the TCP peer only —
 *   attempted bearer bytes are never logged — and accepted traffic stays
 *   silent ({@see self::logRefusal()}).
 * - Error sentences never map the filesystem (once-S97,
 *   php-dup-finder-once-122 / NET-11): the 400/500 wire bodies and the
 *   CHANNEL_FAIL job reason carry their sentence with absolute paths
 *   reduced to relative labels by {@see self::redactMessagePaths()} —
 *   one seam, every site — while the un-redacted detail rides
 *   `error_log` (the operator channel `ServeCommand::safeErrorBody()`
 *   and the analysis-failure leg share). The 400 scan-path refusals
 *   echo the CLIENT's own submitted paths ({@see self::scanPathsError()}):
 *   those are not leaks, and the redaction seam is deliberately not
 *   applied to them.
 * - Scanned paths are confined to within {@see $serveRoot} via
 *   realpath canonicalization, for BOTH `POST /analyze` and
 *   `POST /jobs`: payload paths that are non-strings, contain NUL bytes,
 *   are absolute, contain `..`, or resolve outside the root are rejected
 *   with a 400 response before any job is minted. Payloads that set a
 *   {@see self::REFUSED_PAYLOAD_KEYS} field are refused with the same
 *   400-before-mint posture, mirroring the worker's RUN-frame gate.
 *   The optional `exact_only` payload field is shape-gated identically
 *   ({@see self::exactOnlyViolation()}) and, once admitted, selects the
 *   clustering posture on BOTH transports ({@see self::exactOnlyPosture()})
 *   — a sync run and an async job over one payload are the same report,
 *   never a route-dependent coercion (once-065).
 *   In async mode the worker independently re-runs all three gates
 *   ({@see AnalysisWorker}) using the serve root handed to it as a
 *   spawn argument — defence in depth.
 * - Symlink confinement is two-tier (once-S41, php-dup-finder-once-045).
 *   A SUBMITTED path that itself resolves through a symlink outside the
 *   serve root answers the same 400-before-mint above — the realpath()
 *   check resolves every symlink component, so naming the link as the
 *   path cannot smuggle an escape past admission. A symlink NESTED inside
 *   an admitted tree is instead contained by the walk itself (once-S20):
 *   a link whose target resolves outside the scan root (or re-enters it,
 *   or does not resolve) is skipped with a `phpdup: warning:` note and
 *   never scanned. The skip count therefore surfaces on the `scan_notes`
 *   channel — {@see self::buildServeReport()} threads the run's notes
 *   onto the once-S37 Report carrier for both transports; the JSON
 *   `summary.scan_notes` key shipped with the schema-1.8 emit (E2),
 *   so both transports surface the count in the result body too
 *   (once-S37 shared-
 *   resources row). Either tier, content outside the serve root cannot enter a result.
 */
final class Application
{
    /** Hard ceiling on accepted JSON body size (16 MiB). */
    public const MAX_BODY_BYTES = 16 * 1024 * 1024;

    /**
     * Job-payload fields that must never travel on the wire.
     *
     * The list is the single source of truth shared by both admission
     * layers: HTTP `POST /jobs` refuses such payloads with a 400 before
     * minting a job ({@see self::enqueueJob()}) and the worker applies the
     * identical gate to every RUN frame ({@see AnalysisWorker::admitFrame()}).
     * ML-URL admission itself stays on the CLI/config path behind
     * MlClient::isAllowedUrl()'s fail-closed validation gate.
     *
     * once-S99 (php-dup-finder-once-211 / PLUG-04): the roster is now the
     * WHOLE inert-key family, not just its founding member. The wire
     * consumes exactly `paths` + the optional `exact_only` posture key;
     * every other root-config key (ConfigLoader::KNOWN_KEYS minus `paths`)
     * evaporated silently after a green 202 — the vehicle docs/CLI.md's
     * own loud-refusal lesson names. A client that believed it set plugins,
     * a cache dir, or --apply on a job got a report that quietly meant
     * something else. The family is refused with the existing grammar at
     * both layers instead; `tests/Unit/Server/ApplicationTest.php` pins
     * roster ≡ KNOWN_KEYS ∖ {paths} mechanically, mirroring the
     * per-directory totality belt (ConfigLoader::REFUSED_PER_DIRECTORY +
     * PerDirOverrideBeltTest), so a future config key cannot join the
     * silent family without a roster decision failing the suite.
     * `POST /analyze` is the disclosed NOT-yet-gated leg (this step's lock
     * is the roster): it keeps decoding `paths`/`exact_only` and ignoring
     * the rest — recorded in docs/PLUGINS.md §"serve wire contract".
     */
    public const REFUSED_PAYLOAD_KEYS = [
        // Founding member (pre-S99 roster): the ML endpoint family must
        // never be pointed at a remote by a job payload. All three keys
        // stay fully functional in root config / CLI — the refusal is
        // wire-scoped, not feature-scoped.
        'ml_pair_url', 'ml_pair_threshold', 'ml_pair_allow_private',
        // Audit/LLM endpoint family (root-config-armed; never wire-armed).
        'llm_url', 'llm_model', 'llm_max_findings', 'llm_allow_private',
        // Trust-boundary keys: plugin class loaders, cache/output/dangerous
        // write targets, the suppression register (shell-S22 family).
        'normalization', 'cache_dir', 'report', 'baseline', 'baseline_out',
        'diff_base', 'apply', 'apply_dir', 'accepted', 'debug_log',
        // once-S199 (php-dup-finder-once-227): apply_dir joins the family
        // beside 'apply' — a job payload must never relocate the server's
        // write root. The mechanical roster law above (≡ KNOWN_KEYS ∖
        // {paths}) demanded the same change in the same commit: the flag
        // and file key stay fully functional off-wire.
        // Scan-shape and admission-posture keys (root/CLI/override-chosen).
        'exclude', 'exclude_reset', 'kinds', 'honor_gitignore',
        'low_memory', 'optional_blocks',
        // shell-S45 (once-S99 totality-law payment): the admission ceiling
        // is root-only run posture — deliberately not a payload knob. A
        // client must never raise the server's scan ceiling over the wire.
        'max_file_size',
        // Extraction thresholds (inert by design: the wire run builds
        // Config::defaults($paths)). NB: a config key arriving on HEAD's
        // KNOWN_KEYS must join this roster in the same change — the belt
        // test fails loudly until it does (wire decision owed, once-S99).
        'min_block_size', 'max_block_size', 'max_ted_size',
        'max_hole_coverage', 'window_oversized',
        // Clustering/scoring stances chosen once per run.
        'normalization_mode', 'similarity_threshold', 'tree_threshold',
        'min_cluster_impact', 'max_df', 'ngram_size', 'scorer',
        'ir_threshold', 'fingerprint_id_mode', 'db_aware',
        'trinity_collapse', 'db_symbols', 'ted_weights', 'scope',
        'score_mode', 'lsh_tier', 'symbols_forced', 'candidate_budget',
        'candidate_mass_filter',
        // Run posture / ordering.
        'parallelism', 'workers', 'incremental', 'lazy_ast', 'sort',
        // sh-26 (shell-028): the serve cache posture is the SERVER's
        // stance — armed from the daemon's root config, never from a
        // client frame. A payload could otherwise flip the operator's
        // trust decision (cache writes into the daemon's directory) one
        // job at a time.
        'serve_use_cache',
        // Demand-armed census/report passives.
        'idiom_mining', 'helper_adoption', 'call_sequence',
        'literal_census', 'drift_flags', 'history',
        'history_window_months', 'corpus_rollups', 'themes',
        'scope_labels', 'fail_on_impact', 'max_clusters',
    ];

    /**
     * Serial worker count for the synchronous `/analyze` (and worker-less
     * `/jobs`) pipeline (shell-032).
     *
     * The serve process handles requests serially; running the analysis
     * "auto" would spawn `detectCpuCount()` forked children for EVERY
     * request — a fork storm on a many-core box (a 64-core machine forked
     * 64 children to scan a handful of posted paths). Forcing the sync path
     * to a single worker keeps small payloads cheap while producing a
     * byte-identical report; an operator who wants parallel analysis on the
     * sync route opts in with `--serve-workers N` (still clamped by the
     * shell-S10 `WorkerPool::clampWorkers()` ceiling). The async worker
     * keeps its own auto-parallelism because it runs one job at a time in a
     * dedicated background process, so its fan-out is not a per-request cost.
     */
    public const SERVE_WORKERS_SERIAL = 1;

    /**
     * Absence-deadline backstop for an async job's result file (shell-032,
     * lane choice pinned: deadline over relying solely on an ERR frame).
     *
     * After the worker's accept-ack the server never blocks on the
     * analysis; completion is the result file appearing. A worker that
     * crashes mid-job leaves no file — its held dispatch channel reports
     * the death (EOF) or failure (ERR frame) on the very next status read,
     * so a dead worker is no longer a timeout story. This window only
     * backstops channels that stay open yet silent (a wedged worker) and
     * rows whose channel was never observable (e.g. dispatched before the
     * app could keep it): a still-live row whose result has not shown up
     * within it is honestly failed. 300 s is generous enough that a
     * slow-but-successful analysis on a large fixture corpus is never
     * mistaken for a dead worker, yet bounded so a wedged one does not
     * linger as "running" forever. Tests shrink it via
     * {@see self::$asyncResultDeadlineSeconds}.
     */
    public const ASYNC_RESULT_DEADLINE_SECONDS = 300;

    /**
     * Bound on how long the dispatcher waits for the worker's ACCEPT-ack
     * (shell-032). The ack is written the instant the frame is admitted, so
     * this bounds a wedged socket — not the analysis. A second or two is
     * ample; the whole point of the change is that this number no longer
     * caps how long a job may run. As of once-002 it does not decide
     * failure either: a frame fully written to a live listener that has not
     * answered inside this window is a BUFFERED admission (the worker is
     * busy behind an earlier job), not a dispatch failure — only the
     * exchange itself being unable to complete (connect refused, a frame
     * the deadline could not finish, hang-up without any reply) rejects.
     * As of once-S18 the window covers the WHOLE exchange: it is armed on
     * the socket before the frame's first byte goes out (the connect cap
     * is a separate 1s) and a short write to a slow reader resumes under
     * the same deadline instead of refusing a live worker. As of shell-S05
     * (php-dup-finder-shell-003) every write attempt is additionally gated
     * on a select-writability slice, so the bound is enforced by select's
     * own microsecond wait and never relies on an in-kernel send choosing
     * to return. Tests shrink
     * it via {@see self::$dispatchAckTimeoutSeconds}.
     */
    public const DISPATCH_ACK_TIMEOUT_SECONDS = 5;

    /**
     * Bound on how long any SINGLE socket operation of the dispatch ack is
     * armed for (once-S18). PHP's streams honour an armed timeout by
     * RETURNING — a short write, a timed-out read — which is precisely what
     * lets {@see writeFrameUnderDeadline()} resume and the exchange re-check
     * its wall-clock deadline instead of parking in one unbounded kernel
     * wait. As of shell-S05 the same slice also bounds the writability
     * gate's {@see socketWritable()} select before each write — one
     * subdivision shared by both directions. Slices never extend the
     * window: they only subdivide it.
     */
    private const ACK_ARM_SLICE_SECONDS = 0.5;

    /**
     * @param JobQueue       $queue         Job queue used by the /jobs routes.
     * @param string|null    $serveRoot     Absolute path to which scanning is confined.
     * @param string|null    $token         Bearer token required for all requests when set.
     * @param string|null    $workerSocket  Path to the Unix socket for async job dispatch.
     * @param string|null    $resultDir     Directory where result files are written by the worker.
     * @param bool           $useCache      Sync-pipeline cache posture (shell-032); default false
     *                                      preserves the historic no-cache serve behaviour,
     *                                      surfaced as the `--serve-cache` flag.
     * @param int            $serveWorkers  Sync-pipeline worker count (shell-032); default
     *                                      {@see self::SERVE_WORKERS_SERIAL} (serial), opt up
     *                                      with `--serve-workers`.
     * @param list<string>   $trustedAuthorities
     *                                      Lowercase Host authorities accepted by the
     *                                      request-trust gate (once-046); empty (default)
     *                                      means trust is deferred to the caller's HTTP
     *                                      layer — the `serve` command fills this in for
     *                                      every loopback bind via
     *                                      {@see self::loopbackAuthorities()}.
     * @param bool           $refuseJobsWithoutWorker
     *                                      once-S73 (php-dup-finder-once-088): when
     *                                      true and no worker socket is configured,
     *                                      `POST /jobs` answers the loud 503 refusal
     *                                      ({@see self::asyncUnavailableError()})
     *                                      instead of running the full pipeline
     *                                      inline on the request loop. `ServeCommand`
     *                                      sets it for every worker-less deployment;
     *                                      the default false keeps an embedded host
     *                                      that deliberately builds a sync-only
     *                                      Application in charge of its own choice.
     * @param bool           $mcpTools     item 8.3 (docs/adr/0004-agent-tool-surface.md):
     *                                      when true, arms the `POST /mcp` JSON-RPC
     *                                      agent tool surface (ReportIndex retention +
     *                                      ToolServer behind the same bearer/trust
     *                                      gates). Default false keeps the historic
     *                                      route table byte-identical — an unarmed
     *                                      server answers `/mcp` with the ordinary
     *                                      `unknown route` 404.
     * @param list<string>   $trustedProxies
     *                                      once-S164 (NET-02): normalized IP
     *                                      addresses of the operator's fronting
     *                                      reverse proxies. When non-empty AND a
     *                                      request's TCP peer matches one of them,
     *                                      that peer's `X-Forwarded-Host`
     *                                      attestation joins the trust gate's
     *                                      authority list and an `https` Origin
     *                                      naming any listed authority is admitted
     *                                      (TLS terminated upstream). Default empty
     *                                      — forwarded headers are never read and
     *                                      the Host/Origin refusals stand exactly
     *                                      as before the flag existed. Surfaced as
     *                                      `serve`'s `--trusted-proxy` option,
     *                                      startup-validated by
     *                                      {@see \Phpdup\Cli\ServeCommand::parseTrustedProxies()}.
     */
    public function __construct(
        private readonly JobQueue $queue = new JobQueue(),
        private readonly ?string $serveRoot = null,
        private readonly ?string $token = null,
        private readonly ?string $workerSocket = null,
        private readonly ?string $resultDir = null,
        private readonly bool $useCache = false,
        private readonly int $serveWorkers = self::SERVE_WORKERS_SERIAL,
        private readonly array $trustedAuthorities = [],
        private readonly bool $refuseJobsWithoutWorker = false,
        private readonly bool $mcpTools = false,
        private readonly array $trustedProxies = [],
    ) {
        // Item 8.3: the agent tool surface is opt-in and stateless by
        // default — unarmed (the historic posture) every byte below stays
        // null and the route table is untouched. When armed, one index +
        // one server per process, sharing this Application's queue.
        if ($mcpTools) {
            $this->reportIndex = new ReportIndex();
            $this->toolServer = new ToolServer(
                $this->reportIndex,
                function (array $paths, bool $exactOnly): array {
                    $payload = ['paths' => $paths];
                    if ($exactOnly) {
                        $payload['exact_only'] = true;
                    }
                    /** @var array{status: int, headers: array<string, string>, body: string} $response */
                    $response = $this->enqueueJob($payload);
                    return ['status' => $response['status'], 'body' => $response['body']];
                },
                function (string $jobId): ?array {
                    $this->reconcileAsyncResult($jobId);
                    return $this->queue->get($jobId);
                },
                $this->resultDir === null ? null : function (string $jobId): ?array {
                    $file = $this->resultDir . '/' . $jobId . '.json';
                    if (!is_file($file)) {
                        return null;
                    }
                    $content = @file_get_contents($file);
                    if ($content === false) {
                        return null;
                    }
                    try {
                        $decoded = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
                    } catch (JsonException) {
                        return null;
                    }
                    return is_array($decoded) ? $decoded : null;
                }
            );
        }
    }

    /**
     * Test seam for the async accept-ack exchange (shell-032): null performs
     * the real socket handshake against {@see $workerSocket}; a probe returns
     * the worker's first reply line (the trimmed accept-ack, a `FAIL …`, or
     * null for an unreachable/timed-out socket) so the ack parsing, the
     * accepted/rejected verdict and every queue transition below run
     * unseamed — only the kernel socket I/O, which a single-threaded unit
     * cannot reproduce the async ordering of, is replaced. Mirrors how
     * ServeCommand seams its read deadlines (the per-read windows and the
     * total request budget, E-30) rather than its parsing.
     *
     * @var (callable(string, string): (?string))|null
     */
    public $workerAckProbe = null;

    /**
     * Test seam for the async absence-deadline in seconds (shell-032): null
     * uses {@see self::ASYNC_RESULT_DEADLINE_SECONDS}; a probe (0 or a tiny
     * window) lets units pin the crashed-worker FAILED leg without a wall
     * clock wait. Only the number is seamed; the deadline comparison and the
     * file-absence verdict run unseamed.
     */
    public ?int $asyncResultDeadlineSeconds = null;

    /**
     * Test seam for the reconcile clock (shell-032): null uses
     * `microtime(true)`; a probe returns a fixed/advanced timestamp so the
     * deadline legs are deterministic. Only the timestamp read is seamed; the
     * elapsed comparison, result-file lookup and queue writes run unseamed.
     *
     * @var (callable(): float)|null
     */
    public $asyncClock = null;

    /**
     * Test seam for the accept-ack window in seconds (once-002, mirrors
     * {@see $asyncResultDeadlineSeconds}): null uses
     * {@see self::DISPATCH_ACK_TIMEOUT_SECONDS}. Only the number is seamed;
     * the buffered-vs-rejected verdict it feeds runs unseamed, so units can
     * drive the real socket legs (held channel, EOF observation) without a
     * wall-clock penalty.
     */
    public ?int $dispatchAckTimeoutSeconds = null;

    /**
     * Test seam for the held dispatch channel's follow-up event (once-002):
     * null reads the real channel registered by {@see exchangeAck()}; a
     * probe feeds the verdict (`['kind' => 'ack'|'still'|'fail'|'gone',
     * 'reason' => string]`, null = no event source) so the buffered→running
     * transition, the ERR/gone failure legs and their queue writes run
     * unseamed — only which event the kernel socket would show is replaced.
     *
     * @var (callable(string, string): (?array{kind:string, reason?:string}))|null
     */
    public $workerChannelProbe = null;

    /** @var array<string, float> dispatch timestamp per async job id, for the absence-deadline. */
    private array $asyncDispatchedAt = [];

    /**
     * @var array<string, true> ids whose async state was reconciled during
     *      the CURRENT request cycle (E-08 one-observation law): the
     *      request-head sweep reconciles every live row, and the route legs
     *      must not observe the same channel twice in one request — a
     *      second read would consume the terminal-event evidence that
     *      belongs to the NEXT observation cycle, turning the once-S02
     *      late-ack "evidence of life" into a same-request timeout lie.
     */
    private array $asyncObservedJobs = [];

    /**
     * @var array<string, resource> kept-open dispatch channels per live
     *      async job (once-002): after the frame is fully written the
     *      connection stays registered non-blocking, so status reads can
     *      observe the worker's terminal frames (OK/ERR/FAIL) or its close.
     */
    private array $asyncChannels = [];

    /**
     * Retained-report index behind the armed agent tool surface
     * (item 8.3); null while unarmed — every read site is `?->`.
     */
    private ?ReportIndex $reportIndex = null;

    /**
     * JSON-RPC tool surface for `POST /mcp` (item 8.3); null while unarmed,
     * which keeps the route table byte-identical to the historic server.
     */
    private ?ToolServer $toolServer = null;

    /**
     * sh-26 (shell-028): counter seam — one increment per allocator-reclaim
     * beat run after a pipeline-entered analysis. Tests pin the cadence;
     * production never reads it.
     */
    public int $analyzeGcBeats = 0;

    /** Three-way dispatch verdict for {@see dispatchToWorker()}. */
    private const DISPATCH_ACCEPTED = 'accepted';
    private const DISPATCH_BUFFERED = 'buffered';
    private const DISPATCH_REJECTED = 'rejected';

    /** Channel event kinds for {@see asyncChannelEvent()}. */
    private const CHANNEL_ACK   = 'ack';   // a late accept-ack: buffered admission now running
    private const CHANNEL_STILL = 'still'; // open, nothing readable: the worker is on it
    private const CHANNEL_FAIL  = 'fail';  // ERR/FAIL frame: failed with the worker's reason
    private const CHANNEL_GONE  = 'gone';  // closed without a frame or a result: worker died
    private const CHANNEL_NONE  = 'none';  // no channel for this job (seamed/dev posture)

    /**
     * Public wire entry (once-S195, php-dup-finder-once-222): dispatch one
     * request through the route table, then stamp
     * `X-Content-Type-Options: nosniff` on EVERY response that leaves this
     * application — JSON routes, the readiness plain legs, the bearer 401
     * and the header-optional MCP 202 alike. One choke point means no
     * future route can omit the header by construction; the MCP 202 leg
     * still carries no Content-Type claim (McpToolSurfaceTest's
     * array-not-has-key pin is untouched — nosniff is not a content type).
     * ServeCommand's own pre-body transport refusals (413/400/431 frames
     * it mints before the Application is ever consulted) stay outside this
     * surface, per the step's lock.
     *
     * @param string               $method  HTTP method (GET/POST/…).
     * @param string               $path    Request path (no query string).
     * @param string               $body    Raw request body.
     * @param array<string,string> $headers Request headers (lowercase keys).
     * @param string|null          $peerAddress TCP peer name for the once-S164
     *                                      proxy attestation (raw socket-layer
     *                                      spelling; `ServeCommand` passes it,
     *                                      an embedded transport that cannot
     *                                      name the peer leaves it null and the
     *                                      attestation is then simply impossible).
     * @return array{status:int, headers: array<string,string>, body: string}
     */
    public function handle(
        string $method,
        string $path,
        string $body,
        array $headers = [],
        ?string $peerAddress = null
    ): array {
        // E-08 (php-dup-finder-once-025): reclamation rides the accept
        // loop's own clock. Every request that reaches this wire entry —
        // any route, refused or accepted alike — first sweeps the async
        // state (terminal rows past retention forgotten, wedged rows past
        // the deadline failed, published results ingested, reclaimed rows'
        // result files unlinked), so a client that posts and NEVER polls
        // still gets its job reclaimed on the next beat of the one clock
        // this class keeps. No second timing venue is added: the sweep
        // rides this call site and the existing {@see self::asyncNow()}
        // seam only — no new timer, no usleep, no stream_select.
        $this->sweepAsyncJobs();

        $response = $this->route($method, $path, $body, $headers, $peerAddress);
        $response['headers']['X-Content-Type-Options'] = 'nosniff';

        return $response;
    }

    /**
     * Dispatch a single HTTP request to the appropriate route handler.
     * once-S195: extracted from the old handle() body verbatim — the
     * bearer/trust doors, every route and both MCP literals below are the
     * S18/S91-era arms, unmoved; handle() now owns only the stamp.
     *
     * @param string               $method  HTTP method (GET/POST/…).
     * @param string               $path    Request path (no query string).
     * @param string               $body    Raw request body.
     * @param array<string,string> $headers Request headers (lowercase keys).
     * @param string|null          $peerAddress TCP peer name for the once-S164
     *                                      proxy attestation.
     * @return array{status:int, headers: array<string,string>, body: string}
     */
    private function route(
        string $method,
        string $path,
        string $body,
        array $headers = [],
        ?string $peerAddress = null
    ): array {
        // Bearer token authentication: when a token is configured, every
        // request must present a matching Authorization header.
        if ($this->token !== null) {
            $authHeader = $this->findAuthorizationHeader($headers);
            if (!$this->isValidBearerToken($authHeader)) {
                // once-066: the answer rides the wire, the trace rides the
                // operator channel — and the attempted header NEVER does.
                $this->logRefusal('401 unauthorized', $peerAddress);
                return $this->plain(401, 'Unauthorized');
            }
        }

        // once-046: request trust. With trusted authorities wired (the
        // loopback `serve` posture), a hostile Host — DNS-rebound or
        // otherwise — or a cross-site Origin never reaches a route, and a
        // POST is admitted only as application/json. ServeCommand applies
        // the same verdict pre-body at the HTTP layer; this leg is the
        // authoritative one an embedded host (no ServeCommand in sight)
        // cannot skip. once-S164: the peer address rides through so the
        // declared-proxy attestation is honoured identically here —
        // otherwise a forwarded-Host request accepted at the HTTP door
        // would be refused at this second gate (two doors, one verdict).
        $trust = self::requestTrustViolation(
            $this->trustedAuthorities,
            $method,
            $headers,
            $this->trustedProxies,
            $peerAddress
        );
        if ($trust !== null) {
            // once-066: one audit line per trust refusal, verdict + peer
            // only — the gate never saw a credential worth the name.
            $this->logRefusal(self::trustRefusalVerdict($trust['status']), $peerAddress);
            return $this->json($trust['status'], ['error' => $trust['error']]);
        }

        if ($method === 'GET' && $path === '/healthz') {
            // once-S91 (php-dup-finder-once-200): readiness, not a fixed
            // 200. Behind the bearer/trust doors above (unchanged order —
            // an unauthenticated probe still reads 401, never the probe
            // verdict), the answer mirrors whether THIS process could
            // actually admit a job right now.
            return $this->readiness();
        }
        if ($method === 'POST' && $path === '/analyze') {
            try {
                $payload = $this->jsonBody($body);
            } catch (JsonException $e) {
                return $this->json(400, ['error' => 'invalid JSON: ' . self::redactMessagePaths($e->getMessage())]);
            }
            return $this->runAnalyze($payload);
        }
        if ($method === 'POST' && $path === '/jobs') {
            try {
                $payload = $this->jsonBody($body);
            } catch (JsonException $e) {
                return $this->json(400, ['error' => 'invalid JSON: ' . self::redactMessagePaths($e->getMessage())]);
            }
            return $this->enqueueJob($payload);
        }
        if ($method === 'GET' && preg_match('#^/jobs/([0-9a-f]+)$#', $path, $m) === 1) {
            $this->reconcileAsyncResult($m[1]);
            $job = $this->queue->get($m[1]);
            if ($job === null) {
                return $this->json(404, ['error' => $this->jobGoneReason($m[1])]);
            }
            return $this->json(200, $job);
        }
        // Async API routes. The list leg is an enumeration surface
        // (once-S50, php-dup-finder-once-118): on a tokenless bind it
        // hands every local caller the id of every retained job, and
        // each id opens the result leg below — the server reads that
        // file with its own privileges, so reach into this daemon is
        // read of every result the server uid produced. The startup
        // notice names that consequence verbatim
        // (ServeCommand::tokenlessExposureNotice); gating the list leg
        // behind --serve-root was considered and deliberately NOT
        // taken (docs/SERVER.md, "Security").
        if ($method === 'GET' && $path === '/api/jobs') {
            $this->reconcileAllAsyncResults();
            return $this->json(200, $this->queue->list());
        }
        if ($method === 'GET' && preg_match('#^/api/jobs/([0-9a-f]+)$#', $path, $m) === 1) {
            $this->reconcileAsyncResult($m[1]);
            $status = $this->queue->status($m[1]);
            if ($status === null) {
                return $this->json(404, ['error' => $this->jobGoneReason($m[1])]);
            }
            return $this->json(200, $status);
        }
        if ($method === 'GET' && preg_match('#^/api/jobs/([0-9a-f]+)/result$#', $path, $m) === 1) {
            $this->reconcileAsyncResult($m[1]);
            return $this->getJobResult($m[1]);
        }
        if ($method === 'POST' && $path === '/mcp' && $this->toolServer !== null) {
            // Item 8.3 (docs/adr/0004-agent-tool-surface.md): minimal
            // JSON-RPC 2.0 MCP surface over the retained report data.
            // Bearer + trust gates already passed above — the route sits
            // behind them exactly like /jobs. Unarmed servers never reach
            // this line (toolServer null) and answer the ordinary 404.
            try {
                $rpc = $this->jsonBody($body);
            } catch (JsonException $e) {
                return $this->json(400, ['error' => 'invalid JSON body: ' . self::redactMessagePaths($e->getMessage())]);
            }

            $response = $this->toolServer->request($rpc);
            if ($response['body'] === null) {
                // Notification: 202 Accepted, no body, no content-type
                // claim (Streamable-HTTP binding; r1 m-3/n-1 posture).
                return [
                    'status' => $response['status'],
                    'headers' => [],
                    'body' => '',
                ];
            }

            return [
                'status' => $response['status'],
                'headers' => ['Content-Type' => 'application/json'],
                'body' => $response['body'],
            ];
        }
        return $this->json(404, ['error' => 'unknown route']);
    }

    /**
     * The request-trust authorities wired at construction (once-046).
     * `ServeCommand` consults this for its pre-body HTTP-layer gate so
     * both layers refuse on one verdict list.
     *
     * @return list<string>
     */
    public function trustedAuthorities(): array
    {
        return $this->trustedAuthorities;
    }

    /**
     * Reduce ABSOLUTE PATHS inside an error sentence to relative labels
     * (once-S97, php-dup-finder-once-122 / NET-11, the seam shell-S39
     * draws for the results tree): a raw `/home/…` or `/tmp/…` inside an
     * exception message that reaches the wire maps the server's
     * filesystem to any client. The sentence itself survives — its
     * diagnostic value is the words, not the directories — and every
     * absolute path token collapses to its final component (so
     * `/var/www/secret/Config.php` — quoted or bare — reads `Config.php`
     * and a quoted `"/tmp"` reads `tmp`). Quoted paths
     * (`open failed for "/x/y/z"`) and bare runs of
     * two or more slash-leading components (`failed /x/y/z: no such`)
     * both pass; a short bare token is layout trivia, not a map, and a
     * no-path message is returned byte-identical. This is the wire-shape
     * arm of the posture {@see ServeCommand::safeErrorBody()} and the
     * CHANNEL_FAIL settle share: the un-redacted detail rides
     * `error_log`, never the socket.
     */
    public static function redactMessagePaths(string $message): string
    {
        // Quoted-token arm: `"(/…)"` — the shell S39 error strings and
        // php's own `Failed opening …` shapes quote their paths.
        $quoted = preg_replace_callback(
            '#"(/[^"\\n]*[^"]*)"#',
            static fn(array $m): string => '"' . self::relativeLabel($m[1]) . '"',
            $message
        );
        if ($quoted === null) {
            return 'error detail unavailable';
        }

        // Bare-token arm: a path-like run of at least two slash-leading
        // components, stopping at whitespace, quotes, and the
        // punctuation that ends a path token in prose. The lookbehind
        // keeps scheme authorities (`tcp://`, `http://`) out of the
        // match; the character class excludes `:` so a trailing
        // `:message` or `:line` never rides inside a match.
        $bare = preg_replace_callback(
            '#(?<![\w:/])(/(?:[^\s\\/"\',;:()<>|\[\]{}]+/)+[^\s\\/"\',;:()<>|\[\]{}]+)#',
            static fn(array $m): string => self::relativeLabel($m[0]),
            $quoted
        );
        if ($bare === null) {
            return 'error detail unavailable';
        }

        return $bare;
    }

    /**
     * The relative label for one absolute path: its final component
     * (once-S97). A trailing slash is a separator, not a name; a path
     * that is only separators labels as `root`.
     */
    private static function relativeLabel(string $path): string
    {
        $trimmed = rtrim($path, '/');
        if ($trimmed === '') {
            return 'root';
        }

        $slash = strrpos($trimmed, '/');
        return $slash === false ? $trimmed : substr($trimmed, $slash + 1);
    }

    /**
     * The Host authorities a loopback `serve` bind answers to (once-046).
     *
     * Browsers send the port for every non-default one and write IPv6
     * literals bracketed, so each spelling is offered bare and with the
     * bound port, lowercased and deduplicated. Called by ServeCommand only
     * for a loopback bind; a public bind keeps the trust gate unenforced
     * behind its mandatory bearer token.
     *
     * @return list<string>
     */
    public static function loopbackAuthorities(string $bindHost, int $bindPort): array
    {
        $authorities = [];
        foreach (['localhost', '127.0.0.1', '::1', '[::1]', strtolower($bindHost)] as $name) {
            $authorities[$name] = true;
            $authorities[$name . ':' . $bindPort] = true;
        }

        return array_keys($authorities);
    }

    /**
     * The declared proxy addresses wired at construction (once-S164).
     * `ServeCommand` consults this for its pre-body HTTP-layer gate so
     * both layers attest-or-refuse on one list.
     *
     * @return list<string>
     */
    public function trustedProxies(): array
    {
        return $this->trustedProxies;
    }

    /**
     * Reduce a socket peer name (or a bracketed address) to its bare
     * lowercase IP — the one spelling both the `--trusted-proxy` list
     * and the per-connection peer comparison speak (once-S164).
     * `127.0.0.1:52123` and `[::1]:8080` (the shapes
     * `stream_socket_get_name()` returns) reduce to `127.0.0.1` and
     * `::1`; a bracketed value yields its inside, and anything without
     * exactly one port separator (`::1` itself, or an already-bare
     * list entry) passes through lowercased and trimmed.
     */
    public static function normalizeAddress(string $name): string
    {
        $value = strtolower(trim($name));
        if ($value === '') {
            return '';
        }
        if (str_starts_with($value, '[')) {
            $close = strpos($value, ']');
            return $close === false ? $value : substr($value, 1, $close - 1);
        }
        // An IPv4 peer name is the only unbracketed `ip:port` shape this
        // server's sockets produce — the stream layer brackets IPv6
        // names — so exactly one colon means a trailing port to drop.
        if (substr_count($value, ':') === 1) {
            return substr($value, 0, strrpos($value, ':'));
        }

        return $value;
    }

    /**
     * The front authority a declared proxy attests via `X-Forwarded-Host`
     * (once-S164), normalized to the lowercase authority spelling the
     * Host/Origin legs compare, or null when the request carries no
     * usable attestation. A proxy chain comma-appends upstream values;
     * only the RIGHTMOST token was written by the operator's own (named,
     * therefore trusted) proxy, so that token alone is read — any
     * client-injected left-hand entries are trivia, never authority.
     */
    private static function forwardedHostAttestation(?string $header): ?string
    {
        if ($header === null || trim($header) === '') {
            return null;
        }

        $parts = explode(',', $header);
        $last = trim((string) end($parts));

        return $last === '' ? null : strtolower($last);
    }

    /**
     * Host/Origin/Content-Type trust verdict (once-046), shared by
     * {@see self::handle()} and ServeCommand's pre-body HTTP layer so the
     * two gates refuse identically.
     *
     * The browser threat this closes: the loopback daemon answers ANY
     * Host, and browsers do not isolate 127.0.0.1 — a page at evil.test
     * can (a) DNS-rebind its name to 127.0.0.1, presenting a self-
     * consistent Host and Origin so its fetch both posts and READS the
     * reply, or (b) submit a `text/plain` simple request (form enctype,
     * fetch body) which never triggers a preflight. The Host allow-list
     * rejects (a) at the transport identity itself — after a rebind the
     * request still carries evil.test, never the loopback name; the JSON-
     * only Content-Type shape rejects (b), since the simplest cross-site
     * shapes are form/urlencoded/text-plain. A JSON POST from a cross-
     * origin fetch carries the custom shape a preflight must approve —
     * and the daemon never grants CORS, so no ACAO line exists to
     * approve it.
     *
     * Verdict order is Host (400) → Origin (403) → Content-Type (415).
     * An empty authority list means the hosting layer owns trust (the
     * `serveRoot === null` precedent); with `serve` it is populated only
     * for loopback binds, where the bearer gate is optional and these
     * checks carry the whole defence.
     *
     * Reverse-proxy attestation (once-S164, NET-02): with a non-empty
     * `$trustedProxies` list (the opt-in `--trusted-proxy` flag) and the
     * request's TCP peer matching one of its addresses, the peer's
     * `X-Forwarded-Host` attestation joins the authority list for the
     * Host leg, and the Origin leg then also admits `https` — the proxy
     * terminated TLS and names the deployment's real front. A forwarded
     * header arriving from any other peer is never read: the refusals
     * keep their existing voice, byte-for-byte. That is the whole
     * trust transference — the operator's proxy attests the front host,
     * and only peers the operator named get to speak for it.
     *
     * @param list<string>         $trustedAuthorities Lowercase Host authorities.
     * @param array<string,string> $headers            Request headers (lowercase keys).
     * @param list<string>         $trustedProxies     Normalized proxy peer addresses
     *                                                 whose `X-Forwarded-Host` joins
     *                                                 the authority list (default []:
     *                                                 forwarded headers never read).
     * @param string|null          $peerAddress        Raw TCP peer name as the socket
     *                                                 layer reports it (`ip:port` /
     *                                                 `[ipv6]:port`); null = peer
     *                                                 unknown, attestation impossible.
     * @return array{status:int, error:string}|null null when the request is trusted
     */
    public static function requestTrustViolation(
        array $trustedAuthorities,
        string $method,
        array $headers,
        array $trustedProxies = [],
        ?string $peerAddress = null
    ): ?array {
        if ($trustedAuthorities === []) {
            return null;
        }

        // once-S164 (NET-02): resolve the attestation BEFORE any verdict.
        // The effective authority list is the bound set plus — only for a
        // declared proxy peer carrying X-Forwarded-Host — the attested
        // front. $viaTrustedProxy records that this very request arrived
        // through the named proxy, which is what unlocks the https
        // Origin shape below. Both guards empty-default straight through
        // to today's lists: no flag, no peer, no forwarded line, no
        // behaviour change anywhere.
        $effective = $trustedAuthorities;
        $viaTrustedProxy = false;
        if ($trustedProxies !== [] && $peerAddress !== null
            && in_array(self::normalizeAddress($peerAddress), $trustedProxies, true)) {
            $attested = self::forwardedHostAttestation($headers['x-forwarded-host'] ?? null);
            if ($attested !== null) {
                $effective[] = $attested;
                $viaTrustedProxy = true;
            }
        }

        // HTTP/1.1 requires Host on every request; a browser never omits
        // it, so a missing one is as untrusted as a foreign one.
        $host = isset($headers['host']) ? strtolower(trim($headers['host'])) : '';
        if ($host === '' || !in_array($host, $effective, true)) {
            return ['status' => 400, 'error' => 'Host is not the address this server is bound to'];
        }

        // Origin rides cross-site requests (and every non-GET); it must
        // name a trusted http authority of this very server, which is the
        // same-origin semantics the daemon offers — no CORS line is ever
        // sent, so nothing wider exists. 'null' and foreign names always
        // refuse; `https` refuses too UNLESS this request arrived through
        // a declared proxy's attestation (once-S164), where the https
        // front origin naming any listed authority IS the deployment's
        // own same-origin semantics — TLS lives at the proxy.
        if (isset($headers['origin'])) {
            $origin = strtolower(trim($headers['origin']));
            $pattern = $viaTrustedProxy ? '#^https?://(.+)$#' : '#^http://(.+)$#';
            if (preg_match($pattern, $origin, $m) !== 1
                || !in_array($m[1], $effective, true)) {
                return ['status' => 403, 'error' => 'Origin is not the origin this server answers'];
            }
        }

        // application/json is the only accepted body shape: it is not a
        // simple Content-Type, so a foreign page cannot even deliver it
        // without a preflight the daemon never grants. Absent or any
        // other media type (text/plain form encodings, urlencoded) is
        // refused before the body is read.
        if ($method === 'POST') {
            $contentType = isset($headers['content-type'])
                ? strtolower(trim(explode(';', $headers['content-type'])[0]))
                : '';
            if ($contentType !== 'application/json') {
                return ['status' => 415, 'error' => 'Content-Type must be application/json'];
            }
        }

        return null;
    }

    /**
     * Run the full analysis pipeline against a parsed payload and
     * return the JSON report as an HTTP response array.
     *
     * @param array<string,mixed> $payload Decoded request body.
     * @return array{status:int, headers: array<string,string>, body: string}
     */
    private function runAnalyze(array $payload): array
    {
        // Validate payload shape and serve-root confinement before scanning.
        if (($violation = $this->pathViolation($payload['paths'] ?? null)) !== null) {
            return $violation;
        }
        // once-065: the clustering posture comes from the payload, never a
        // hardcoded force — the same gate+read the worker runs on the frame,
        // so sync and async answers to one payload are the same report.
        if (($violation = self::exactOnlyViolation($payload)) !== null) {
            return $this->json($violation['status'], ['error' => $violation['error']]);
        }
        /** @var list<string> $paths */
        $paths = $payload['paths'];
        try {
            $config = $this->buildAnalyzeConfig($paths);
            // shell-S47 (SEC-RT-05): engine-006 arming parity — analyze has
            // refused poisoned in-root cache reads at its one door since
            // shell-S25; `serve` never armed the gate, so an HTTP-driven
            // scan of a cloned tree could have a committed decoy blob
            // fabricate a duplicate. Same shared decision venue as the CLI
            // (CacheTrustGate::refuseInRootCacheReads — once-061, no second
            // derivation of the predicate anywhere): the buildAnalyzeConfig
            // cacheDir rides Config::defaults, so the request-derived scan
            // root is tested against the daemon's resolve-base — child
            // resolution included, the flag is process-wide and fork
            // children inherit it. The arm is REWRITTEN PER REQUEST (both
            // directions) so no earlier request's posture survives as
            // ambient state. The refusal is silent by design on this
            // channel: the operator's cold-vs-poisoned audit is the report
            // itself, and the wire never learns filesystem layout.
            CacheTrustGate::refuseInRootCacheReads(
                $config,
                useCache: $this->useCache && $config->cacheDir !== '',
                trusted: false,
            );
            $state = new PipelineState($config);
            $out   = new NullOutput();
            // once-S84 (once-191): one shared driver with AnalysisWorker —
            // this was the hand-rolled 4-stage chain duplicated across the
            // two serve legs. Pipeline::run() drains each stage's iter()
            // exactly as the old per-stage ->run() sequence did.
            PipelineFactory::analysisPipeline(
                useCache: $this->useCache,
                exactOnly: self::exactOnlyPosture($payload),
            )->run($state, $out);
            $report = self::buildServeReport($state, $config);
            return $this->json(200, (new JsonReporter())->build($report));
        } catch (\Throwable $e) {
            // once-S97 (php-dup-finder-once-122 / NET-11): the operator
            // channel gets the full detail (class, message, site); the
            // wire gets the sentence with absolute paths reduced to
            // relative labels. One redaction seam, spoken here and at
            // every other wire-error site — never a second taxonomy.
            error_log('phpdup serve: analysis failure: ' . get_class($e) . ': ' . $e->getMessage()
                . ' in ' . $e->getFile() . ':' . $e->getLine());
            return $this->json(500, ['error' => 'internal analysis failure: ' . self::redactMessagePaths($e->getMessage())]);
        } finally {
            // sh-26 (shell-028): allocator reclamation after every request
            // that reached the pipeline. The daemon answers request after
            // request in ONE process; a full analysis cycle mints (and
            // drops) a corpus-sized tree of AST/normalised-node garbage,
            // and PHP's cyclic collector only frees it on its own
            // threshold beats — so without this the daemon's RSS ratchets
            // toward the biggest corpus it ever served. The beat fires
            // exactly when the try was entered (a shape/refusal early
            // return above never pays it); it changes no result byte.
            $this->reclaimAfterAnalyze();
        }
    }

    /**
     * sh-26 (shell-028): one bounded allocator-reclaim beat between
     * served analyses — full cycle collection plus the gc malloc
     * cache trim. Public counter seam (production never reads it):
     * the tests pin the cadence without timing asserts.
     */
    public function reclaimAfterAnalyze(): void
    {
        $this->analyzeGcBeats++;
        \gc_collect_cycles();
        \gc_mem_caches();
    }

    /**
     * Extract the job-row summary from a decoded JsonReporter payload.
     *
     * The counters live in the payload's nested `summary` block
     * ({@see JsonReporter::build()}) — at the root, `files` and `blocks`
     * do not exist at all and `clusters` is the full list of cluster
     * payloads. Reading the root level was the historic
     * php-dup-finder-once-003 bug: every stored summary came back
     * `{0,0,0}` no matter what the analysis found. Both settlement paths
     * — the worker-less `/jobs` ack and the async result-file reconcile —
     * pass through this one helper, so a queue row shows exactly the
     * counters `--json` reports. A mistyped or missing per-key value
     * degrades to an honest zero, never a guess. As a boundary leniency the
     * reader also accepts the legacy FLAT shape (counters at the root, no
     * `summary` block at all) — the shape hand-written settle fakes carry —
     * so a payload parses under either layout; real JsonReporter bytes
     * always nest, and the root-level `clusters` LIST can never leak into
     * the counter read because every leg is `is_int`-gated.
     *
     * Only `files`, `blocks`, `clusters`, and `config` are stored in the
     * job result so the queue stays bounded even for large codebases.
     *
     * @param array<string,mixed>|null $decoded
     * @return array{files:int, blocks:int, clusters:int, config?:mixed}
     */
    private function buildSummary(?array $decoded): array
    {
        if (!is_array($decoded)) {
            return ['files' => 0, 'blocks' => 0, 'clusters' => 0];
        }
        $summary = is_array($decoded['summary'] ?? null) ? $decoded['summary'] : $decoded;
        return [
            'files'    => is_int($summary['files'] ?? null) ? $summary['files'] : 0,
            'blocks'   => is_int($summary['blocks'] ?? null) ? $summary['blocks'] : 0,
            'clusters' => is_int($summary['clusters'] ?? null) ? $summary['clusters'] : 0,
            'config'   => $decoded['config'] ?? null,
        ];
    }

    /**
     * Enqueue a new analysis job and dispatch to worker if available.
     *
     * Payload paths are validated against the serve root *before* a job is
     * minted, so a rejected request leaves the queue untouched. Payloads
     * setting a {@see self::REFUSED_PAYLOAD_KEYS} field are refused with the
     * same 400-before-mint posture (the worker enforces the same gate on the
     * RUN frame; checking it here keeps a client admission failure from
     * surfacing as a dispatch 500 with a job minted in the queue).
     *
     * When a worker socket is configured, the job is dispatched to the
     * background worker and this returns immediately (202 Accepted).
     * When no worker is configured there are two shapes (once-S73,
     * php-dup-finder-once-088): with {@see self::$refuseJobsWithoutWorker}
     * wired — every `serve` deployment whose startup spawn failed, phar
     * included — the route answers 503 with {@see self::asyncUnavailableError()}
     * before any row is minted, never running the pipeline inline on the
     * request loop; an embedded host that left the flag false chose its
     * own sync-inline contract and still gets the 202-after-answer.
     *
     * @param array<string,mixed> $payload
     * @return array{status:int, headers:array<string,string>, body:string}
     */
    private function enqueueJob(array $payload): array
    {
        // once-S73 (php-dup-finder-once-088): the loud refusal door, first
        // thing in the route — before validation, before minting, before
        // any pipeline byte. A worker-less deployment that would otherwise
        // "secretly" run the full analysis inline says so on the wire
        // instead. No queue row, no eviction accounting, no terminal-state
        // claim: this is an admission refusal, the same pre-mint shape the
        // 400 gates above already use, so the S46/S44 job-state taxonomy
        // gains nothing new here.
        if ($this->refuseJobsWithoutWorker && $this->workerSocket === null) {
            return $this->json(503, ['error' => self::asyncUnavailableError()]);
        }

        if (($violation = $this->pathViolation($payload['paths'] ?? null)) !== null) {
            return $violation;
        }

        // Admission mirror of the worker's RUN-frame key gate: a payload that
        // sets a refused field is a client error (400) decided before any job
        // is minted — never a post-dispatch 500 that discards the reason.
        if (($refused = self::refusedPayloadKeys($payload)) !== []) {
            return $this->json(400, ['error' => 'job payload must not set: ' . implode(', ', $refused)]);
        }

        // once-065: the optional posture key is shape-gated with the same
        // 400-before-mint discipline, at both layers (the worker re-checks
        // the RUN frame identically), so a mistyped `exact_only` never
        // becomes a queued row and never silently clusters the wrong way.
        if (($violation = self::exactOnlyViolation($payload)) !== null) {
            return $this->json($violation['status'], ['error' => $violation['error']]);
        }

        // shell-S50 (json-venue consolidation): the wire-encodability gate
        // rides the shared Json::encodeWire() venue and runs BEFORE the
        // branch, on both transports. The async leg already encoded the
        // dispatch frame first so a payload that cannot survive wire
        // encoding fails without minting a job; the sync leg never encoded
        // a frame at all — it minted, and the queue's own digest encode
        // (identical flags, JobQueue::wireFrameJson) discovered the refusal
        // afterwards, into a silent partial descriptor. One gate, one
        // 400-before-mint grammar, no half-minted rows: a payload the strict
        // wire encode refuses (INF/NAN from a `1e400` literal, a cycle, a
        // malformed UTF-8 byte) never becomes a job on either leg.
        // Socketpair Law: the frame carries scalars only — the payload
        // crosses as a JSON string inside `RUN <jobId> <configJson>`.
        try {
            $configJson = Json::encodeWire($payload, JSON_UNESCAPED_SLASHES);
        } catch (JsonException $e) {
            return $this->json(400, ['error' => 'job payload is not wire-encodable: '
                . self::redactMessagePaths($e->getMessage())]);
        }

        if ($this->workerSocket !== null && $this->resultDir !== null) {
            // Async mode: the dispatch frame was encoded above, so a payload
            // that cannot survive wire encoding has already failed without
            // minting a job.
            $id = $this->queue->enqueue($payload);
            $evicted = $this->absorbQueueEvictions();

            $verdict = $this->dispatchToWorker($id, $configJson);
            if ($verdict === self::DISPATCH_REJECTED) {
                $this->queue->markFailed($id, 'failed to dispatch to worker');
                return $this->json(500, $this->withEvictions(
                    ['error' => 'failed to dispatch job to worker'],
                    $evicted
                ));
            }
            if ($verdict === self::DISPATCH_ACCEPTED) {
                // shell-032: the worker's ACCEPT-ack (`OK <id>` written before
                // it runs the pipeline) proves the frame was admitted — it
                // does NOT mean the analysis finished. The job is now running
                // in the background process; its terminal state arrives on
                // later reads via the held channel or the result file, so
                // this request returns 202 without ever blocking on the work.
                $this->queue->markRunning($id);
            }
            // DISPATCH_BUFFERED (once-002): the frame is fully written into a
            // live listener the worker has not reached yet (it is busy behind
            // an earlier job). That is an admission, not a failure — the row
            // honestly stays pending, and the channel reports the worker's
            // OK/FAIL verdict once it reads the frame. Either way record the
            // dispatch instant that anchors the absence-deadline backstop.
            $this->asyncDispatchedAt[$id] = $this->asyncNow();
            return $this->json(202, $this->withEvictions(['job_id' => $id], $evicted));
        }

        // Explicit-sync library posture (flag left false): run analysis
        // inline. The `serve` deployment never reaches this line without a
        // worker — the refusal door above answers it first (once-S73).
        $id = $this->queue->enqueue($payload);
        $evicted = $this->absorbQueueEvictions();
        $this->queue->markRunning($id);
        $result = $this->runAnalyze($payload);
        if ($result['status'] === 200) {
            try {
                $decoded = json_decode($result['body'], true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                $decoded = null;
            }
            $summary = $this->buildSummary($decoded);
            $this->queue->ack($id, $summary);
            // Item 8.3 retention seam (inline leg): the raw report is
            // discarded past this line (buildSummary keeps the reduced
            // row only), so the tool surface takes its projection here.
            $this->reportIndex?->retain($id, is_array($decoded) ? $decoded : null);
        } else {
            $this->queue->markFailed($id, $result['body']);
        }
        return $this->json(202, $this->withEvictions(['job_id' => $id], $evicted));
    }

    /**
     * The one 503 sentence a worker-less `serve` deployment answers every
     * `POST /jobs` with (once-S73, php-dup-finder-once-088). A pure,
     * path-free, byte-stable constant sentence: it names the condition,
     * the consequence (no inline run), and the synchronous way to still
     * get an answer — {@see ServeCommand::asyncJobsRefusedNotice()} is its
     * startup-side twin, and both are quoted verbatim by the docs.
     */
    public static function asyncUnavailableError(): string
    {
        return 'async unavailable: this phpdup serve deployment has no background worker, so POST /jobs is refused instead of running inline; POST /analyze still answers synchronously';
    }

    /**
     * The one 503 sentence the readiness leg answers `GET /healthz` with
     * when an async deployment's worker is gone (once-S91,
     * php-dup-finder-once-200). Path-free and byte-stable like
     * {@see self::asyncUnavailableError()}: it names the condition (no live
     * listener owns the dispatch socket), the consequence (`POST /jobs`
     * dispatches would refuse), and the operator move — the daemon itself
     * spawns its worker only at startup, so restarting the deployment is
     * the recovery. The socket path NEVER rides the wire.
     */
    public static function workerDownReason(): string
    {
        return 'unready: no live process listens on the async dispatch socket, so POST /jobs would refuse to dispatch; restart phpdup serve to bring its worker back up';
    }

    /**
     * `GET /healthz` — the readiness verdict (once-S91,
     * php-dup-finder-once-200; OBS-06's fix). The old fixed 200 conflated
     * "the daemon process is up" with "jobs can run": while a dead worker
     * had every `POST /jobs` dispatching into a refusal, monitoring still
     * saw green. The verdict now mirrors, in the same decision order, what
     * {@see self::enqueueJob()} would actually do with the job it is being
     * asked to admit:
     *
     * 1. Worker-less loud-refusal deployment (`refuseJobsWithoutWorker`,
     *    no socket) — the permanent-503 shape — answers the VERBATIM
     *    {@see self::asyncUnavailableError()} sentence: the two routes can
     *    never disagree about this deployment's async fate.
     * 2. Async admission shape (socket AND result dir configured) — asks
     *    the ONE live-listener question the lifecycle legs already trust
     *    ({@see AnalysisWorker::socketHasLiveListener()}: zero-byte
     *    connect-and-close, harmless against a live worker idle or
     *    mid-job per its documented silent-probe posture; instant on
     *    ECONNREFUSED/ENOENT, bounded by its 1 s connect budget only
     *    against a wedged kernel socket). No listener ⇒ the worker died
     *    (or never bound) ⇒ 503 + {@see self::workerDownReason()}.
     *    A busy worker stays GREEN: its kernel accept queue answers the
     *    connect — readiness says the dispatch channel is live, and the
     *    once-002 buffered-admission contract already promises a
     *    busy-but-live worker admits (202, row pending), never a refusal.
     * 3. Every remaining shape (embedded inline-sync host, the library
     *    contract once-S73 left running `POST /jobs` in-process) is
     *    genuinely ready — this process admits the job itself — and keeps
     *    the historic byte-identical 200 `ok` verdict.
     *
     * No latching: each probe reads the live truth, so the flip back to
     * green on a restarted/rebound worker needs no server-side event, and
     * a stale-leftover name (crashed worker, unlink never ran) reads red
     * exactly when dispatches would fail. The probe is connect-only — it
     * never writes a byte to the worker, so it cannot consume a RUN-frame
     * slot or disturb the held dispatch channels.
     *
     * @return array{status:int, headers: array<string,string>, body: string}
     */
    private function readiness(): array
    {
        if ($this->refuseJobsWithoutWorker && $this->workerSocket === null) {
            return $this->plain(503, self::asyncUnavailableError());
        }

        if ($this->workerSocket !== null && $this->resultDir !== null
            && !AnalysisWorker::socketHasLiveListener($this->workerSocket)) {
            return $this->plain(503, self::workerDownReason());
        }

        return $this->plain(200, 'ok');
    }

    /**
     * Dispatch a job to the background worker via Unix socket.
     *
     * Wire protocol: `RUN <jobId> <configJson>\n` in; the worker answers
     * `OK <jobId>\n` as an ACCEPT-ack the instant it admits the frame
     * (shell-032) — before running the pipeline. This method therefore
     * resolves as soon as the frame's fate is decided: it never waits for
     * (or false-fails) a job that simply takes a while. As of once-002 the
     * verdict is three-way: an immediate accept, a BUFFERED admission
     * (frame fully written to a live listener too busy to answer inside the
     * ack window — an honest 202, row stays pending, the held channel
     * carries the late verdict), or a genuine dispatch rejection (connect
     * refused, a frame the dispatch deadline could not finish — logged by
     * {@see logDispatchRefusal()} — or hang-up without any reply).
     *
     * @return self::DISPATCH_ACCEPTED|self::DISPATCH_BUFFERED|self::DISPATCH_REJECTED
     */
    private function dispatchToWorker(string $jobId, string $configJson): string
    {
        if ($this->workerSocket === null) {
            return self::DISPATCH_REJECTED;
        }

        $ack = $this->exchangeAck($jobId, "RUN {$jobId} {$configJson}\n");
        if ($ack === '') {
            return self::DISPATCH_BUFFERED;
        }

        return is_string($ack) && str_starts_with($ack, 'OK ' . $jobId)
            ? self::DISPATCH_ACCEPTED
            : self::DISPATCH_REJECTED;
    }

    /**
     * Write a RUN frame and read the worker's single first reply line,
     * KEEPING THE CONNECTION OPEN afterwards (once-002): the held channel
     * is the live job's terminal-event source — the worker's ERR frame,
     * the late OK/FAIL for a buffered admission, or the close itself once
     * the worker is gone (see {@see asyncChannelEvent()}).
     *
     * As of once-S18 (php-dup-finder-once-040) the exchange runs on one
     * wall-clock deadline: the socket timeout is armed BEFORE the frame's
     * first byte goes out (the 1s {@see stream_socket_client()} cap covers
     * connect only) and the frame is pushed by
     * {@see writeFrameUnderDeadline()} — a slow reader's short write
     * RESUMES under the deadline instead of refusing a live worker, and
     * as of shell-S05 (php-dup-finder-shell-003) every write attempt is
     * gated on a select-writability slice so a wedged reader can never
     * park the send inside the kernel past the window — then
     * the ack read gets the window's remainder.
     *
     * Returns the trimmed first line; `''` when the frame was fully written
     * to a live listener that answered nothing inside
     * {@see self::DISPATCH_ACK_TIMEOUT_SECONDS} (the worker is busy behind
     * an earlier job — an admission, not a failure); and null only when the
     * exchange itself failed: unreachable socket, a frame the deadline
     * could not finish (each such refusal is logged with a distinct reason
     * by {@see logDispatchRefusal()}), or the peer hung up without
     * answering a byte.
     */
    private function exchangeAck(string $jobId, string $message): ?string
    {
        $probe = $this->workerAckProbe;
        if ($probe !== null) {
            $acked = $probe($this->workerSocket ?? '', $message);

            return $acked === null ? null : trim($acked);
        }

        $socket = @stream_socket_client('unix://' . $this->workerSocket, $errno, $errstr, 1);
        if ($socket === false) {
            return null;
        }

        $deadline = microtime(true)
            + ($this->dispatchAckTimeoutSeconds ?? self::DISPATCH_ACK_TIMEOUT_SECONDS);
        if (!$this->writeFrameUnderDeadline($socket, $message, $jobId, $deadline)) {
            @fclose($socket);
            return null;
        }

        // The frame is on the wire; the ack read rides the window's
        // remainder in bounded slices: a slice expiring on a busy worker
        // re-arms (the admission is still owed, never refused), a spent
        // budget settles the once-002 BUFFERED verdict, and only an EOF
        // with no reply byte at all stays a genuine dispatch failure.
        $response = null;
        while ($response === null && self::armStreamWindow($socket, $deadline)) {
            $line = @fgets($socket);
            if ($line === false) {
                if (stream_get_meta_data($socket)['timed_out'] !== true) {
                    // EOF (or stream error) without a reply: the worker hung
                    // up before admitting anything — a genuine dispatch failure.
                    @fclose($socket);
                    return null;
                }
                continue; // slice expired inside the window: keep waiting
            }
            $response = $line;
        }

        // The frame is fully written into a live socket — answered now or
        // queued at a busy worker. Keep the channel, non-blocking, for the
        // terminal-event reads on later status requests.
        @stream_set_blocking($socket, false);
        $this->asyncChannels[$jobId] = $socket;

        return $response === null ? '' : trim($response);
    }

    /**
     * Push one RUN frame through a socket under a wall-clock deadline
     * (once-S18), each attempt gated on kernel-confirmed writability
     * first (shell-S05).
     *
     * Before every write the loop waits on {@see socketWritable()} — a
     * stream_select slice bounded by the same deadline — so a wedged,
     * never-reading worker is refused inside the window on the strength
     * of select's own microsecond bound, not solely on the armed stream
     * timeout's promise to interrupt a parked send. The slice arming
     * stays: it still bounds the fwrite itself once the socket IS
     * writable, so a blocking stream whose worker stops draining RETURNS
     * a short write at the slice boundary — the naive strict-length check
     * this replaces therefore refused workers that were merely slow while
     * their kernel queue caught up. This loop resumes from the unwritten
     * offset instead: a RUN frame is one append-only line on a fresh
     * connection, so the retry is idempotent — the worker sees exactly
     * one frame, never a duplicated fragment.
     *
     * Every abandoned leg reports a dispatch refusal with a DISTINCT
     * reason through {@see logDispatchRefusal()}: `write-timeout` (the
     * deadline ran out with the frame's tail still queued), `peer-hangup`
     * (the worker closed mid-frame), `write-error` (any other transport
     * failure). Returns true only when every byte is on the wire.
     *
     * @param resource $socket blocking stream with an armed write timeout
     */
    private function writeFrameUnderDeadline($socket, string $message, string $jobId, float $deadline): bool
    {
        $total   = strlen($message);
        $written = 0;
        while ($written < $total) {
            // shell-S05 writability gate — the write direction of the
            // shell-S04 doctrine: the frame is never handed to a socket
            // the kernel has not confirmed ready to take it. A blocking
            // send parked on a full buffer lives inside ONE kernel call,
            // outside the armed stream timeout's reach; a stream_select
            // wait takes its own microseconds bound and provably cannot
            // outlive it, so a worker that never reads can hold this loop
            // at most one already-started slice past the window's edge.
            // A slow-but-live worker is served identically: select says
            // writable the moment the buffer drains, the write proceeds.
            while (true) {
                if (!self::armStreamWindow($socket, $deadline)) {
                    $this->logDispatchRefusal($jobId, 'write-timeout', $written, $total);

                    return false;
                }

                // false (expired unwritable) re-checks the budget and
                // gates again; null (a select error — EINTR, transport
                // anomaly) falls through to the armed write exactly as
                // the worker's first-byte grace degrades to its read
                // budget: the wall-clock deadline still owns the leg.
                $writable = self::socketWritable($socket, $deadline);
                if ($writable !== false) {
                    break;
                }
            }

            $chunk = @fwrite($socket, substr($message, $written));
            if (is_int($chunk) && $chunk > 0) {
                $written += $chunk;
                continue;
            }

            $meta   = stream_get_meta_data($socket);
            $reason = $meta['timed_out'] === true || microtime(true) >= $deadline
                ? 'write-timeout'
                : ($meta['eof'] === true ? 'peer-hangup' : 'write-error');
            $this->logDispatchRefusal($jobId, $reason, $written, $total);

            return false;
        }

        return true;
    }

    /**
     * Re-arm a stream's timeout to a deadline's remaining window, at
     * microsecond precision, optionally capped to a per-operation slice
     * (once-S18). False means the budget is spent: callers must not START
     * an operation with no time left on it. One started inside the window
     * is itself bounded by PHP's socket layer to the armed timeout, so the
     * loop's worst-case overrun is one already-armed slice, not an
     * unbounded park.
     *
     * @param resource $socket blocking stream to re-arm
     */
    private static function armStreamWindow($socket, float $deadline, float $slice = self::ACK_ARM_SLICE_SECONDS): bool
    {
        $remaining = $deadline - microtime(true);
        if ($remaining <= 0.0) {
            return false;
        }

        $window  = min($remaining, $slice);
        $seconds = (int) $window;
        $micros  = min(999999, (int) round(($window - $seconds) * 1000000));

        return stream_set_timeout($socket, $seconds, $micros);
    }

    /**
     * Ask the kernel whether the dispatch socket is writable within one
     * bounded microsecond slice of the deadline (shell-S05). The wait is a
     * pure stream_select on the write set — it takes its own seconds +
     * microseconds bound, never the armed stream timeout, and select
     * provably cannot outlive its budget (the shell-S04 absence law, read
     * direction, mirrored here). True = writable: the caller's @fwrite
     * proceeds byte-identically to the pre-gate loop. False = the slice
     * expired with the buffer still full: the caller re-checks the window
     * and gates again. Null = select itself failed (EINTR, transport
     * anomaly): the caller falls through to the armed write, the same
     * fail-open degrade the worker's first-byte grace chose, because the
     * wall-clock deadline still owns the leg.
     *
     * @param resource $socket blocking dispatch stream to gate
     */
    private static function socketWritable($socket, float $deadline): ?bool
    {
        $remaining = $deadline - microtime(true);
        if ($remaining <= 0.0) {
            return false;
        }

        $window  = min($remaining, self::ACK_ARM_SLICE_SECONDS);
        $seconds = (int) $window;
        $micros  = min(999999, (int) round(($window - $seconds) * 1000000));

        $read   = null;
        $write  = [$socket];
        $except = null;

        $ready = @stream_select($read, $write, $except, $seconds, $micros);
        if ($ready === false) {
            return null;
        }

        return $ready > 0;
    }

    /**
     * The one dispatch-refusal line of a RUN frame that could not complete
     * inside its window (once-S18) — operator `error_log`, never the
     * socket, mirroring the analysis-failure posture. The distinct reason
     * plus `at=<written>/<total>` lets an operator tell a wedged worker
     * (long partial write) from a dead one (hang-up at zero) from a broken
     * transport, where the old silent null left nothing to read.
     */
    private function logDispatchRefusal(string $jobId, string $reason, int $written, int $total): void
    {
        error_log('phpdup serve: dispatch-refusal: ' . $reason
            . ' job=' . $jobId . ' at=' . $written . '/' . $total);
    }

    /**
     * The one audit line of a request-gate refusal (once-066): the 401
     * bearer door and the three trust verdicts (400 Host, 403 Origin,
     * 415 Content-Type) answered the client but left the server with no
     * trace a refusal ever happened — {@see self::logDispatchRefusal()}
     * owned the only refusal voice, and it speaks for dispatch only. The
     * line carries the verdict token and the TCP peer and NOTHING else:
     * attempted bearer bytes are never logged — a refused credential is by
     * definition an unverified claim, and a trail of guessed tokens would
     * hand the operator channel both a secret leak and a live attack
     * dictionary. Same channel as every other operator surface (`error_log`,
     * never the socket); accepted traffic and route-level answers (404,
     * readiness verdicts) stay silent — one line per REFUSAL, and the
     * bearer gate precedes the trust gate, so a request failing both
     * mints only the 401.
     */
    private function logRefusal(string $verdict, ?string $peerAddress): void
    {
        error_log('phpdup serve: refusal: ' . $verdict
            . ' peer=' . ($peerAddress ?? 'unknown'));
    }

    /**
     * The verdict token of a trust-gate refusal: the status plus the gate
     * that spoke, so an operator tells a rebound Host from a cross-site
     * Origin from a simple-form POST without reading a single client byte.
     */
    private static function trustRefusalVerdict(int $status): string
    {
        return match ($status) {
            400     => '400 host',
            403     => '403 origin',
            415     => '415 content-type',
            default => (string) $status,
        };
    }

    /**
     * Build the Config for a synchronous `/analyze`/`/jobs` pipeline run.
     *
     * Defaults-derived, then the shell-032 serve worker policy is applied:
     * `workers` is a root-only field that {@see Config::withOverrides()}
     * deliberately never replaces, so the copy is rebuilt through the
     * constructor with every other defaults field preserved. The default
     * {@see self::SERVE_WORKERS_SERIAL} keeps a per-request serve scan from
     * forking `detectCpuCount()` children; an explicit `--serve-workers`
     * value rides straight through (and is still clamped by the shell-S10
     * ceiling inside WorkerPool).
     *
     * @param list<string> $paths
     */
    private function buildAnalyzeConfig(array $paths): Config
    {
        $config = Config::defaults($paths);
        if ($config->workers === $this->serveWorkers) {
            return $config;
        }

        $constructor = (new \ReflectionClass(Config::class))->getConstructor();
        $args = [];
        foreach ($constructor?->getParameters() ?? [] as $param) {
            $name = $param->getName();
            $args[$name] = $name === 'workers' ? $this->serveWorkers : $config->{$name};
        }

        return new Config(...$args);
    }

    /**
     * Build the report payload for a server-side analysis run.
     *
     * Both serve transports — the synchronous `POST /analyze` inside the
     * daemon process ({@see self::runAnalyze()}) and the async worker's
     * pipeline ({@see AnalysisWorker::executeJob()}) — cross the
     * state→Report seam HERE, at one site, so a scan-signal carrier is
     * threaded once and can never differ by route (once-065's sync/async
     * sameness law, extended from the clustering posture to the notes).
     *
     * once-S41 (php-dup-finder-once-045): the walk-time symlink-
     * containment notes produced inside a serve scan surface on the
     * once-S37 `scan_notes` channel — {@see PipelineState::$scanNotes}
     * (ScanningStage's drain of `FileScanner::skipNotes()`) rides the
     * Report carrier, so the count of skipped escapes is readable at the
     * report layer on both transports. Since the schema-1.8 emit shipped
     * (E2), the JsonReporter payload carries the `summary.scan_notes`
     * key on both transports — the once-S37 owner-gated window opened;
     * the operator voice stays the per-note
     * `phpdup: warning:` stderr line the scanner itself writes.
     * `parseFailures`/`clustersReplayed` are deliberately NOT threaded
     * here: their serve-side legs are the sibling reuse windows the
     * once-S37 shared-resources row names (S66/S71), and the carrier
     * defaults keep them honestly untracked until then.
     */
    public static function buildServeReport(PipelineState $state, Config $config): \Phpdup\Reporting\Report
    {
        // sh-26 (shell-028): the serve twin of ReportStage's label-restamp
        // law. Warm serve jobs replay whole Cluster objects from the
        // sh-09 v7 cluster cache, and lean rows deliberately carry no
        // run-context labels — on the CLI the restamp in
        // ReportStage::run() overwrites them from THIS run's roots before
        // any reader; the serve roster stops BEFORE ReportStage, so
        // without this leg a replayed member's repo/scope would reach the
        // payload as the saving run's (or the '' default's) spelling and
        // warm answers would diverge from cold ones. Same shared venues,
        // same order as the CLI restamp (labels, then the vendored mark),
        // idempotent on fresh blocks — PreprocessStage stamped them from
        // the same roots this run, so fresh legs recompute identical
        // labels and every byte stays posture-invariant. The fail-open
        // notes ride the same dedup law: merge only what the run has not
        // already said (the PreprocessStage stamp speaks first).
        $vendorMarker = \Phpdup\Scanning\VendorMarker::forRoots($config->paths);
        $repoLabels   = \Phpdup\Scanning\RepoLabels::forRoots($config->paths);
        foreach ($state->clusters as $cluster) {
            $repoLabels->stampAllBlocks($cluster->members);
            $vendorMarker->stampAll($cluster->members);
        }
        foreach ($vendorMarker->notes() as $note) {
            if (!in_array($note, $state->scanNotes, true)) {
                $state->scanNotes[] = $note;
            }
        }
        foreach ($repoLabels->notes() as $note) {
            if (!in_array($note, $state->scanNotes, true)) {
                $state->scanNotes[] = $note;
            }
        }

        return new \Phpdup\Reporting\Report(
            files: count($state->files),
            blocks: count($state->blocks),
            parseErrors: $state->parseErrors,
            clusters: (new \Phpdup\Reporting\Ranker($config->minClusterImpact))->rank($state->clusters),
            config: $config,
            scanNotes: $state->scanNotes,
        );
    }

    /**
     * Reconcile one async job's queue row against the results directory
     * (shell-032: completion is the result file appearing) and its held
     * dispatch channel (once-002: the worker's own terminal report — a late
     * accept-ack, an ERR/FAIL frame, or the close of a dead worker — is an
     * observed fact, not a timeout inference).
     *
     * A pending/running job whose result file has landed is acked completed
     * (reduced to the retained summary, exactly as the sync path does); the
     * file is checked FIRST so a worker that published and then closed its
     * channel never mis-reports as "gone". Otherwise the channel event
     * transitions the row: a late `OK` moves pending→running, an `ERR`/
     * `FAIL` frame fails it with the worker's reason, and a hang-up without
     * either fails it honestly as worker death. A row this process never
     * dispatched and whose channel says nothing falls back to the
     * ASYNC_RESULT_DEADLINE_SECONDS absence-deadline (the wedge backstop).
     * Already-terminal rows are never touched, and the method is a no-op in
     * sync mode (the inline run settled the row).
     */
    private function reconcileAsyncResult(string $jobId): void
    {
        if ($this->workerSocket === null || $this->resultDir === null) {
            return;
        }

        // E-08 one-observation law: this request cycle has already watched
        // this row (the head sweep, or an earlier leg of this same route).
        // The state on the queue IS the verdict; re-reading the channel
        // would eat the event that belongs to the next cycle.
        if (isset($this->asyncObservedJobs[$jobId])) {
            return;
        }
        $this->asyncObservedJobs[$jobId] = true;

        $job = $this->queue->get($jobId);
        if ($job === null) {
            // Row gone (capacity-evicted or TTL-purged): drop its local
            // async state so channels and timestamps never leak.
            $this->forgetAsyncJob($jobId);
            return;
        }
        $status = $job['status'];
        if ($status !== JobQueue::STATUS_PENDING && $status !== JobQueue::STATUS_RUNNING) {
            $this->forgetAsyncJob($jobId);
            return;
        }

        $resultFile = $this->resultDir . '/' . $jobId . '.json';
        if (is_file($resultFile)) {
            $this->forgetAsyncJob($jobId);
            $content = @file_get_contents($resultFile);
            if ($content === false) {
                $this->queue->markFailed($jobId, 'failed to read result file');
                return;
            }
            try {
                $decoded = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                // The worker publishes atomically (temp+rename), so a present
                // file that will not decode is corrupt, not in-flight.
                $this->queue->markFailed($jobId, 'result file is not valid JSON');
                return;
            }
            $this->queue->ack($jobId, $this->buildSummary(is_array($decoded) ? $decoded : null));
            // Item 8.3 retention seam (async leg): same contract as the
            // inline one — project before the raw bytes go out of scope.
            $this->reportIndex?->retain($jobId, is_array($decoded) ? $decoded : null);
            return;
        }

        // No file yet: ask the held dispatch channel what the worker said.
        $event = $this->asyncChannelEvent($jobId);
        if ($event['kind'] === self::CHANNEL_ACK) {
            // A buffered admission the worker has now read and accepted.
            if ($status === JobQueue::STATUS_PENDING) {
                $this->queue->markRunning($jobId);
            }
            // An ack is evidence of life: it ends this reconcile. Falling
            // through would let the absence-backstop below false-fail a
            // just-acked worker when the first observation lands past the
            // window (deep backlog). asyncDispatchedAt is deliberately not
            // re-anchored here — a channel that goes silent again still
            // settles past the deadline on the next reconcile.
            return;
        } elseif ($event['kind'] === self::CHANNEL_FAIL) {
            $this->forgetAsyncJob($jobId);
            // once-S97 (php-dup-finder-once-122 / NET-11): the reason
            // string travels into the job record and out on the wire —
            // the same redaction seam applies at this single choke,
            // covering socket-reported and probe-derived reasons alike.
            // A reason without a path is byte-identical; the failure
            // taxonomy itself is the worker-side one (once-S46/S44),
            // unchanged here.
            $this->queue->markFailed($jobId, self::redactMessagePaths((string) ($event['reason'] ?? 'worker reported a failure')));
            return;
        } elseif ($event['kind'] === self::CHANNEL_GONE) {
            // Observed fact: the worker closed the channel and left no
            // result — it died (or hung up) with this job unsettled.
            $this->forgetAsyncJob($jobId);
            $this->queue->markFailed($jobId, 'worker ended without publishing a result for this job');
            return;
        }

        $dispatchedAt = $this->asyncDispatchedAt[$jobId] ?? null;
        if ($dispatchedAt === null) {
            return; // not dispatched by this process — the worker owns it
        }
        $deadline = $this->asyncResultDeadlineSeconds ?? self::ASYNC_RESULT_DEADLINE_SECONDS;
        if ($this->asyncNow() - $dispatchedAt > $deadline) {
            $this->forgetAsyncJob($jobId);
            $this->queue->markFailed($jobId, 'worker did not produce a result within ' . $deadline . 's');
        }
    }

    /**
     * The held dispatch channel's verdict for one live async job
     * (once-002): non-blocking read of the connection kept open by
     * {@see exchangeAck()}. `still` means the channel is open with nothing
     * readable (the worker is on the job), `gone` that the peer hung up
     * without publishing (checked after the result-file leg, so a
     * success-close never reads as death), `ack` a late accept-ack, and
     * `fail` an ERR/FAIL frame carrying the worker's own reason. `none` is
     * the no-channel posture (seamed units, rows predating this process).
     *
     * @return array{kind:string, reason?:string}
     */
    private function asyncChannelEvent(string $jobId): array
    {
        $probe = $this->workerChannelProbe;
        if ($probe !== null) {
            return $probe($jobId, $this->workerSocket ?? '') ?? ['kind' => self::CHANNEL_NONE];
        }

        $channel = $this->asyncChannels[$jobId] ?? null;
        if ($channel === null || !is_resource($channel)) {
            return ['kind' => self::CHANNEL_NONE];
        }

        $line = @fgets($channel); // non-blocking: false on EAGAIN
        if (!is_string($line) || $line === '') {
            return feof($channel) ? ['kind' => self::CHANNEL_GONE] : ['kind' => self::CHANNEL_STILL];
        }

        $line = rtrim($line, "\r\n");
        if (str_starts_with($line, 'OK ' . $jobId)) {
            return ['kind' => self::CHANNEL_ACK];
        }
        $prefixLen = 0;
        if (str_starts_with($line, 'ERR ')) {
            $prefixLen = 4;
        } elseif (str_starts_with($line, 'FAIL ')) {
            $prefixLen = 5;
        }
        if ($prefixLen !== 0) {
            $rest      = substr($line, $prefixLen);
            $nextSpace = strpos($rest, ' ');
            $frameId   = $nextSpace === false ? $rest : substr($rest, 0, $nextSpace);
            if ($frameId !== $jobId) {
                // Protocol breach: a terminal frame naming a different job —
                // this row's channel is untrustworthy; fail it, don't trust it.
                return ['kind' => self::CHANNEL_FAIL, 'reason' => 'worker sent a terminal frame naming a different job'];
            }
            $prefix  = $prefixLen === 4 ? 'worker reported failure: ' : 'worker refused frame: ';
            $message = $nextSpace === false ? '' : trim(substr($rest, $nextSpace + 1));
            return ['kind' => self::CHANNEL_FAIL, 'reason' => $prefix . ($message === '' ? 'no reason given' : $message)];
        }

        return ['kind' => self::CHANNEL_STILL];
    }

    /**
     * Consume the capacity evictions the queue just recorded during an
     * enqueue (once-002): their rows are gone, so the process-local async
     * bookkeeping (dispatch timestamp + held channel) must not linger
     * behind them, and the submitting client gets the visible notes.
     *
     * E-08 (php-dup-finder-once-025): the same reclamation the request-head
     * sweep runs for TTL-dropped rows is mirrored here — a displaced row's
     * result file, if it already landed, is unlinked on the eviction beat.
     * The queue records the victim on its reclaim ledger too, so a file
     * the worker publishes AFTER the eviction is caught by the next sweep's
     * directory scan; capacity displacement can no longer orphan a file.
     *
     * @return list<array{job_id:string, status:string, reason:string}>
     */
    private function absorbQueueEvictions(): array
    {
        $evicted = $this->queue->lastEvictions();
        foreach ($evicted as $note) {
            $this->forgetAsyncJob($note['job_id']);
            $this->unlinkResultFile($note['job_id']);
        }
        return $evicted;
    }

    /**
     * Drop every piece of process-local async state for one job id
     * (idempotent): the dispatch timestamp and the held channel.
     */
    private function forgetAsyncJob(string $jobId): void
    {
        unset($this->asyncDispatchedAt[$jobId]);
        $channel = $this->asyncChannels[$jobId] ?? null;
        unset($this->asyncChannels[$jobId]);
        // Item 8.3: queue eviction / terminal forget is the index's own
        // drop signal too — a projection outlives nothing on the server
        // that the queue row does not.
        $this->reportIndex?->forget($jobId);
        if (is_resource($channel)) {
            @fclose($channel);
        }
    }

    /**
     * Explain a missing job row (once-002): a capacity eviction names
     * itself; anything else keeps the plain not-found story.
     */
    private function jobGoneReason(string $jobId): string
    {
        return $this->queue->evictionNote($jobId) ?? 'job not found';
    }

    /**
     * Attach the visible cap-eviction notes to a /jobs dispatch body: the
     * ids this submission displaced, with the status each held when it was
     * dropped. Key absent (byte-identical body) when nothing was evicted.
     *
     * @param array<string,mixed>                                     $body
     * @param list<array{job_id:string, status:string, reason:string}> $evicted
     * @return array<string,mixed>
     */
    private function withEvictions(array $body, array $evicted): array
    {
        if ($evicted !== []) {
            $body['evicted'] = $evicted;
        }
        return $body;
    }

    /**
     * Reconcile every still-live async job (used by the `/api/jobs` list
     * route, which reports the whole queue). No-op in sync mode.
     */
    private function reconcileAllAsyncResults(): void
    {
        if ($this->workerSocket === null || $this->resultDir === null) {
            return;
        }
        foreach ($this->queue->list() as $id => $row) {
            $status = $row['status'] ?? null;
            if ($status === JobQueue::STATUS_PENDING || $status === JobQueue::STATUS_RUNNING) {
                $this->reconcileAsyncResult((string) $id);
            }
        }
    }

    /**
     * The time-driven reclamation sweep, run at the head of every request
     * this Application handles (E-08, php-dup-finder-once-025 / once-034).
     * Before this existed, every reclamation leg was read-driven: a
     * workload that POSTs jobs and never polls parked its held dispatch
     * channels and timestamps until a later enqueue displaced them, the
     * {@see self::ASYNC_RESULT_DEADLINE_SECONDS} wedge backstop only
     * ticked when a client looked, and result files accreted on disk for
     * the daemon's whole uptime (only the shutdown sweep reclaimed them).
     * Public so a hosting loop may also beat at the literal top of an
     * accept iteration; `serve` reaches it through {@see self::handle()}.
     *
     * The sweep is four legs in causality order, all on the one
     * {@see self::asyncNow()} clock:
     *
     * 1. **Forget terminal rows past retention** — the queue's own TTL law
     *    ({@see JobQueue::JOB_TTL_SECONDS}, unchanged), now driven by the
     *    request head and not only by mutating operations.
     * 2. **Reclaim the dropped rows' files** — drain the queue's row→id
     *    reclaim ledger and, per dropped id, drop the process-local async
     *    state (held channel + dispatch stamp + report projection) and
     *    unlink `<id>.json`. Disk now mirrors the queue: a forgotten row
     *    never outlives its result file.
     * 3. **Reconcile every live row** — one {@see self::reconcileAsyncResult()}
     *    pass per pending/running row: a landed result file is ingested
     *    (summary + projection into memory — the file stays on disk while
     *    the row is retained, since `GET /api/jobs/{id}/result` serves
     *    those bytes), an observed channel verdict transitions the row,
     *    and a row past the absence-deadline fails AND is forgotten with
     *    the existing honest reason — the wedge backstop finally ticking
     *    on time, not on observation.
     * 4. **Sweep stragglers** — any `<id>.json` whose row is gone (the
     *    worker published after an eviction, or a note that aged out of
     *    the bounded ledger) is unlinked here, so no orphan file survives
     *    past one request.
     *
     * The per-request observation ledger ({@see $asyncObservedJobs}) makes
     * leg 3 the cycle's only observation, keeping the once-S02 late-ack
     * and once-002 buffered-admission semantics byte-identical for the
     * route legs. Sync posture (no worker socket or no results dir) is a
     * no-op, exactly like the read-driven legs it mirrors.
     */
    public function sweepAsyncJobs(): void
    {
        // A new request cycle begins its one-observation ledger here even
        // on the sync early return, so no mark can ever straddle cycles.
        $this->asyncObservedJobs = [];

        if ($this->workerSocket === null || $this->resultDir === null) {
            return;
        }

        // 1. Forget terminal rows older than the retention.
        $this->queue->evictStale();

        // 2. Every row the queue dropped (TTL, capacity, or cleanup) takes
        //    its local state and its result file with it.
        foreach ($this->queue->drainDroppedRowIds() as $droppedId) {
            $this->forgetAsyncJob($droppedId);
            $this->unlinkResultFile($droppedId);
        }

        // 3. Live rows reconcile on the sweep clock: ingest-if-landed,
        //    fail-if-observed-dead, expire-if-wedged — same legs a poll
        //    would run, just not waiting for the poll.
        foreach ($this->queue->list() as $id => $row) {
            $status = $row['status'] ?? null;
            if ($status === JobQueue::STATUS_PENDING || $status === JobQueue::STATUS_RUNNING) {
                $this->reconcileAsyncResult((string) $id);
            }
        }

        // 4. Files outliving their rows. The literal `*.json` shape is
        //    load-bearing: the worker publishes via temp+rename and its
        //    temps are named `<id>.json.tmp.<pid>`, so an in-flight write
        //    can never be scanned away.
        $found = glob($this->resultDir . '/*.json');
        foreach ($found === false ? [] : $found as $path) {
            $id = basename((string) $path, '.json');
            if ($this->queue->status($id) === null) {
                $this->forgetAsyncJob($id);
                $this->unlinkResultFile($id);
            }
        }
    }

    /**
     * Unlink one job's result file if it is still present (E-08). Best
     * effort by design: a failed unlink is retried by the next sweep's
     * directory scan (the row is gone, so leg 4 keeps meeting the file),
     * and the shutdown sweep remains the belt — reclamation can lag,
     * never leak.
     */
    private function unlinkResultFile(string $jobId): void
    {
        if ($this->resultDir === null) {
            return;
        }
        $file = $this->resultDir . '/' . $jobId . '.json';
        if (is_file($file)) {
            @unlink($file);
        }
    }

    /**
     * Reconcile clock (shell-032): the seamed read, defaulting to wall time.
     * Only the timestamp source is seamable; every comparison on it is not.
     */
    private function asyncNow(): float
    {
        $clock = $this->asyncClock;
        return $clock !== null ? $clock() : microtime(true);
    }

    /**
     * Read the result file for a completed job.
     *
     * E-08 (php-dup-finder-once-034): the result's lifetime follows the
     * job's. The queue is consulted first, and a row the queue has already
     * reclaimed (TTL-purged, capacity-displaced, or dropped by cleanup)
     * answers the SAME honest refusal the file-absence path has always
     * spoken — no new response shape. Without the consult a reclaimed job
     * could still stream its full report from a not-yet-unlinked file, the
     * metadata-vs-result skew the finding named; with it, every late poll
     * of a forgotten job tells one consistent truth on every route, and
     * that operator-visible turn (a very-late result read now refuses where
     * it once answered) is disclosed in the step's commit body.
     *
     * @param string $jobId
     * @return array{status:int, headers:array<string,string>, body:string}
     */
    private function getJobResult(string $jobId): array
    {
        if ($this->resultDir === null) {
            return $this->json(404, ['error' => 'result not available']);
        }

        if ($this->queue->status($jobId) === null) {
            return $this->json(404, ['error' => 'result file not found']);
        }

        $resultFile = $this->resultDir . '/' . $jobId . '.json';
        if (!is_file($resultFile)) {
            return $this->json(404, ['error' => 'result file not found']);
        }

        $content = @file_get_contents($resultFile);
        if ($content === false) {
            return $this->json(500, ['error' => 'failed to read result file']);
        }

        return [
            'status'  => 200,
            'headers' => ['Content-Type' => 'application/json'],
            'body'    => $content,
        ];
    }

    /**
     * Decode a JSON request body, validating size and shape.
     *
     * @return array<string,mixed>
     * @throws JsonException If the body is too large, not an object, or malformed JSON.
     */
    private function jsonBody(string $body): array
    {
        if ($body === '') {
            return [];
        }
        if (strlen($body) > self::MAX_BODY_BYTES) {
            throw new JsonException('request body exceeds ' . self::MAX_BODY_BYTES . ' bytes');
        }
        $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw new JsonException('expected JSON object at top level');
        }
        /** @var array<string,mixed> $decoded */
        return $decoded;
    }

    /**
     * Encode a payload as a JSON HTTP response.
     *
     * @param array<string,mixed> $payload
     * @return array{status:int, headers: array<string,string>, body: string}
     */
    private function json(int $status, array $payload): array
    {
        try {
            // shell-S50 (json-venue consolidation): the record voice of the
            // shared venue — invalid UTF-8 bytes echoed from scanned names
            // (an error sentence built around a raw FS path, a note carrying
            // repository bytes) substitute to U+FFFD inside a still-valid
            // envelope instead of throwing the response into the 500
            // fallback and discarding the reason the envelope exists to
            // carry. The fallback below stays for the class substitution
            // cannot save (INF/NAN surfaced from a persisted `1e999`, a
            // depth overrun); well-formed envelopes serialize byte-for-byte
            // as before (the venue adds its safety flags on top of the same
            // JSON_UNESCAPED_SLASHES).
            $body = Json::encode($payload, JSON_UNESCAPED_SLASHES);
        } catch (JsonException $e) {
            // Should never happen with well-formed inputs; fall back to a safe error envelope.
            $body = '{"error":"internal: response encoding failed"}';
            $status = 500;
        }
        return [
            'status'  => $status,
            'headers' => ['Content-Type' => 'application/json'],
            'body'    => $body,
        ];
    }

    /**
     * Build a plain-text HTTP response.
     *
     * @return array{status:int, headers: array<string,string>, body: string}
     */
    private function plain(int $status, string $body): array
    {
        return [
            'status'  => $status,
            'headers' => ['Content-Type' => 'text/plain'],
            'body'    => $body,
        ];
    }

    /**
     * Find the Authorization header value from a lowercase-keyed array.
     *
     * @param array<string,string> $headers
     */
    private function findAuthorizationHeader(array $headers): ?string
    {
        foreach ($headers as $key => $value) {
            if ($key === 'authorization') {
                return $value;
            }
        }
        return null;
    }

    /**
     * Check if the given Authorization header value matches the configured bearer token.
     */
    private function isValidBearerToken(?string $authHeader): bool
    {
        if ($authHeader === null) {
            return false;
        }
        if (!str_starts_with(strtolower($authHeader), 'bearer ')) {
            return false;
        }
        $token = substr($authHeader, 7);
        return hash_equals($this->token, $token);
    }

    /**
     * Validate request paths, mapping any admission failure onto an HTTP response.
     *
     * @param mixed $paths Raw `paths` value from a decoded request payload.
     * @return array{status:int, headers: array<string,string>, body: string}|null
     */
    private function pathViolation(mixed $paths): ?array
    {
        $error = self::scanPathsError($this->serveRoot, $paths);
        if ($error === null) {
            return null;
        }
        return $this->json($error['status'], ['error' => $error['error']]);
    }

    /**
     * Shared path-admission check for every analysis entry point.
     *
     * The HTTP layer runs it for both `POST /analyze` and `POST /jobs`;
     * {@see AnalysisWorker} independently re-runs it on dispatched frames
     * with the serve root it was handed at spawn time, so a job that
     * reached the worker through any other route still cannot scan outside
     * the root (defence in depth).
     *
     * Rules: `paths` must be a non-empty array of strings free of NUL bytes.
     * When a serve root is configured, absolute paths and paths containing
     * `..` are rejected, and every path must resolve via realpath() inside
     * the serve root.
     *
     * @return array{status:int, error:string}|null Null when all paths are admissible.
     */
    public static function scanPathsError(?string $serveRoot, mixed $paths): ?array
    {
        if (!is_array($paths) || $paths === []) {
            return ['status' => 400, 'error' => 'paths must be a non-empty array'];
        }

        // Parse don't validate: one pass turns the raw list into trusted strings.
        $checked = [];
        foreach ($paths as $path) {
            if (!is_string($path)) {
                return ['status' => 400, 'error' => 'paths must contain only strings'];
            }
            if (str_contains($path, "\0")) {
                // realpath() raises a ValueError on NUL bytes, which would
                // escape admission as a 500; answer this shape violation
                // with the same clean 400 every other one gets.
                return ['status' => 400, 'error' => 'paths must not contain null bytes'];
            }
            $checked[] = $path;
        }

        if ($serveRoot === null) {
            return null;
        }

        $serveRootResolved = realpath($serveRoot);
        if ($serveRootResolved === false) {
            return ['status' => 500, 'error' => 'serve-root does not exist'];
        }
        // Ensure serveRoot ends with DIRECTORY_SEPARATOR for prefix matching.
        $serveRootResolved .= DIRECTORY_SEPARATOR;

        foreach ($checked as $path) {
            // Reject absolute paths.
            if (str_starts_with($path, '/')) {
                return ['status' => 400, 'error' => 'absolute paths are not allowed: ' . $path];
            }
            // Reject paths containing traversal sequences.
            if (str_contains($path, '..')) {
                return ['status' => 400, 'error' => 'path traversal is not allowed: ' . $path];
            }
            $resolved = realpath($path);
            if ($resolved === false) {
                // File does not exist; still check containment to avoid bypassing
                // via symlinks outside serveRoot.
                return ['status' => 400, 'error' => 'path not found: ' . $path];
            }
            if (!str_starts_with($resolved . DIRECTORY_SEPARATOR, $serveRootResolved)) {
                return ['status' => 400, 'error' => 'path is outside serve-root: ' . $path];
            }
        }
        return null;
    }

    /**
     * Enumerate which refused job-payload fields a payload actually set.
     *
     * Key presence decides, value-independent: an explicit `null` is still an
     * attempt to configure the refused field. The shared list lives in
     * {@see self::REFUSED_PAYLOAD_KEYS} so HTTP admission and the worker's
     * RUN-frame gate refuse exactly the same fields — fail fast, fail loud,
     * and stay auditable if the pipeline ever starts consuming more keys.
     *
     * @param array<string,mixed> $payload
     * @return list<string>
     */
    public static function refusedPayloadKeys(array $payload): array
    {
        $refused = [];
        foreach (self::REFUSED_PAYLOAD_KEYS as $key) {
            if (array_key_exists($key, $payload)) {
                $refused[] = $key;
            }
        }
        return $refused;
    }

    /**
     * Shape gate for the optional `exact_only` job-payload field (once-065).
     *
     * The key is admitted only as a real boolean — absent means the
     * default full analysis. Presence decides, value-typed: an explicit
     * `null` is a shape violation too (the same value-independent
     * discipline {@see self::refusedPayloadKeys()} applies to refused
     * keys), so a typo'd posture option can never silently mean the
     * opposite of what the client wrote. Shared by the HTTP admission
     * (400 before any job is minted, for `/analyze` and `/jobs` alike)
     * and the worker's RUN-frame gate, so both layers refuse identically.
     *
     * @param array<string,mixed> $payload
     * @return array{status:int, error:string}|null Null when admissible.
     */
    public static function exactOnlyViolation(array $payload): ?array
    {
        if (!array_key_exists('exact_only', $payload)) {
            return null;
        }
        if (is_bool($payload['exact_only'])) {
            return null;
        }
        return ['status' => 400, 'error' => 'exact_only must be a boolean'];
    }

    /**
     * Trusted clustering posture parsed from an admitted payload
     * (once-065): false (absent or explicit) = the full near-duplicate
     * analysis every reporter surface promises; true = the CLI's
     * `--exact-only` short-circuit. After {@see self::exactOnlyViolation()}
     * has passed, the only values the key can hold are bool or absent —
     * the read below is a parse of trusted data, not a re-check.
     *
     * @param array<string,mixed> $payload
     */
    public static function exactOnlyPosture(array $payload): bool
    {
        return ($payload['exact_only'] ?? false) === true;
    }
}
