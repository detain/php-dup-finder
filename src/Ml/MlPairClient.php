<?php
declare(strict_types=1);

namespace Phpdup\Ml;

use JsonException;
use Phpdup\Extraction\Block;
use Phpdup\Util\Http;
use Phpdup\Util\Json;
use Phpdup\Util\Version;

/**
 * HTTP client for an external **pair-similarity** ML scoring
 * service (option 6 of the retired ORM/DB-semantic-dedup plan;
 * wire contract in docs/ML.md, clusterer wiring in
 * docs/algorithms/clustering.md).
 *
 * Companion to {@see MlClient}, which scores cluster *safety*.
 * MlPairClient scores the **similarity** of a single block pair
 * against a model trained on a labelled corpus that includes
 * ORM ↔ raw-SQL examples. The model gets the feature vector
 * produced by {@see PairFeatures} and returns a single score in
 * `[0, 1]`.
 *
 * **Wire contract**
 *
 * The request body of either endpoint is the COMBINED feature vector —
 * the `feature_version` envelope marker followed by EXACTLY the 11
 * feature fields enumerated in {@see PairFeatures::WIRE_KEYS}, in that
 * order (pinned against real extractor output by `MlPairClientTest`;
 * php-dup-finder-once-052 retired the prose that contradicted it):
 *
 *   POST /score-pair
 *   Content-Type: application/json
 *   User-Agent: phpdup/<version> ml-pair
 *
 *   {
 *     "feature_version":       1,
 *     "structural_hash_match": false,
 *     "ngram_jaccard":         0.42,
 *     "var_jaccard":           0.55,
 *     "call_jaccard":          0.10,
 *     "return_jaccard":        1.00,
 *     "db_tag_jaccard":        1.00,
 *     "ir_token_jaccard":      0.93,
 *     "block_size_ratio":      0.85,
 *     "kind_match":            true,
 *     "block_a_kind":          "method",
 *     "block_b_kind":          "method"
 *   }
 *
 *   200 OK
 *   { "similarity": 0.91, "confidence": 0.78 }
 *
 * Every leg also sends the transport identity header of {@see
 * self::transportHeaders()} (once-S82) — a stable, versioned User-Agent
 * in place of the per-host transport default, so sidecar logs can
 * match phpdup traffic.
 *
 * /score-batch wraps one such vector per requested pair; see
 * {@see self::scoreBatch()} for its exact request/response shape.
 * The same contract, told sidecar-facing (both routes, batch
 * alignment, the 1 MiB cap and the pinned-transport posture), lives
 * in docs/ML.md and the "ML pair-scoring sidecar contract" section of
 * docs/SERVER.md; tools/ml-sidecar-example.php is a runnable reference
 * server for it.
 *
 * **Failure mode**
 *
 * Returns null on any transport error or malformed response so
 * callers fall back to the AST-level scoring tiers without code-
 * path branching. This is the same risk-mitigation pattern as the
 * IR lifter: when the ML service is unavailable, phpdup keeps
 * working with reduced precision rather than failing the run. The
 * null is not, however, informationless: since once-S45 the seam
 * records WHAT the endpoint answered ({@see self::lastHttpStatus()},
 * {@see self::lastCallRateLimited()}, {@see self::lastRetryAfterSec()})
 * so a THROTTLED sidecar (429) can be told apart from a dead one and
 * given a bounded backoff-retry rather than a hammering re-POST.
 *
 * **Degraded mode (once-S70, php-dup-finder-once-082)**
 *
 * Null-per-pair was honest but silent, and the consumers' per-pair
 * retry made a DOWN sidecar exponentially loud: PairScoreWorker's
 * batch-then-retry loop and the serial last-chance arm each re-dial
 * once per candidate pair, so an unreachable endpoint turned every
 * run into a connect storm against a machine that cannot answer
 * (the exact shape engine-S21's memoized gate decision was built to
 * feed, never to amortize-refuse). The client therefore treats the
 * FIRST dial as a probe and, when that attempt proves the endpoint
 * unreachable, latches into fallback mode for the whole lifetime of
 * the instance: every later score()/scoreBatch() call returns null
 * immediately, with zero further network work, and the latch emits
 * exactly one warning line on stderr so a degraded run is visibly
 * distinct from a quiet "no duplicates" run. {@see
 * self::connectionStatus()} carries the state ('unreachable' is the
 * value the schema-1.8 `summary.ml_status` slot surfaces).
 * The latch is keyed on REACHABILITY evidence, not model quality: a
 * sidecar that answers HTTP — even with junk, non-2xx, or a
 * deadline-missed reply after an earlier good response — keeps the
 * established engine-S20 per-pair null-verdict tolerance untouched.
 * Since once-S45 (php-dup-finder-once-111) the stream leg runs on
 * Util\Http's DETAILED transports, so a stream-leg dial that produced
 * ANY status line (a 429, a 5xx, a late-but-headed reply) proves an
 * answering endpoint too; only a dial that carried no headers at all
 * still reads as silence-to-date (status 0: no response EVER on this
 * instance → the probe failed → unreachable; once one has answered,
 * later nulls are verdict fallbacks, not reachability verdicts —
 * documented residual: a mid-run header-less death on that leg is
 * indistinguishable from a lying body). THE 429 MEANING: a throttled
 * sidecar is reachable and busy — it never latches the client; {@see
 * self::lastCallRateLimited()} and {@see self::lastRetryAfterSec()}
 * carry that verdict to the worker tier, which answers with ONE
 * bounded, jittered retry after a wait instead of the per-pair
 * re-POST storm the finding named (INTEG-06).
 *
 * "Malformed" is enforced strictly since engine-S20 (php-dup-finder-
 * engine-013/014): every verdict number — similarity/confidence in
 * either endpoint, positional or named — must clear the shared
 * closed-[0,1] domain fence {@see MlClient::coerceUnitFloat()} (INF,
 * NaN, booleans, arrays and out-of-domain numbers refuse instead of
 * laundering through a cast), and a batch response is consumed only
 * when its results list is positionally aligned with the request —
 * exact count under sequential keys, because the consumers index it
 * by pair position and cannot see a mid-list shortening.
 *
 * **Security**
 *
 * URL validation is split in two doors (once-S54, php-dup-finder-
 * once-076/083/084). Config ADMISSION validates SHAPE ONLY through
 * {@see self::pairUrlAdmissionError()}: scheme, host grammar,
 * canonical-literal bracket pairing, numeric shorthands, and the
 * refused-address bit matrix — all WITHOUT touching a resolver, so a
 * planted `.phpdup.json` cannot turn config validation into a
 * blocking DNS lookup (stall or exfil channel). Hostnames are
 * deferred to dial time. The DIAL door {@see
 * self::pairEndpointDecision()} then performs the one resolver walk
 * per client (memoized, engine-S21 economics kept) and fail-closes
 * on zero records or any refused record — the embedded-IPv4 classes
 * (NAT64 64:ff9b::/96, 6to4 2002::/16, Teredo 2001:0000::/32) ride the
 * ONE shared matrix both clients consult, {@see RefusedAddressMatrix}
 * (engine-S19: the once-083-era "the shared gate predates NAT64" split
 * is what let one refusal truth drift between the twins).
 * By default the refused space is the full engine-012 list; the
 * opt-in `ml_pair_allow_private` (root config key, default off,
 * root-config only for the file spelling — the argv twin
 * `--ml-pair-allow-private` registered at shell-S43; both spellings
 * merge in ConfigLoader::load into the one admission door) admits the
 * PRIVATE families
 * (loopback, RFC 1918, CGNAT, link-local, ULA, embedded copies
 * thereof) for the documented local-sidecar topology, while the
 * non-private reserved spaces (0.0.0.0/8, 192.0.0.0/24,
 * 198.18.0.0/15, multicast/reserved) stay refused either way. The
 * transports pin the checked addresses and cap response bodies per
 * engine-S19b (see {@see MlClient::curlPinEntries()} / {@see
 * MlClient::pinnedStreamRequest()} and MAX_RESPONSE_BYTES); since
 * once-S89 both Ml clients run their POST legs through the single
 * shared transport in {@see \Phpdup\Util\Http}, so the curl/stream
 * mechanics that had drifted apart between the twins cannot drift
 * again; and since once-S92 both transports enforce the instance's
 * timeout as a TOTAL transfer deadline (php-dup-finder-once-115) —
 * a stalled, dripping, or length-lying sidecar reply is refused
 * whole, falling back to the AST tiers instead of being waited on
 * indefinitely or laundered upward as a short body. Callers
 * wanting tighter policy should prefilter the URL.
 *
 * **Per-instance economics (engine-S21, php-dup-finder-engine-032)**
 *
 * The base URL is fixed at construction, so the two endpoints differ
 * only by path — and the gate decision carries only host, port and the
 * checked addresses. The client therefore computes the gate decision
 * at most ONCE per instance ({@see self::endpointDecision()}), refusals
 * included: the old per-`score()` `dns_get_record` walk is gone from
 * the serial pair path. The curl transport additionally rides ONE
 * reused handle ({@see self::sharedCurlHandle()}) per instance, so
 * keep-alive folds the TCP(+TLS) handshake of later pairs into the
 * first one while the sidecar holds the connection open. Consequences,
 * stated honestly: a sidecar whose DNS moves mid-run stays pinned to
 * the first gate-checked address until a fresh client is constructed
 * (pre-S21 the per-call re-check could follow the move — but under the
 * S19b pin it could never dial an *unchecked* record either way), and
 * the handle is fork-guarded: a client inherited across
 * `pcntl_fork()` re-initialises it in the child, so no curl handle is
 * ever driven by two processes.
 */
