<?php
declare(strict_types=1);

namespace Phpdup\Ml;

use JsonException;
use Phpdup\Clustering\Cluster;
use Phpdup\Util\Http;
use Phpdup\Util\Json;

/**
 * HTTP client for an external ML scoring service.
 *
 * The service is intentionally out-of-process — phpdup's hot path
 * stays PHP; the model lives in Python (or any sidecar) and is
 * accessed over HTTP. Phpdup ships only the contract:
 *
 *   POST /score
 *   {
 *     "cluster_id": "F6173f8e7fbff89aa",
 *     "similarity": 0.93,
 *     "members": <int>,
 *     "holes": <int>,
 *     "pattern_tags": ["sql-builder", …]
 *   }
 *
 *   →  { "safety": 0.71, "anomaly": 0.12 }
 *
 * Both numbers are parsed into the closed unit interval before they
 * can influence anything (engine-S20, php-dup-finder-engine-013): a
 * sidecar answering with INF, NaN, booleans, arrays or out-of-domain
 * values is treated exactly like a malformed response — a null
 * verdict and a local fallback — never a laundered score.
 *
 * Falls back gracefully when the server is unreachable: returns null
 * so callers fall back to {@see \Phpdup\Reporting\SafetyScorer}.
 *
 * Security
 * --------
 * The base URL is config-supplied, so it is treated as
 * remote-controlled. {@see MlClient::isAllowedUrl()} enforces:
 *
 * - http(s) scheme only (no `file://`, `gopher://`, `ftp://`, …);
 * - a well-formed URL with an explicit host;
 * - the host is either a CANONICAL IP literal (inet_pton syntax only —
 *   the `inet_aton` shorthands `0x7f000001`, `2130706433`, `127.1`,
 *   `0177.0.0.1` are refused, php-dup-finder-engine-012) or a name
 *   that resolves to at least one A/AAAA record — unresolvable names
 *   are refused fail-closed;
 * - every candidate address (literal or resolved) clears the refused-
 *   address-space bit checks listed on {@see MlClient::isAllowedUrl()}.
 *
 * Transport legs (engine-S19b, closing engine-012 hole c + engine-015):
 * the addresses checked here are the addresses connected to. The curl
 * transport pins them via CURLOPT_RESOLVE; the stream transport — whose
 * wrapper has no resolve-pinning option — rewrites a named host to the
 * first checked address, carries the original authority in an explicit
 * Host header, and keeps https certificate identity via ssl.peer_name.
 * Response bodies are capped at MAX_RESPONSE_BYTES on both transports
 * (curl write-callback abort; stream bounded read). The two legs run
 * through the shared Util\Http transport (once-S89), so this client and
 * MlPairClient can no longer drift transport code. Both legs also
 * thread MlPairClient::transportHeaders('ml-safety') (once-153), so a
 * safety dial is as greppable in a sidecar log as a pair or audit one
 * — the transport-identity promise now covers this class on the wire,
 * not just in its mechanics. Callers that need a tighter policy (e.g.
 * only specific hostnames) can still prefilter the URL before
 * constructing the client.
 *
 * Per-instance economics (engine-S21, php-dup-finder-engine-032): the
 * base URL is fixed at construction, so the gate decision (host, port,
 * checked addresses — the path never enters it) is computed at most
 * ONCE per client and reused, refusals included. The old per-call
 * re-check walked the resolver on every score(); a sidecar whose DNS
 * moves mid-run now stays pinned to the first checked address until a
 * fresh client is constructed — under the S19b pin the per-call
 * re-check could never have dialed an unchecked record anyway, so the
 * only thing the memo gives up is following a legitimate relocation.
 * (The pair client additionally reuses one curl handle for keep-alive;
 * the cluster path dials once per cluster and gains nothing from it.)
 *
 * Wire-or-delete census note (once-S70, php-dup-finder-once-082): this
 * class stays WIRED, with zero behavior change from that step. Its
 * statics are the load-bearing shared machinery — gateUrl/isAllowedUrl
 * back the CLI's --ml-pair-url admission check, curlPinEntries/
 * pinnedStreamRequest/MAX_RESPONSE_BYTES/coerceUnitFloat are consumed
 * by MlPairClient on every leg — while the instance safety-scoring API
 * above is library-facing: no pipeline stage constructs it (repo-wide
 * reference census in reviews/exec/once-S70.impl.md), its contract
 * lives pinned by MlClientTest, and once-S89 already ruled the same
 * way when collapsing the twins' transports. The once-082
 * one-probe-backoff degradation therefore belongs to (and landed on)
 * the pair client, the class the pipeline actually dials.
 */
final class MlClient
{
    /**
     * Hard bound on response-body bytes the transports will buffer
     * (php-dup-finder-engine-015: a hostile sidecar behind an allowed
     * URL used to grow per-worker RSS without bound — measured +129 MB
     * from a 64 MB body). Public so MlPairClient shares the same cap
     * and the two clients can never drift it.
     */
    public const MAX_RESPONSE_BYTES = 1_048_576;

    /**
     * @param string $baseUrl    HTTP(S) URL prefix of the scoring service. Empty = disabled.
     * @param int    $timeoutSec Total read timeout passed to the HTTP context.
     */
    public function __construct(
        private readonly string $baseUrl,
        private readonly int $timeoutSec = 5,
    ) {
    }

    /**
     * One gate decision per instance (engine-S21, removing the per-call
     * isAllowedUrl re-check of php-dup-finder-engine-032). `false` until
     * the first score() resolves it lazily — a client that never scores
     * performs no resolver work at all.
     */
    private bool $gateResolved = false;

    /** @var null|array{host: string, port: int, addresses: list<string>} */
    private ?array $gateDecision = null;

    /**
     * @internal test seam (engine-S21 counting): real gateUrl() runs so
     *           far; must stay 1 however many clusters score() dials.
     */
    private int $urlGateCalls = 0;

    /**
     * The memoized gate decision for this instance's single endpoint.
     *
     * @return null|array{host: string, port: int, addresses: list<string>}
     */
    private function endpointDecision(): ?array
    {
        if (!$this->gateResolved) {
            $this->gateResolved = true;
            $this->urlGateCalls++;
            $this->gateDecision = self::gateUrl(rtrim($this->baseUrl, '/') . '/score');
        }
        return $this->gateDecision;
    }

    /**
     * Parse one remote verdict number into a trusted score in [0, 1].
     *
     * engine-S20 (php-dup-finder-engine-013): the ML transports used to
     * launder every response field through a bare `(float)` cast — no
     * domain check of any kind. `{"similarity":1e999}` decodes to INF
     * and sails past every `>= threshold` gate (FUZZ-03 watched an
     * INF-scored pair emit as a cluster; the report layer's
     * `min(1.0, …)` masked it in JSON while the DECISION stayed
     * attacker-made). `(float)` on an array yields 1.0/0.0, on
     * "garbage" 0.0 — wrong types arriving as plausible scores.
     *
     * The wire contract is a probability-like float in the CLOSED unit
     * interval. Anything else is malformed and yields null so callers
     * fall back exactly as they do for an absent field: non-numeric
     * values (bool, array, null, "NaN", "garbage"), non-finite floats
     * (INF/NAN — `is_numeric` accepts those as floats, so the finite
     * check is load-bearing), and numbers outside [0, 1]. Numeric
     * JSON strings ("0.9") parse: `is_numeric` proves the shape before
     * the cast, matching the finding's prescribed domain test exactly.
     *
     * @internal Shared verdict-domain policy for both Ml clients
     *           (engine-S20) so score()/scoreBatch()/cluster scoring
     *           parse remote numbers through ONE fence and cannot drift.
     */
    public static function coerceUnitFloat(mixed $value): ?float
    {
        if (!is_numeric($value)) {
            return null;
        }
        $float = (float)$value;
        if (!is_finite($float) || $float < 0.0 || $float > 1.0) {
            return null;
        }
        return $float;
    }

    /**
     * Score a cluster against the remote ML service.
     *
     * @return array{safety: float, anomaly: float}|null Null when the
     *         service is unreachable, returns malformed data, or the
     *         configured base URL fails validation.
     */
    public function score(Cluster $cluster): ?array
    {
        if ($this->baseUrl === '') {
            return null;
        }
        $url = rtrim($this->baseUrl, '/') . '/score';
        $decision = $this->endpointDecision();
        if ($decision === null) {
            return null;
        }

        $payload = [
            'cluster_id'   => $cluster->id,
            'similarity'   => $cluster->similarity,
            'members'      => $cluster->size(),
            'holes'        => count($cluster->holes),
            'pattern_tags' => $cluster->patternTags,
        ];
        try {
            // shell-S50: shared venue, outbound posture (see LlmClient::postJson).
            $body = Json::encode($payload);
        } catch (JsonException) {
            return null;
        }

        $resp = $this->postJson($url, $body, $decision);
        if ($resp === null) {
            return null;
        }
        return $this->parseSafetyVerdict($resp);
    }