final class MlPairClient implements BatchPairScorer
{
    /**
     * @param string $baseUrl Sidecar URL prefix ('' = disabled).
     * @param int    $timeoutSec TOTAL transfer deadline per endpoint call,
     *        enforced by BOTH transports (php-dup-finder-once-115,
     *        landed by once-S92): natively in-call on curl
     *        (CURLOPT_TIMEOUT) and on the stream leg by
     *        {@see \Phpdup\Util\Http::streamPost()}'s deadline
     *        machinery — in-call body-read loop on the PHP >= 8.4
     *        arm, refusal-granularity total + declared-length
     *        cross-check on every arm. A reply that is late or cut
     *        short therefore yields a null verdict (fallback to the
     *        AST tiers), never a slow-but-successful or truncated
     *        one. <= 0 keeps the transports' own per-operation
     *        defaults with no total bound.
     */
    public function __construct(
        private readonly string $baseUrl,
        private readonly int $timeoutSec = 5,
        private readonly PairFeatures $features = new PairFeatures(),
        // once-S54: admit sidecar URLs in the PRIVATE address families
        // (loopback, RFC 1918, CGNAT, link-local, ULA) — the documented
        // local-sidecar topology. Default false keeps the full engine-012
        // refusal posture ([OWNER] ruling); reserved/non-routable spaces
        // stay refused even when this is true.
        private readonly bool $allowPrivate = false,
    ) {
    }

    /**
     * Config-admission door for the pair tier: validate SHAPE, never DNS.
     *
     * once-S54 (php-dup-finder-once-076/083/084). The old admission
     * reused {@see MlClient::isAllowedUrl()}, which resolves hostnames
     * fail-closed at check time — turning every `phpdup analyze` /
     * `--validate-config` over an attacker-planted `.phpdup.json` into
     * a blocking resolver query to an attacker-chosen name (a
     * DNS-exfil / stall channel that fires long before any pair is
     * scored), and refusing the documented `127.0.0.1` / RFC 1918
     * sidecar topology with a message naming only `0.0.0.0`.
     *
     * This door performs ZERO resolver calls by construction (no
     * dns_get_record / gethostbynamel / gateUrl reachable from this
     * method — pinned structurally by tests/Unit/Cli/
     * MlPairUrlValidationTest) and decides four things:
     *
     * - http(s) scheme only; explicit non-empty host;
     * - canonical IP literals carry the full refused-space bit matrix
     *   under the `allowPrivate` policy (0/8, RFC 1918, CGNAT,
     *   loopback, link-local, 192.0.0/24, 198.18/15, multicast/
     *   reserved, plus IPv4 embedded in ::/96, ::ffff:/96, the NAT64
     *   64:ff9b::/96 well-known prefix — the class
     *   php-dup-finder-once-083 caught the shared matrix missing — and
     *   the 6to4 2002::/16 and Teredo 2001:0000::/32 embeddings
     *   once-193 added; the matrix itself is the one shared home,
     *   {@see RefusedAddressMatrix}, engine-S19);
     * - `localhost` / `*.localhost` are refused by name without
     *   resolution unless opted in;
     * - bare hostnames are grammar-checked only. Resolution — with the
     *   same bit matrix over every record, fail-closed on zero
     *   records — happens once at DIAL time inside the client
     *   ({@see self::pairEndpointDecision()}), where the result is
     *   also the pin the transport connects to. A name that refuses
     *   late costs one bounded transport timeout, never a stalled
     *   validation run.
     *
     * inet_aton numeric shorthands (`2130706433`, `0x7f000001`,
     * `127.1`, `0177.0.0.1`) are refused in BOTH policies: they are a
     * canonicality hazard (gate-vs-transport divergence,
     * php-dup-finder-engine-012), not a privacy question.
     *
     * @return null|string Null on admission, or a reason sentence that
     *         NAMES the refused space and the opt-in root config key
     *         (`ml_pair_allow_private`) when a policy refusal is what
     *         rejected the URL.
     */
    public static function pairUrlAdmissionError(string $endpointUrl, bool $allowPrivate = false): ?string
    {
        $parts = parse_url($endpointUrl);
        if (!is_array($parts)) {
            return 'ml_pair_url is not a parseable URL';
        }
        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        if ($scheme !== 'http' && $scheme !== 'https') {
            $shown = $scheme === '' ? 'no scheme' : "scheme '$scheme'";
            return "ml_pair_url must be an http(s) URL (got $shown)";
        }
        $host = (string)($parts['host'] ?? '');
        if ($host === '') {
            return 'ml_pair_url must have a non-empty host';
        }
        $bracketed = str_starts_with($host, '[');
        if ($bracketed) {
            // Strip IPv6 brackets — parse_url keeps them (e.g. '[::1]').
            $host = trim($host, '[]');
        }
        if ($host === '') {
            return 'ml_pair_url must have a non-empty host';
        }
        $host = strtolower($host);

        // RFC 6761 special-use names: decided by name, never by resolver.
        if ($host === 'localhost' || str_ends_with($host, '.localhost')) {
            return $allowPrivate
                ? null
                : 'ml_pair_url targets the localhost special-use name, refused by default policy; '
                    . self::optInGuidance();
        }

        $bytes = inet_pton($host);
        if ($bytes !== false) {
            // Canonical literal. URL syntax pairs brackets with IPv6 and
            // bare text with IPv4; a mismatch is malformed, and the
            // transports would classify it differently than the gate —
            // refuse before the bit matrix can be consulted on ambiguous
            // bytes.
            if ((strlen($bytes) === 16) !== $bracketed) {
                return $bracketed
                    ? 'ml_pair_url host is bracketed but not valid IPv6 text'
                    : 'ml_pair_url host is a bracket-less IPv6 literal; IPv6 hosts must be bracketed';
            }
            $refused = self::refusedAddressReason($bytes, $allowPrivate);
            if ($refused === null) {
                return null;
            }
            // Honest guidance split: the opt-in admits the PRIVATE
            // families; reserved space is refused regardless, and the
            // message says so instead of offering a dead lever.
            if ($allowPrivate) {
                return 'ml_pair_url targets ' . $refused . ' space, which ml_pair_allow_private does not admit';
            }
            if (self::refusedAddressReason($bytes, true) !== null) {
                return 'ml_pair_url targets ' . $refused . ' space, refused by policy that even '
                    . 'ml_pair_allow_private does not admit';
            }
            return 'ml_pair_url targets ' . $refused . ' space, refused by default policy; ' . self::optInGuidance();
        }
        if ($bracketed) {
            return 'ml_pair_url host is bracketed but not valid IPv6 text';
        }
        if (self::looksLikeNumericShorthand($host)) {
            return 'ml_pair_url host is an inet_aton numeric shorthand (hex/decimal/octal/partial dotted form), '
                . 'not a canonical IP literal; write the address in canonical dotted-quad form or use a hostname';
        }
        if (preg_match('/^[a-z0-9._\-]+$/', $host) !== 1) {
            return 'ml_pair_url host is not a valid hostname or IP literal';
        }
        // Bare name: admitted on shape. Resolution and the same bit
        // matrix run once at dial time (pairEndpointDecision), fail-
        // closed — admission never calls a resolver.
        return null;
    }

    /**
     * Dial door: the memoized endpoint decision this client will pin
     * and connect to. Returns the gateUrl-shaped decision (host, port,
     * checked addresses) or null to refuse every pair.
     *
     * @return null|array{host: string, port: int, addresses: list<string>}
     */
    public static function pairEndpointDecision(string $endpointUrl, bool $allowPrivate = false): ?array
    {
        if (self::pairUrlAdmissionError($endpointUrl, $allowPrivate) !== null) {
            return null;
        }
        $authority = self::pairAuthority($endpointUrl);
        if ($authority === null) {
            return null; // unreachable: admission accepted the shape
        }
        [$host, $port] = $authority;

        if (inet_pton($host) !== false) {
            // Canonical literal — nothing to resolve; the address the
            // matrix classified is exactly the address the transport
            // dials (engine-S19b pin property holds trivially).
            return ['host' => $host, 'port' => $port, 'addresses' => [$host]];
        }

        if (!$allowPrivate) {
            // Default policy: the shared fail-closed gate does the walk
            // (its per-name economics were never the once-076 problem —
            // ADMISSION was), and every record it returns is
            // re-classified through the matrix so the door's own view
            // of the bytes is always consulted. Since engine-S19 both
            // doors read the ONE RefusedAddressMatrix law (NAT64, 6to4
            // and Teredo embeddings included), this leg is a belt over
            // the shared gate rather than a patch for a weaker one.
            $decision = MlClient::gateUrl($endpointUrl);
            if ($decision === null) {
                return null;
            }
            foreach ($decision['addresses'] as $address) {
                $bytes = inet_pton($address);
                if ($bytes === false || self::refusedAddressReason($bytes, false) !== null) {
                    return null;
                }
            }
            return $decision;
        }

        // Opt-in policy: the localhost deny-list no longer applies to
        // names either, so this door walks the resolver itself (same
        // two-backend discipline as gateUrl: dns_get_record for real
        // zones, gethostbynamel for hosts-file names), fail-closed on
        // zero records, and classifies every candidate under the
        // opted-in matrix.
        /** @var list<string> $candidates */
        $candidates = [];
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        if (is_array($records)) {
            foreach ($records as $record) {
                foreach (['ip', 'ipv6'] as $key) {
                    $address = $record[$key] ?? null;
                    if (is_string($address)) {
                        $candidates[] = $address;
                    }
                }
            }
        }
        if ($candidates === []) {
            $hostsFile = @gethostbynamel($host);
            if (is_array($hostsFile)) {
                $candidates = $hostsFile;
            }
        }
        if ($candidates === []) {
            return null;
        }
        foreach ($candidates as $address) {
            $bytes = inet_pton($address);
            if ($bytes === false || self::refusedAddressReason($bytes, true) !== null) {
                return null;
            }
        }
        return ['host' => $host, 'port' => $port, 'addresses' => $candidates];
    }

    /**
     * The refused-space bit matrix over an inet_pton wire form, as
     * policy sentences. Null means "admitted under this policy".
     *
     * The matrix lives in {@see RefusedAddressMatrix} — the ONE shared
     * home (engine-S19/once-193: 6to4 2002::/16 and Teredo
     * 2001:0000::/32 embeddings join the NAT64 64:ff9b::/96 class the
     * once-083 work introduced here, and both clients now consult the
     * identical law instead of two drifting copies). The door's split
     * between always-refused reserved space and the private families
     * ml_pair_allow_private admits rides the allowPrivate parameter
     * unchanged (once-108/once-S39 refusal grammar preserved).
     */
    private static function refusedAddressReason(string $bytes, bool $allowPrivate): ?string
    {
        return RefusedAddressMatrix::refusedReason($bytes, $allowPrivate);
    }

    /**
     * Lower-cased, bracket-stripped authority + effective port of an
     * admission-shaped URL. Only call after pairUrlAdmissionError()
     * accepted the URL; null is a defensive never-branch.
     *
     * @return null|array{0: string, 1: int}
     */
    private static function pairAuthority(string $endpointUrl): ?array
    {
        $parts = parse_url($endpointUrl);
        if (!is_array($parts)) {
            return null;
        }
        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        $host   = (string)($parts['host'] ?? '');
        if ($host === '' || ($scheme !== 'http' && $scheme !== 'https')) {
            return null;
        }
        $host = strtolower(trim($host, '[]'));
        if ($host === '') {
            return null;
        }
        return [$host, (int)($parts['port'] ?? ($scheme === 'https' ? 443 : 80))];
    }