    /**
     * Decode a /score verdict body into a trusted safety pair.
     *
     * engine-S20 (php-dup-finder-engine-013): `safety` and `anomaly`
     * arrive through the shared closed-[0,1] domain fence {@see
     * MlClient::coerceUnitFloat()}. Absent, non-numeric, non-finite or
     * out-of-domain fields void the whole verdict (null) so the caller
     * falls back to the local SafetyScorer instead of consuming a
     * laundered number.
     *
     * @return array{safety: float, anomaly: float}|null
     */
    private function parseSafetyVerdict(string $resp): ?array
    {
        try {
            $decoded = json_decode($resp, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
        if (!is_array($decoded)) {
            return null;
        }
        $safety  = self::coerceUnitFloat($decoded['safety'] ?? null);
        $anomaly = self::coerceUnitFloat($decoded['anomaly'] ?? null);
        if ($safety === null || $anomaly === null) {
            return null;
        }
        return ['safety' => $safety, 'anomaly' => $anomaly];
    }

    /**
     * Is `$url` something we are willing to fetch?
     *
     * Public so CLI admission (`Config`, `Command`, `ConfigLoader`) and
     * test code can validate URLs without exercising the full HTTP path.
     *
     * SSRF policy (rebuilt per php-dup-finder-engine-012)
     * ----------------------------------------------------
     * - http(s) scheme only (no `file://`, `gopher://`, `ftp://`, …)
     * - well-formed URL with an explicit host
     * - `localhost` and `*.localhost` (RFC 6761 special-use) refused
     *   without resolution
     * - canonical literals only: `inet_pton` accepts strict dotted-quad
     *   and RFC 5952-style IPv6 text, so every `inet_aton` shorthand
     *   (hex `0x7f000001`, decimal `2130706433`, abbreviated `127.1`,
     *   octal `0177.0.0.1`, partial forms like `192.168.1`) is refused
     *   as an invalid literal BEFORE name resolution — the gate and the
     *   transports must never disagree about what the host bytes mean
     * - bracketed host text must parse as IPv6; an IPv4 literal inside
     *   brackets is invalid URL syntax and refused
     * - a bare name must resolve (dns_get_record A+AAAA, falling back to
     *   gethostbynamel for hosts-file names) to at least one record;
     *   zero records REFUSE the URL (fail-closed flip: the old gate
     *   allowed names whose DNS was down at check time)
     * - every candidate address is bit-checked over its inet_pton wire
     *   form against the refused space — IPv4: 0.0.0.0/8, RFC 1918,
     *   CGNAT 100.64.0.0/10, 127.0.0.0/8, 169.254.0.0/16, 192.0.0.0/24,
     *   198.18.0.0/15, 224.0.0.0/4 and 240.0.0.0/4 (multicast,
     *   reserved, broadcast); IPv6: ::/128 (unspecified), ::1/128
     *   (loopback), fc00::/7 (ULA), fe80::/10 (link-local), ff00::/8
     *   (multicast), and every IPv4-embedded class recurses into the
     *   IPv4 checks — IPv4-compatible ::/96, IPv4-mapped ::ffff:0:0/96,
     *   NAT64 64:ff9b::/96, 6to4 2002::/16 and Teredo 2001:0000::/32
     *   (server + complemented client fields) — so `::ffff:127.0.0.1`,
     *   `0:0:0:0:0:0:0:1`, `64:ff9b::7f00:1`, `2002:7f00:1::` and
     *   `fc00::/7` metadata targets all refuse; an address string that
     *   inet_pton cannot parse is refused too (cannot classify → cannot
     *   connect)
     *
     * The refused-space matrix is the one shared law in {@see
     * RefusedAddressMatrix}, consulted identically by MlPairClient's
     * doors (engine-S19 — drift between the two clients' copies was
     * php-dup-finder-once-194's finding).
     *
     * The transport legs of this policy — connect-time pinning of the
     * checked addresses (engine-012 hole c) and the response size caps
     * (engine-015) — are enforced by the consumers of {@see
     * MlClient::gateUrl()}: curlPinEntries() / pinnedStreamRequest()
     * feed the shared Util\Http transport (engine-S19b, twins collapsed
     * by once-S89).
     */
    public static function isAllowedUrl(string $url): bool
    {
        return self::gateUrl($url) !== null;
    }

    /**
     * The full gate decision: not just whether $url passes, but what
     * exactly was verified. The transports in both Ml clients pin the
     * addresses returned here so the connection can never be made to a
     * record the bit checks did not classify (DNS-rebinding close-out,
     * engine-S19b).
     *
     * Policy is identical to {@see MlClient::isAllowedUrl()} (which is
     * this method's boolean face); see its docblock for the refuse list.
     *
     * @return null|array{host: string, port: int, addresses: list<string>}
     *         Null when the URL is refused. Otherwise the lower-cased,
     *         bracket-stripped authority host, the effective port
     *         (explicit, else the scheme default), and every address
     *         the gate bit-checked — the canonical literal itself for
     *         IP-literal hosts, all resolver records for names.
     */
    public static function gateUrl(string $url): ?array
    {
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return null;
        }
        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        if ($scheme !== 'http' && $scheme !== 'https') {
            return null;
        }
        $port = (int)($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        $host = (string)($parts['host'] ?? '');
        if ($host === '') {
            return null;
        }
        $bracketed = str_starts_with($host, '[');
        if ($bracketed) {
            // Strip IPv6 brackets — parse_url keeps them (e.g. '[::1]').
            $host = trim($host, '[]');
        }
        if ($host === '') {
            return null;
        }
        $host = strtolower($host);

        // RFC 6761 special-use names: refuse without touching the resolver.
        if ($host === 'localhost' || str_ends_with($host, '.localhost')) {
            return null;
        }

        $bytes = inet_pton($host);
        if ($bytes !== false) {
            // Canonical literal. URL syntax pairs brackets with IPv6 and
            // bare text with IPv4; a mismatch is a malformed literal.
            if ((strlen($bytes) === 16) !== $bracketed) {
                return null;
            }
            if (self::isBlockedBytes($bytes)) {
                return null;
            }
            return ['host' => $host, 'port' => $port, 'addresses' => [$host]];
        }
        if ($bracketed) {
            return null; // bracketed text that is not valid IPv6
        }
        if (self::looksLikeNumericShorthand($host)) {
            // inet_aton family (hex/decimal/octal/partial dotted forms).
            // Left as a "name" it would fail resolution on some boxes and
            // be numeric-parsed by the transport on others — the exact
            // gate-vs-transport divergence engine-012's PoC exploited.
            return null;
        }

        // Bare name: fail closed on zero records, refuse on any refused
        // record among everything the resolvers returned.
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
            // Resolver backends differ on /etc/hosts visibility through
            // dns_get_record; gethostbynamel covers hosts-file names.
            // Everything it yields is still bit-checked below.
            $hostsFile = @gethostbynamel($host);
            if (is_array($hostsFile)) {
                $candidates = $hostsFile;
            }
        }
        if ($candidates === []) {
            return null;
        }
        foreach ($candidates as $address) {
            if (self::isBlockedAddress($address)) {
                return null;
            }
        }
        return ['host' => $host, 'port' => $port, 'addresses' => $candidates];
    }

    /**
     * Does $host consist purely of decimal/hex components — i.e. an
     * inet_aton numeric form that failed canonical parsing? Legitimate
     * hostnames that merely contain hex-ish labels ("db1", "cafe") are
     * NOT matched unless every component is digits or a 0x-prefixed
     * number.
     */
    private static function looksLikeNumericShorthand(string $host): bool
    {
        return preg_match('/^(?:[0-9]+|0x[0-9a-f]+)(?:\.(?:[0-9]+|0x[0-9a-f]+))*$/', $host) === 1;
    }

    /**
     * Classify a textual IP address against the refused address space.
     *
     * Unparsable strings are refused: an address we cannot classify is
     * an address we must not connect to (fail-closed).
     */
    private static function isBlockedAddress(string $address): bool
    {
        $bytes = inet_pton($address);
        if ($bytes === false) {
            return true;
        }
        return self::isBlockedBytes($bytes);
    }

    /**
     * Bit checks over the inet_pton wire form (4-byte IPv4 / 16-byte
     * IPv6), replacing the old filter_var(NO_PRIV_RANGE|NO_RES_RANGE)
     * posture which missed CGNAT, ULA, fe80::/10 and the IPv4 embedded
     * in ::ffff:/96 mapped addresses (engine-012 hole b).
     *
     * The matrix itself lives in {@see RefusedAddressMatrix} — the ONE
     * shared home both ML gates consult (engine-S19/once-194: this
     * client's copy predated the NAT64 64:ff9b::/96, 6to4 2002::/16 and
     * Teredo 2001:0000::/32 recursion arms the pair door had or gained,
     * so `http://[64:ff9b::7f00:1]/` — 127.0.0.1 wearing IPv6 bytes —
     * slipped through this gate while the other refused it). Default
     * policy only: this client has no private-range opt-in.
     */
    private static function isBlockedBytes(string $bytes): bool
    {
        return RefusedAddressMatrix::refusedReason($bytes, false) !== null;
    }

    /**
     * CURLOPT_RESOLVE pin entries for the gate-checked addresses
     * (engine-012 hole c: connect-time resolution must never disagree
     * with check-time resolution). An empty list means "nothing to
     * pin" — a canonical literal host, which curl dials directly
     * without the resolver. Null is a refusal: a decision shape the
     * gate could not have produced (no checked addresses at all) is
     * fail-closed, never handed to a transport that would resolve the
     * name on its own.
     *
     * The literal arm is tested BEFORE the header-safety screen
     * (php-dup-finder-engine-005): canonical IPv6 literal text carries
     * colons, so it is by definition not label-safe, yet this arm never
     * places host bytes into any header — curl dials the bracketed
     * authority from the configured URL as-is. Screening first refused
     * every `http://[::1]:…` / `https://[2001:db8::1]/…` endpoint the
     * gates had just admitted, silently idling valid v6 sidecars.
     *
     * @internal Shared transport policy for both Ml clients
     *           (engine-S19b) so the pinning rules cannot drift.
     * @param array{host: string, port: int, addresses: list<string>} $decision
     * @return list<string>|null
     */
    public static function curlPinEntries(array $decision): ?array
    {
        if ($decision['addresses'] === []) {
            return null;
        }
        $host = $decision['host'];
        if (inet_pton($host) !== false) {
            return []; // canonical literal (v4 or v6): dialed directly, no resolver, no header minted from host text
        }
        if (self::isHeaderUnsafeHost($host)) {
            return null; // only named hosts reach the header-minting arm below
        }
        return [$host . ':' . $decision['port'] . ':' . implode(',', $decision['addresses'])];
    }

    /**
     * Stream-transport pinning. The PHP http wrapper has no
     * CURLOPT_RESOLVE analogue, so a named host is rewritten to its
     * first gate-checked address (the resolver is never consulted for
     * it), with the original authority kept in an explicit Host header
     * (RFC 9112 §3.2); an https request keeps certificate identity
     * through ssl.peer_name, so the pinned dial cannot mask a
     * wrong-host certificate. Canonical-literal hosts pass through
     * byte-identically (the wrapper numeric-parses them; no lookup).
     * Null is a refusal — same fail-closed rule as curlPinEntries().
     * As there, the literal arm precedes the header-safety screen
     * (php-dup-finder-engine-005): the passthrough header block is a
     * fixed Content-Type line and the wrapper derives Host from the
     * URL's bracketed authority, so v6 literal text is dialed, not
     * refused, and the label check binds only the named arm that
     * embeds the host into the explicit Host header below.
     *
     * @internal Shared transport policy for both Ml clients
     *           (engine-S19b).
     * @param array{host: string, port: int, addresses: list<string>} $decision
     * @return null|array{url: string, header: string, peer_name: string|null}
     */
    public static function pinnedStreamRequest(string $url, array $decision): ?array
    {
        if ($decision['addresses'] === []) {
            return null;
        }
        $host = $decision['host'];
        if (inet_pton($host) !== false) {
            return [
                'url'       => $url,
                'header'    => "Content-Type: application/json\r\n",
                'peer_name' => null,
            ];
        }
        if (self::isHeaderUnsafeHost($host)) {
            return null; // only named hosts reach the Host-minting rewrite below
        }
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return null;
        }
        $scheme = strtolower((string)($parts['scheme'] ?? 'http'));
        $target = $decision['addresses'][0];
        if (str_contains($target, ':')) {
            $target = '[' . $target . ']';
        }
        $userinfo = '';
        if (isset($parts['user'])) {
            $userinfo = $parts['user'] . (isset($parts['pass']) ? ':' . $parts['pass'] : '') . '@';
        }
        $path  = (string)($parts['path'] ?? '/');
        $query = isset($parts['query']) ? '?' . $parts['query'] : '';
        return [
            'url'       => $scheme . '://' . $userinfo . $target . ':' . $decision['port'] . $path . $query,
            'header'    => "Content-Type: application/json\r\nHost: $host:" . $decision['port'] . "\r\n",
            'peer_name' => $scheme === 'https' ? $host : null,
        ];
    }