    private static function optInGuidance(): string
    {
        return 'set the root config key ml_pair_allow_private to admit private-range '
            . 'sidecar addresses, or point ml_pair_url (CLI: --ml-pair-url) at a public address';
    }

    /**
     * once-S82 (php-dup-finder-once-188): the ONE transport-identity
     * policy this repo's ML-family clients ride — every outbound dial
     * leg (this class's curl seam AND stream seam, LlmClient's legs,
     * and MlClient's safety legs since once-153) sends a stable,
     * versioned User-Agent instead of the transports' per-host defaults
     * (`curl/8.x` on the cURL leg, `PHP/8.x` on the stream wrapper),
     * which name the runtime, not the tool, and change with the host.
     *
     * The value joins the single-source family UpdateCommand set for
     * the self:update leg (once-S30, REL-11 half): product token
     * `phpdup/` + {@see Version::STRING} — the one identity constant
     * the version-parity CI job binds to the release tag — followed by
     * the tier token, so a sidecar access log can tell the dialling
     * tier — pair scoring, audit annotation, cluster safety — with one
     * grep: match `phpdup/` for all
     * phpdup traffic, `phpdup/<version> ml-pair` for this client's
     * endpoints specifically (docs/ML.md, "Transport identity").
     *
     * The header rides as a plain request-header line so BOTH
     * transports thread it unchanged: {@see Http::curlPostDetailed()}
     * appends it to the CURLOPT_HTTPHEADER block (a User-Agent entry
     * there replaces libcurl's own default), and {@see
     * Http::streamPostDetailed()} appends it to the pin's header block
     * (the wrapper sends its PHP-default UA only when the caller's
     * headers carry none — probe-verified on 8.3: exactly one
     * User-Agent line arrives).
     *
     * Deliberately a METHOD, not a constant: this class owns no
     * constants at all (the engine-012/once-112 census in
     * MlPairClientTest forbids minting one), and identity is policy,
     * not payload.
     *
     * @param string $tier role token naming the dialling tier to the
     *                     sidecar log ('ml-pair' for this client,
     *                     'llm-audit' for {@see LlmClient}, 'ml-safety'
     *                     for {@see MlClient}'s /score legs)
     *
     * @return list<string> the request-header lines every leg sends
     */
    public static function transportHeaders(string $tier = 'ml-pair'): array
    {
        return ['User-Agent: phpdup/' . Version::STRING . ' ' . $tier];
    }

    /**
     * Does $host consist purely of decimal/hex/octal components — i.e.
     * an inet_aton numeric form that failed canonical parsing? Same
     * shape test the shared gate applies (php-dup-finder-engine-012);
     * duplicated rather than widened visibility so neither class can
     * drift the other's refuse list.
     */
    private static function looksLikeNumericShorthand(string $host): bool
    {
        return preg_match('/^(?:[0-9]+|0x[0-9a-f]+)(?:\.(?:[0-9]+|0x[0-9a-f]+))*$/', $host) === 1;
    }

    /**
     * One gate decision per instance (engine-S21). `false` until the
     * first dial resolves it lazily — a client that never scores stays
     * free of any resolver work.
     */
    private bool $gateResolved = false;

    /** @var null|array{host: string, port: int, addresses: list<string>} */
    private ?array $gateDecision = null;

    /**
     * @internal test seam (engine-S21 counting): real dial decisions
     *           computed so far (since once-S54 the counting door is
     *           pairEndpointDecision(); a canonical literal mints the
     *           count without a resolver walk); must stay 1 however
     *           many pairs score() and scoreBatch() dial.
     */
    private int $urlGateCalls = 0;

    /** @var \CurlHandle|null handle owned by the pid in $curlHandlePid */
    private ?\CurlHandle $curlHandle = null;

    private int $curlHandlePid = 0;

    // -----------------------------------------------------------------
    // once-S70 degraded mode (php-dup-finder-once-082): one connect
    // probe, backoff, visible status. The first dispatched dial of
    // the instance doubles as the probe; a REACHABILITY-class failure
    // on it (or any later transport-proven death on the curl leg)
    // latches fallback mode for the rest of the instance's life, so
    // the consumers' per-pair retry loop never re-POSTs a dead
    // endpoint. Plain mutable state (not readonly, no constant — the
    // class-census in MlPairClientTest forbids either).
    // -----------------------------------------------------------------

    /** Latched fallback mode: every later call answers null without dialling. */
    private bool $degraded = false;

    /** True once ANY HTTP response body has come back from this endpoint. */
    private bool $everReached = false;

    /**
     * @internal test seam (once-S70 counting): POSTs actually
     *           dispatched onto a transport (gate refusals and
     *           pinning refusals dial nothing and stay uncounted).
     *           The degraded-mode acceptance pin: a fake-down
     *           sidecar must see EXACTLY 1 however many pairs the
     *           caller scores.
     */
    private int $dialAttempts = 0;

    /** Whether the most recent seam call delegated a real transfer. */
    private bool $lastCallDialled = false;

    /** Which seam performed the most recent dial ('' = none since last call). */
    private string $lastCallLeg = '';

    /**
     * once-S45 (php-dup-finder-once-111): the SHAPE of the most recent
     * dial, surfaced through Util\Http's detailed transports. `lastStatus`
     * is the HTTP status (0 = no status line ever arrived — connect
     * death, fopen failure, or a read that died before headers);
     * `lastRetryAfterSec` is the parsed Retry-After hint the sidecar
     * sent with it (null = none sent/none usable). Both seams reset
     * them at entry, so a call that dialled nothing answers "no
     * information", never a stale verdict. The pair tier's backoff
     * consumer is {@see \Phpdup\Parallel\PairScoreWorker}.
     */
    private int $lastStatus = 0;

    private ?int $lastRetryAfterSec = null;

    /**
     * Writer for the one-time degrade notice — php://stderr resolved
     * lazily by {@see self::errorWriter()}; the property is a test
     * seam so pins can assert on the ACTUAL writer, not a mirror.
     * Left un-narrowed on purpose: a `resource|null` annotation would
     * invite the static analyser to collapse it to null, since
     * in-class code only ever READS it and the resource arrives from
     * outside the class (MlPairClientTest's once-S70 capture helper).
     */
    private mixed $errorStream = null;

    /**
     * The memoized gate decision for this instance's authority.
     *
     * host/port/addresses derive from the URL string alone (the path
     * never enters the decision), so gating the representative
     * `/score-pair` URL decides identically for `/score-batch` — one
     * resolver walk per client, verdict cached (engine-S21 economics).
     * once-S54: the walk goes through this class's own pair door
     * ({@see self::pairEndpointDecision()}), which keeps the shared
     * gate's default-policy behavior for names, adds the NAT64 class,
     * and honors the instance's `allowPrivate` opt-in.
     *
     * @return null|array{host: string, port: int, addresses: list<string>}
     */
    private function endpointDecision(): ?array
    {
        if (!$this->gateResolved) {
            $this->gateResolved = true;
            $this->urlGateCalls++;
            $this->gateDecision = self::pairEndpointDecision(
                rtrim($this->baseUrl, '/') . '/score-pair',
                $this->allowPrivate,
            );
        }
        return $this->gateDecision;
    }