    /**
     * Defense-in-depth for the NAMED-host arm of the two transports
     * above: that arm embeds host text into a request header, so refuse
     * anything with control or separator bytes rather than trust the
     * call site. The screen never sees a canonical IP literal — both
     * transports test the literal arm FIRST (php-dup-finder-engine-005),
     * because IPv6 literal text legitimately contains colons that this
     * label regex cannot pass, and the literal arm mints no header from
     * host bytes anyway. gateUrl() therefore does NOT only emit
     * label-safe hosts (the old wording was false); it emits literals
     * and labels, and each takes its own arm.
     */
    private static function isHeaderUnsafeHost(string $host): bool
    {
        return $host === '' || preg_match('/^[a-z0-9._\-]+$/', $host) !== 1;
    }

    /**
     * POST `$body` as JSON to `$url` and return the raw response body.
     *
     * Uses ext-curl when available (richer error reporting and easier
     * to harden) and falls back to streams when not. Returns null on
     * any transport-level failure, non-2xx HTTP response, pinning
     * refusal, or a response larger than MAX_RESPONSE_BYTES.
     *
     * @param array{host: string, port: int, addresses: list<string>} $decision
     */
    private function postJson(string $url, string $body, array $decision): ?string
    {
        return function_exists('curl_init')
            ? $this->postJsonCurl($url, $body, $decision)
            : $this->postJsonStream($url, $body, $decision);
    }