    /**
     * The instance's single curl handle, (re)initialised as needed.
     *
     * engine-S21: reuse is what turns "fresh TCP/TLS handshake per
     * pair" into one handshake for the instance's lifetime. The fork
     * guard makes the per-fork isolation the PairScoreWorker comment
     * promises structural rather than call-order-dependent: a handle
     * object inherited across pcntl_fork() is discarded here (its fd
     * copy closes in this address space; the forker keeps its own) and
     * the child re-initialises. No curl_close anywhere — GC closes the
     * handle with the client (deprecated in 8.5, no-op since 8.0).
     */
    private function sharedCurlHandle(): ?\CurlHandle
    {
        $pid = (int)\getmypid();
        if ($this->curlHandle !== null && $this->curlHandlePid === $pid) {
            return $this->curlHandle;
        }
        $this->curlHandle = null;
        $ch = curl_init();
        if ($ch === false) {
            return null;
        }
        $this->curlHandle = $ch;
        $this->curlHandlePid = $pid;
        return $ch;
    }

    /**
     * Score a `(A, B)` block pair via the remote model.
     *
     * @return array{similarity: float, confidence: float}|null Null when
     *         disabled, the URL is rejected, or the service returns
     *         malformed data.
     */
    #[\Override]
    public function score(Block $a, Block $b): ?array
    {
        if ($this->baseUrl === '') {
            return null;
        }
        // once-S45: a call that never dials must not inherit the answer
        // shape of an earlier one — clear the stamps first.
        $this->lastStatus        = 0;
        $this->lastRetryAfterSec = null;
        if ($this->degraded) {
            return null; // once-S70 fallback mode: the probe already failed, no re-dial
        }
        $url = rtrim($this->baseUrl, '/') . '/score-pair';
        $decision = $this->endpointDecision();
        if ($decision === null) {
            return null;
        }

        try {
            // shell-S50: shared venue, outbound posture (see LlmClient::postJson).
            $body = Json::encode($this->features->extract($a, $b));
        } catch (JsonException) {
            return null;
        }

        $resp = $this->transportPost($url, $body, $decision);
        if ($resp === null) {
            return null;
        }
        return $this->parseVerdict($resp);
    }