    /**
     * curl seam: this client dials once per cluster, so it uses the
     * shared transport with a fresh handle per call (null handle — the
     * pair client's keep-alive reuse economics, engine-S21, would buy
     * nothing here; see the class docblock). The identity header
     * threads the shared builder with the safety-tier token
     * (`ml-safety`, once-153) exactly as the pair and audit legs do.
     *
     * @param array{host: string, port: int, addresses: list<string>} $decision
     */
    private function postJsonCurl(string $url, string $body, array $decision): ?string
    {
        return Http::curlPost($url, $body, self::curlPinEntries($decision), null, $this->timeoutSec, self::MAX_RESPONSE_BYTES, MlPairClient::transportHeaders('ml-safety'));
    }

    /**
     * stream seam (engine-S19b pinning + engine-015 cap live in the
     * shared Util\Http leg — once-S89 collapsed this with the pair
     * client's twin and fixed the divergence the collapse exposed: this
     * file used to read the $http_response_header magic variable in a
     * never-taken ternary, and PHP 8.5 flags the COMPILED mention at
     * class load regardless (CI-85 leg 5 — the pair client alone had
     * received that fix). One correct stream leg now serves both
     * clients; the helper-isolated pre-8.5 read moved to Http too, and
     * a token census in tests/Unit/Util/HttpTest.php pins that no
     * transport file compiles the mention again. The safety-tier
     * identity header rides the shared builder (once-153), so both
     * legs of this client send what the family's policy text claims.
     *
     * @param array{host: string, port: int, addresses: list<string>} $decision
     */
    private function postJsonStream(string $url, string $body, array $decision): ?string
    {
        return Http::streamPost(self::pinnedStreamRequest($url, $decision), $body, $this->timeoutSec, self::MAX_RESPONSE_BYTES, MlPairClient::transportHeaders('ml-safety'));
    }

    /**
     * @internal retained as the thin delegate MlClientTest's reflection
     *           pin (engine era, parseStatusCode matrix) reaches; the
     *           parsing itself lives once in Util\Http (once-S89).
     *
     * @param array<string> $headers
     * @phpstan-ignore method.unused (deliberately retained reflection seam, reached only from tests)
     */
    private function parseStatusCode(array $headers): int
    {
        return Http::parseStatusCode($headers);
    }
}