    /**
     * Decode one /score-pair verdict body into a trusted pair verdict.
     *
     * engine-S20 (php-dup-finder-engine-013): `similarity` and
     * `confidence` pass the shared closed-[0,1] domain fence {@see
     * MlClient::coerceUnitFloat()}. The old bare `(float)` casts
     * laundered `1e999` → INF past the `>= mlPairThreshold` gate and
     * arrays/garbage → 1.0/0.0 as plausible verdicts; now any of those
     * shapes voids the verdict (null) and the pair falls back to the
     * AST tiers — no edge minted on an attacker-made number.
     *
     * once-S90 (php-dup-finder-once-113) closes the finding's
     * asymmetry leg: this sibling of parseBatchVerdicts() must refuse
     * exactly the values that one refuses — a junk number can never
     * be laundered by one endpoint and fenced by the other. The
     * symmetry is permanently pinned: MlPairClientTest drives a fuzz
     * list of refused verdict values through BOTH endpoints in BOTH
     * the named and the positional spelling, and a token census
     * proves the shared fence is this class's ONLY verdict-domain
     * logic (zero float casts, zero floatval/settype anywhere).
     *
     * @return array{similarity: float, confidence: float}|null
     */
    private function parseVerdict(string $resp): ?array
    {
        try {
            $decoded = json_decode($resp, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
        if (!is_array($decoded)) {
            return null;
        }
        $similarity = MlClient::coerceUnitFloat($decoded['similarity'] ?? null);
        $confidence = MlClient::coerceUnitFloat($decoded['confidence'] ?? null);
        if ($similarity === null || $confidence === null) {
            return null;
        }
        return ['similarity' => $similarity, 'confidence' => $confidence];
    }

    /**
     * Score multiple `(A, B)` block pairs in a single HTTP request.
     *
     * engine-S05 (php-dup-finder-engine-004): this method is the
     * {@see BatchPairScorer} capability the serial Clusterer lane now
     * probes — implementing it (not the method's existence) is what
     * arms the batched lane; bare {@see PairScorer} doubles keep the
     * per-pair degradation lane there.
     *
     * Uses the /score-batch endpoint. Each `pairs` entry is ONE
     * combined feature vector — the same shape {@see self::score()}
     * POSTs to /score-pair (`feature_version` + the exact 11 fields of
     * {@see PairFeatures::WIRE_KEYS}), listed in request order:
     *   POST /score-batch
     *   { "pairs": [ {<combined vector>}, ... ] }
     *
     * php-dup-finder-once-052: the old text promised nested
     * `[features_a, features_b]` per-block tuples. The extractor has
     * never emitted that shape — the merged vector is the wire, and
     * the request built here is now pinned against the const by
     * `MlPairClientTest::testBatchRequestCarriesOneCombinedVectorPerPair`.
     *
     * Server responds, one entry per requested pair:
     *   { "results": [ [similarity, confidence] | {"similarity":…,"confidence":…}, ... ] }
     *
     * Either entry spelling decodes: a named object, or a positional
     * list whose FIRST TWO elements are similarity and confidence
     * (trailing fields are ignored). An entry that is not an array,
     * carries fewer than two fields, or whose numbers fail the shared
     * fence degrades to a null slot — that pair then receives no
     * ML-tier edge while its neighbours keep their verdicts
     * (engine-S20, php-dup-finder-engine-013).
     *
     * The results list is CONTRACTUALLY ORDERED: entry i answers pair
     * i (engine-S20, php-dup-finder-engine-014). A response whose
     * results are not a sequential list of exactly count($pairs)
     * entries is voided whole (null) — consumers index it positionally
     * and a mid-list shortening would silently pair one block's
     * features with another pair's verdict.
     *
     * Falls back to null on any error so callers can retry individually.
     * E-22 (php-dup-finder-once-061) excepts one shape: an answer whose
     * SIZE is what failed — a body the transport refused at the response
     * ceiling (curl legs end in the 2xx range, the stream leg aborts
     * over-cap bodies after their status line) or a 413 the sidecar
     * itself returns for an oversized request — is PAGED by halving: the
     * batch splits in two and both halves dial again, their aligned
     * lists merged back in positional order (one dial per node, a fixed
     * 256-dial allowance for the whole paging tree). That keeps the fork
     * lane — whose chunk sizes this class cannot influence — off the
     * per-pair storm without ever voiding a page mid-tree: a half that
     * still cannot answer returns the whole call null, exactly the old
     * contract. Non-size failures (connect death under the once-S70
     * latch, 429 throttles, junk-200 decodes, misaligned lists) are NOT
     * paged — they keep their established one-dial-then-null shapes.
     *
     * @param list<array{0: Block, 1: Block}> $pairs
     * @return list<array{similarity: float, confidence: float}|null>|null
     *         Null on transport error or malformed response.
     */
    #[\Override]
    public function scoreBatch(array $pairs): ?array
    {
        if ($this->baseUrl === '' || $pairs === []) {
            return null;
        }
        // once-S45: no-dial answers carry no rate-limit shape (see score()).
        $this->lastStatus        = 0;
        $this->lastRetryAfterSec = null;
        if ($this->degraded) {
            return null; // once-S70 fallback mode: the probe already failed, no re-dial
        }
        $url = rtrim($this->baseUrl, '/') . '/score-batch';
        $decision = $this->endpointDecision();
        if ($decision === null) {
            return null;
        }

        // E-22: the allowance is shared by the whole paging tree (each
        // dialled node spends one), so a pathological sidecar can slow
        // the paging but never out-dial the per-pair storm it replaces.
        $dialsLeft = 256;

        return $this->dialBatchPage($pairs, $url, $decision, $dialsLeft);
    }

    /**
     * Dial one /score-batch page and, when the answer failed on SIZE,
     * split the request and dial both halves (E-22,
     * php-dup-finder-once-061).
     *
     * Positional alignment is preserved by construction: the split takes
     * the first intdiv(n, 2) pairs and the merge re-concatenates left
     * before right, so the returned list answers $pairs in request order
     * exactly like a single un-split dial would. A half that answers
     * null voids the whole call null — the engine-S20 all-or-nothing
     * alignment contract, so consumers keep a single honest degradation
     * lane (per-pair retry) rather than merging a silent hole.
     *
     * @param list<array{0: Block, 1: Block}> $pairs
     * @param array{host: string, port: int, addresses: list<string>} $decision
     * @param int $dialsLeft shared paging allowance, decremented per dialled node
     * @return list<array{similarity: float, confidence: float}|null>|null
     */
    private function dialBatchPage(array $pairs, string $url, array $decision, int &$dialsLeft): ?array
    {
        $body = $this->encodeBatchBody($pairs);
        if ($body === null) {
            return null;
        }

        $resp = $this->transportPost($url, $body, $decision);
        $dialsLeft--;

        $verdicts = $resp === null ? null : $this->parseBatchVerdicts($resp, count($pairs));
        if ($verdicts !== null) {
            return $verdicts;
        }

        if (count($pairs) < 2 || $dialsLeft <= 0 || !$this->batchAnswerWasCapped($resp)) {
            return null;
        }

        $mid = intdiv(count($pairs), 2);
        $left = $this->dialBatchPage(array_slice($pairs, 0, $mid), $url, $decision, $dialsLeft);
        if ($left === null) {
            return null;
        }
        $right = $this->dialBatchPage(array_slice($pairs, $mid), $url, $decision, $dialsLeft);
        if ($right === null) {
            return null;
        }

        return array_merge($left, $right);
    }

    /**
     * Did the just-returned /score-batch answer fail because of SIZE?
     *
     * E-22 (php-dup-finder-once-061). Only these two shapes page:
     *
     * - a refused body under an HTTP status in the 2xx range — the
     *   transports thread the status even when the body was too big to
     *   accept (curl legs: an over-cap abort after headers; stream legs:
     *   over-cap or length-mismatch refusal after a 2xx status line);
     * - a 413 from the sidecar itself — the reference server's body
     *   bound refusing an oversized REQUEST.
     *
     * A body IN HAND never pages: the decode fence owns that verdict
     * (engine-S20's junk tolerance, pinned live by
     * testMalformedLiveSidecarKeepsPerPairToleranceNeverLatches). 429
     * (throttle — the consumer's backoff lane), other 4xx/5xx and
     * status 0 (connect death — the once-S70 latch lane) keep their
     * one-dial-then-null shapes.
     */
    private function batchAnswerWasCapped(?string $resp): bool
    {
        if ($resp !== null) {
            return false;
        }
        $status = $this->lastStatus;

        return $status === 413 || ($status >= 200 && $status < 300);
    }

    /**
     * The wire cost of scoring ONE pair: the byte length of the exact
     * combined feature vector {@see self::encodeBatchBody()} would carry
     * for this pair, envelope excluded. E-22 (php-dup-finder-once-061)
     * exists so {@see \Phpdup\Clustering\Clusterer} can size its serial
     * batch flushes in bytes against the response ceiling — PairFeatures
     * memoises per block pair, so the estimate and the real batch encode
     * share one extraction. Returns 0 when the vector cannot be encoded
     * (the batch request would fail its own encode the same way; 0 keeps
     * the count lane in charge of that pathological pair).
     */
    public function estimateEntryBytes(Block $a, Block $b): int
    {
        try {
            return strlen(Json::encode($this->features->extract($a, $b)));
        } catch (JsonException) {
            return 0;
        }
    }

    /**
     * once-S70 visible status (php-dup-finder-once-082): what the
     * endpoint machinery knows about this instance's dial life.
     *
     * - 'off'         — no base URL, the client never dials (disabled tier);
     * - 'idle'        — nothing reached a transport yet (no call, or only
     *                   gate/pinning refusals, which are policy verdicts
     *                   rather than liveness evidence);
     * - 'reachable'   — at least one HTTP response body has arrived;
     * - 'unreachable' — the degraded-mode latch fired: a dial attempt
     *                   proved the endpoint unreachable and every later
     *                   call has been answering null from fallback mode
     *                   with zero network work. This is the value the
     *                   schema-1.8 `summary.ml_status` carrier surfaces
     *                   (the emit shipped in the E2 window — design
     *                   history in reviews/exec/once-S70.impl.md).
     */
    public function connectionStatus(): string
    {
        if ($this->baseUrl === '') {
            return 'off';
        }
        if ($this->degraded) {
            return 'unreachable';
        }
        if ($this->everReached) {
            return 'reachable';
        }
        return 'idle';
    }

    /**
     * once-S45 (php-dup-finder-once-111): did the most recent dial of
     * this instance come back HTTP 429 (Too Many Requests)?
     *
     * The backoff contract for consumers: a null verdict from
     * score()/scoreBatch() that reads true here was a THROTTLE, not a
     * failure — the endpoint is up and asking for space, so the right
     * move is one bounded retry after a wait (see
     * {@see \Phpdup\Parallel\PairScoreWorker}'s retry cadence), never
     * a hammering re-POST per candidate and never the once-S70
     * unreachable latch (429s are reachability PROOF; see
     * {@see self::classifyLiveness()}). A dial that never happened
     * (degraded short-circuit, gate refusal) answers false.
     */
    public function lastCallRateLimited(): bool
    {
        return $this->lastStatus === 429;
    }

    /**
     * The sidecar's Retry-After hint for the most recent dial, in whole
     * seconds (null = absent, unparseable, or no dial). Surfaced on any
     * response that carried the header, per Util\Http's detailed
     * transports; consumers must treat it as a FLOOR worth honouring,
     * not a promise to sleep uncapped (PairScoreWorker bounds it).
     */
    public function lastRetryAfterSec(): ?int
    {
        return $this->lastRetryAfterSec;
    }

    /**
     * HTTP status of the most recent dial (0 = no status line arrived:
     * transport death before headers, or a call that dialled nothing).
     */
    public function lastHttpStatus(): int
    {
        return $this->lastStatus;
    }

    /**
     * Build the /score-batch request body: `{"pairs": […]}` with one
     * combined {@see PairFeatures} vector per requested pair, in
     * request order. Extracted as a seam so the wire shape the
     * docblock states is assertable without a network round-trip
     * (php-dup-finder-once-052); the bytes are exactly what the
     * inline construction before it produced.
     *
     * @param list<array{0: Block, 1: Block}> $pairs
     */
    private function encodeBatchBody(array $pairs): ?string
    {
        $payload = [];
        foreach ($pairs as [$a, $b]) {
            $payload[] = $this->features->extract($a, $b);
        }

        try {
            // shell-S50: shared venue, outbound posture (see LlmClient::postJson).
            return Json::encode(['pairs' => $payload]);
        } catch (JsonException) {
            return null;
        }
    }

    /**
     * Decode a /score-batch response into a positionally aligned list
     * of per-pair verdicts — or null to void the whole response.
     *
     * engine-S20 (php-dup-finder-engine-014, alignment): PairScoreWorker
     * consumes the list as `$batchResults[$idx] ?? null`, which pads a
     * missing TAIL but cannot see a shortened or reordered mid-list —
     * every wrong-position entry then weights an ML-tier edge for the
     * wrong pair. The response is therefore accepted only when
     * `results` is a sequential list (array_is_list) of EXACTLY
     * $expectedCount entries; any other shape returns null so the
     * consumer's honest per-pair retry path re-scores every candidate.
     *
     * engine-S20 (php-dup-finder-engine-013, domain): inside an aligned
     * response each entry's numbers — named or positional — clear the
     * shared closed-[0,1] fence {@see MlClient::coerceUnitFloat()} —
     * the same fence score()'s parseVerdict() consults, one coerce
     * fn for both siblings (php-dup-finder-once-113, once-S90). A
     * malformed entry degrades to a null slot without voiding its
     * correctly-scored neighbours — the consumer reads
     * $batchResults[$idx] ?? null inside the aligned list, so a null
     * slot simply means that pair receives no ML-tier edge (skip, not
     * retry: per-pair re-scoring fires only when the whole response
     * voids, per the alignment paragraph above).
     *
     * @return list<array{similarity: float, confidence: float}|null>|null
     */
    private function parseBatchVerdicts(string $resp, int $expectedCount): ?array
    {
        try {
            $decoded = json_decode($resp, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
        if (!is_array($decoded) || !isset($decoded['results']) || !is_array($decoded['results'])) {
            return null;
        }
        $results = $decoded['results'];
        if (!array_is_list($results) || count($results) !== $expectedCount) {
            return null;
        }

        $verdicts = [];
        foreach ($results as $r) {
            if (!is_array($r) || count($r) < 2) {
                $verdicts[] = null;
                continue;
            }
            $similarity = MlClient::coerceUnitFloat($r['similarity'] ?? $r[0] ?? null);
            $confidence = MlClient::coerceUnitFloat($r['confidence'] ?? $r[1] ?? null);
            $verdicts[] = $similarity !== null && $confidence !== null
                ? ['similarity' => $similarity, 'confidence' => $confidence]
                : null;
        }
        return $verdicts;
    }

    /**
     * POST `$body` as JSON to `$url` and return the raw response body.
     *
     * Uses ext-curl when available (richer error reporting and easier
     * to harden) and falls back to streams when not. Returns null on
     * any transport-level failure, non-2xx HTTP response, pinning
     * refusal, or a response larger than MlClient::MAX_RESPONSE_BYTES
     * — and, since once-S92 (php-dup-finder-once-115), on any
     * transfer that misses the instance's total deadline or whose
     * body does not answer its declared Content-Length: a late or
     * cut-short reply refuses whole instead of decoding into a
     * half-truth. Both seams thread the SAME MlClient::MAX_RESPONSE_
     * BYTES ceiling; this class owns no second cap constant (pinned
     * by token census in MlPairClientTest).
     * The pinning and cap policy is shared with MlClient (engine-S19b)
     * and since once-S89 the transport MECHANICS are too — both seam
     * methods below are thin delegations onto Util\Http, this client
     * contributing its fork-guarded reused handle (engine-S21). Since
     * once-S45 the seams ride Util\Http's DETAILED variants and stamp
     * the answer's shape (status / Retry-After) on the instance before
     * returning the body — the null-body policy itself is unchanged.
     *
     * @param array{host: string, port: int, addresses: list<string>} $decision
     * @return string|null Raw response body, or null on transport error or non-2xx response.
     *
     * The seam bookkeeping (lastCallDialled / lastCallLeg) stamped by the legs is a
     * deliberate side effect the liveness classifier reads.
     *
     * @phpstan-impure
     */
    private function postJson(string $url, string $body, array $decision): ?string
    {
        return function_exists('curl_init')
            ? $this->postJsonCurl($url, $body, $decision)
            : $this->postJsonStream($url, $body, $decision);
    }

    /**
     * Transport orchestration seam (once-S70): the ONLY caller-side
     * path score()/scoreBatch() take. Delegates to {@see
     * self::postJson()}, counts real dials for the degraded-mode
     * acceptance pin, and feeds the liveness classifier, which is
     * where the one-probe-then-backoff decision lives. Direct seam
     * calls (the engine-S19b/S92-era transport tests drive the legs
     * that way with forged decisions) never reach this wrapper, so
     * they stay pure transport probes and cannot latch a client.
     *
     * @param array{host: string, port: int, addresses: list<string>} $decision
     *
     * Counters + latch are the point of this wrapper (once-S70).
     *
     * @phpstan-impure
     */
    private function transportPost(string $url, string $body, array $decision): ?string
    {
        $this->lastCallDialled = false;
        $this->lastCallLeg     = '';
        $resp = $this->postJson($url, $body, $decision);
        if ($this->lastCallDialled) {
            $this->dialAttempts++;
        }
        $this->classifyLiveness($resp);
        return $resp;
    }

    /**
     * Read a dial's outcome as LIVENESS evidence and, on a
     * reachability-class failure, latch fallback mode (once-S70).
     *
     * The classification is deliberately narrow — "did this endpoint
     * ever answer, and if it just failed, is the FAILURE transport-
     * level?":
     *
     * - body in hand → reachable, always (a malformed body is the
     *   engine-S20 decode fence's problem, not a liveness one);
     * - curl leg → the reused handle still carries the transfer's
     *   error code: 0 (an HTTP status arrived, refused for
     *   non-2xx/over-cap later in Util\Http) or CURLE_WRITE_ERROR
     *   (bytes were mid-response when the cap aborted them) both
     *   PROVE an answering endpoint; any other errno means the
     *   connection was refused, timed out, or died before a reply
     *   ever started — unreachable;
     * - stream leg → since once-S45 (php-dup-finder-once-111) the
     *   detailed transport surfaces the status line even when the body
     *   is refused, so a stream-leg dial that produced ANY status (a
     *   429, a 500, a late-but-headed reply) proves an answering
     *   endpoint — it marks reached and never latches. What still
     *   collapses to silence (status 0: connect death, fopen failure,
     *   a read that died before headers) keeps the old honest rule:
     *   no response EVER on this instance → the probe failed →
     *   unreachable; an endpoint that has answered before keeps the
     *   per-pair null-verdict tolerance (documented residual: a
     *   mid-run header-less death on this leg is indistinguishable
     *   from a lying body).
     */
    private function classifyLiveness(?string $body): void
    {
        if (!$this->lastCallDialled) {
            return; // refused without dialling: policy verdict, no liveness evidence
        }
        if ($body !== null) {
            $this->everReached = true;
            return;
        }
        if ($this->lastCallLeg === 'curl') {
            $errno = $this->curlHandle === null ? 0 : curl_errno($this->curlHandle);
            if ($errno === 0 || $errno === CURLE_WRITE_ERROR) {
                $this->everReached = true; // HTTP-level answer received
                return;
            }
            $this->enterDegraded("connection error (curl errno $errno)");
            return;
        }
        if ($this->lastStatus > 0) {
            // once-S45: headers arrived on the stream leg — an
            // answering endpoint, whatever the verdict. Pre-detailed
            // transport this shape (a first-answer 429) was the exact
            // false "unreachable" that could kill the tier on a
            // stream-only host.
            $this->everReached = true;
            return;
        }
        if (!$this->everReached) {
            $this->enterDegraded('no HTTP response received');
        }
    }

    /**
     * Latch fallback mode for the rest of this instance's life and
     * make it VISIBLE: one warning line on stderr, emitted exactly
     * once (the guard lives in the callers — a degraded client never
     * classifies again). The line names the authority from the
     * gate decision, never the raw base URL, so a URL that carried
     * userinfo cannot leak credentials through the notice.
     */
    private function enterDegraded(string $why): void
    {
        $this->degraded = true;
        $authority = $this->gateDecision === null
            ? 'endpoint'
            : $this->gateDecision['host'] . ':' . $this->gateDecision['port'];
        $writer = $this->errorWriter();
        if (is_resource($writer)) {
            fwrite($writer, "phpdup: warning: ML pair sidecar $authority unreachable ($why) — "
                . "pair tier disabled for the rest of this run, scoring falls back to the AST tiers "
                . "(status unreachable; exit status unaffected)\n");
        }
    }

    /**
     * Resolve the degrade-notice writer: the injected resource when
     * a test (or embedder) supplied one, else php://stderr — the
     * same "warning on stderr, run keeps going" channel the scanner
     * skip notes and config warnings already use.
     *
     * @return resource|null
     */
    private function errorWriter()
    {
        if (is_resource($this->errorStream)) {
            return $this->errorStream;
        }
        $stderr = @fopen('php://stderr', 'w');
        return $stderr === false ? null : $stderr;
    }

    /**
     * curl seam: pin-computation policy via MlClient (engine-S19b),
     * transport mechanics via Util\Http, connection economics via the
     * one shared handle below (engine-S21 keep-alive). The total
     * deadline is native on this leg: CURLOPT_TIMEOUT bounds the
     * whole transfer in-call (once-S92 wording pin).
     *
     * @param array{host: string, port: int, addresses: list<string>} $decision
     *
     * Stamps the dial bookkeeping the classifier consumes (once-S70).
     *
     * @phpstan-impure
     */
    private function postJsonCurl(string $url, string $body, array $decision): ?string
    {
        $this->lastStatus        = 0;
        $this->lastRetryAfterSec = null;
        $ch = $this->sharedCurlHandle();
        if ($ch === null) {
            return null;
        }
        $pins = MlClient::curlPinEntries($decision);
        if ($pins === null) {
            return null; // pinning refusal: dial nothing (once-S70: no liveness evidence either)
        }
        $this->lastCallDialled = true;
        $this->lastCallLeg     = 'curl';
        // once-S45: the detailed leg — the body policy is identical to
        // the old ?string transport, but the 429/Retry-After shape the
        // sidecar actually sent survives the call for the backoff loop.
        // once-S82: the last argument is the transport identity — the
        // UA line rides CURLOPT_HTTPHEADER and replaces libcurl's
        // host-default.
        $result = Http::curlPostDetailed(
            $url,
            $body,
            $pins,
            $ch,
            $this->timeoutSec,
            MlClient::MAX_RESPONSE_BYTES,
            self::transportHeaders(),
        );
        $this->lastStatus        = $result['status'];
        $this->lastRetryAfterSec = $result['retryAfterSec'];
        return $result['body'];
    }

    /**
     * stream seam: rewrite policy via MlClient::pinnedStreamRequest(),
     * transport mechanics — including the PHP-version split and the
     * LegacyStreamPost isolation that keeps the deprecated magic-
     * variable COMPILED read out of every file loaded on >= 8.5 (the
     * CI-85 leg-5 lesson, and the divergence php-dup-finder-once-112
     * caught between the twins) — live once in Util\Http::streamPost().
     * That is also where the total-deadline conversion of this leg's
     * historically per-read-inactivity timeout lives (once-S92,
     * php-dup-finder-once-115; see the streamPost docblock for the
     * per-arm granularities).
     *
     * @param array{host: string, port: int, addresses: list<string>} $decision
     *
     * Stamps the dial bookkeeping the classifier consumes (once-S70).
     *
     * @phpstan-impure
     */
    private function postJsonStream(string $url, string $body, array $decision): ?string
    {
        $this->lastStatus        = 0;
        $this->lastRetryAfterSec = null;
        $pin = MlClient::pinnedStreamRequest($url, $decision);
        if ($pin === null) {
            return null; // rewrite refusal: dial nothing (once-S70: no liveness evidence either)
        }
        $this->lastCallDialled = true;
        $this->lastCallLeg     = 'stream';
        // once-S45: the detailed leg — a stream-leg 429 now carries its
        // status/hint up to the classifier and the worker instead of
        // collapsing into the old "silence up to now" residual.
        // once-S82: the last argument is the transport identity — the
        // UA line appends to the pin's header block, and the wrapper
        // sends its PHP-default UA only when none is supplied.
        $result = Http::streamPostDetailed(
            $pin,
            $body,
            $this->timeoutSec,
            MlClient::MAX_RESPONSE_BYTES,
            self::transportHeaders(),
        );
        $this->lastStatus        = $result['status'];
        $this->lastRetryAfterSec = $result['retryAfterSec'];
        return $result['body'];
    }

    /**
     * @internal retained as the thin delegate MlPairClientTest's
     *           reflection pin (engine era, parseStatusCode matrix)
     *           reaches; the parsing lives once in Util\Http
     *           (once-S89).
     *
     * @param array<string> $headers
     * @phpstan-ignore method.unused (deliberately retained reflection seam, reached only from tests)
     */
    private function parseStatusCode(array $headers): int
    {
        return Http::parseStatusCode($headers);
    }
}
