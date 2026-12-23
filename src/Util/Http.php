<?php
declare(strict_types=1);

namespace Phpdup\Util;

use Phpdup\Ml\LegacyStreamPost;

/**
 * Shared HTTP transport venue: the JSON POST legs for the two Ml
 * clients (once-S89, php-dup-finder-once-112) and the GET legs the
 * update lane consolidated onto in E-23 (php-dup-finder-once-083/152/
 * 154/163) — {@see self::streamGetDetailed()} for a buffered bounded
 * reply, {@see self::streamGetOpen()} for a streamed one.
 *
 * Before this file existed, `MlClient::postJson*` and
 * `MlPairClient::postJson*` carried ~70 byte-identical transport lines
 * each — and the twins had ALREADY diverged in the way twins do: the
 * PHP 8.5 magic-variable compat fix (CI-85 leg 5) landed only on the
 * pair client, isolating the `$http_response_header` compiled read
 * behind the lazily-loaded `LegacyStreamPost`, while the cluster client
 * kept the mention in a never-taken ternary — which PHP 8.5 still
 * flags, because the deprecation fires on the COMPILED read itself, at
 * class load, whether or not the branch executes. The collapse fixes
 * that divergence by construction: exactly one stream leg remains and
 * it is the correct one. (The pin here: a token-level census in
 * tests/Unit/Util/HttpTest.php.)
 *
 * Layering: this class is policy-free MECHANICS. The refused-address
 * gate, the CURLOPT_RESOLVE pin computation and the stream rewrite
 * (engine-S19a/S19b policy) live as the statics on the Ml client that
 * owns the SSRF door; the clients feed this transport the already-
 * computed shapes:
 *
 * - `list<string>|null` pins  — MlClient::curlPinEntries() output
 *   (null = pinning refusal; [] = nothing to pin, literal hosts);
 * - `array{url, header, peer_name}|null` — MlClient::pinnedStreamRequest()
 *   output (null = refusal).
 *
 * Failure posture (once-S46 doctrine: a refusal must never look like a
 * success): every transport failure, pinning refusal, non-2xx status
 * and over-cap response yields null — never a truncated or empty body
 * that a caller could mistake for a valid verdict. The engine-013
 * smuggling guard ({@see self::refuseSmuggledHeaders()}) is the one
 * deliberate shape this class does NOT collapse into null: a caller-
 * supplied request header carrying a CR or LF byte is a contract
 * breach, not a network event, so it throws loudly at the first
 * statement of both detailed legs — before any handle or socket
 * exists. `MlPairClient`
 * additionally passes its fork-guarded reused handle (engine-S21
 * keep-alive); `MlClient` passes null and gets a fresh handle per call,
 * which is the right economics for one dial per cluster.
 *
 * Detailed variants (once-S45, php-dup-finder-once-111): the plain
 * `curlPost`/`streamPost` return collapsed EVERYTHING into `?string`,
 * so a rate-limiting sidecar (429 + Retry-After) was indistinguishable
 * from a dead one — the pair tier could not back off because the
 * transport had already thrown the answer away. `curlPostDetailed` and
 * `streamPostDetailed` keep the exact same body policy (null on every
 * refusal shape above) but additionally surface the response status
 * (0 = no headers ever arrived) and the parsed Retry-After on any
 * response, non-2xx included. The plain methods are now thin delegates
 * onto the detailed ones, so the null-body doctrine stays single-
 * sourced; policy (what a 429 is worth) remains one layer up.
 *
 * Header-variable contract (php-dup-finder-once-187, landed by
 * once-S81): each detailed transport owns exactly ONE response-header
 * local, `$responseHeaders`, and it is never the request-header
 * parameter `$headers` — before this contract the plain stream leg
 * reused that name and rebound it to the wrapper's answer at the arm
 * tails (`$headers = …` / `[…, $headers] = …`), so one variable meant
 * two things depending on how far the body had run; once-S45 ended the
 * rebind by construction, and this paragraph is the single
 * documentation of what replaced it. The curl leg appends into the
 * local through its per-call HEADERFUNCTION; the stream leg assigns it
 * WHOLE from whichever arm dials — `http_get_last_response_headers()`
 * on the >= 8.4 arm, the helper's returned list on the pre-8.4 arm —
 * and the tail (parseStatusCode/parseRetryAfter/declaredLengthMismatch)
 * then reads it as a definite list. Two version facts the comments must
 * never conflate: the ARM boundary is 8.4, the version the function
 * arrived in, while the magic variable `$http_response_header` is
 * deprecated only as of 8.5 and flags the COMPILED read itself — which
 * is why this file compiles ZERO reads of that literal (a T_VARIABLE
 * token census in tests/Unit/Util/HttpTest.php; prose mentions are the
 * tokenizer-invisible, sanctioned form) and why the helper stays lazily
 * loaded.
 *
 * The response ceiling is a parameter, not a constant here, so the cap
 * policy stays single-sourced with the callers' shared MAX_RESPONSE_
 * BYTES (engine-015) and a later lane can move the constant without
 * touching transport code. Both legs of each client thread the SAME
 * constant — a token census in tests/Unit/Ml/MlPairClientTest.php
 * pins that the pair client can never mint a second ceiling.
 *
 * Deadline honesty (php-dup-finder-once-115, landed by once-S92;
 * php-dup-finder-once-189, landed by once-S43): the finding's first half
 * was that curl's timeout option is TOTAL while the stream wrapper's
 * 'timeout' is per-read inactivity, so a "total" docblock claim was false
 * whenever ext-curl is absent. Both legs now treat $timeoutSec as a total
 * transfer deadline — curl natively (CURLOPT_TIMEOUT), the stream legs by
 * construction: ONE deadline loop ({@see self::readStreamUntil()}) owns
 * every bounded wrapper read, reached on the PHP >= 8.4 arm directly and
 * on the pre-8.4 arm through the lazily-loaded LegacyStreamPost helper
 * (once-189 closed the gap once-S92 had reported: the helper's old single
 * stream_get_contents had no in-call bound, so a drip was refused only at
 * return granularity). The deadline is anchored at dial time on both arms
 * and passed as an absolute hrtime(ns) instant, so a sidecar that
 * dribbles response headers cannot stack its dribble on a budget it
 * already spent. On every arm a total check refuses a transfer finishing
 * after the deadline and a declared-length cross-check turns an
 * inactivity-aborted partial read into a protocol refusal. A reply is
 * therefore never surfaced as a plausible verdict when it is late, or
 * short against a declared Content-Length (once-S46 honest-fail
 * doctrine); a cut-short reply that declares NO length is the residual
 * the transport hands up unchanged (absent CL → nothing to cross-check,
 * {@see self::declaredLengthMismatch()}), the honest-fail duty falling
 * one layer up to the caller's decode fence (parseVerdict/parseBatch).
 */
final class Http
{
    /**
     * $maxResponseBytes sentinel for {@see self::readStreamUntil()} and
     * the helper it shares with: read to EOF with no byte ceiling. For
     * transports whose size policy lives one layer up (the update
     * metadata GET deliberately has none until shell-S24 caps it).
     */
    public const NO_BYTE_CAP = -1;

    /**
     * curl leg: POST `$body` to `$url` pinned to the gate-checked
     * addresses, capping the response at $maxResponseBytes.
     *
     * @param list<string>|null   $pins      CURLOPT_RESOLVE entries from curlPinEntries(); null = pinning refusal (engine-012 hole c)
     * @param \CurlHandle|null    $curlHandle reused keep-alive handle (pair tier, engine-S21); null = fresh handle for this call
     * @param int                 $timeoutSec total-transfer deadline, enforced in-call by CURLOPT_TIMEOUT on this leg (the stream leg converts the same value at streamPost's documented granularities — once-115, once-S92); <= 0 keeps libcurl's own no-total-bound behavior
     *
     * @param list<string>        $headers   extra request headers APPENDED to the
     *                                       default Content-Type line (Item 8.2's
     *                                       audit bearer); the empty default keeps
     *                                       every pre-8.2 caller byte-identical;
     *                                       an entry carrying CR or LF is header
     *                                       smuggling — refused with an
     *                                       InvalidArgumentException before the
     *                                       handle is touched (engine-013)
     *
     * @return string|null raw response body, or null on refusal/transport error/non-2xx/over-cap
     */
    public static function curlPost(string $url, string $body, ?array $pins, ?\CurlHandle $curlHandle, int $timeoutSec, int $maxResponseBytes, array $headers = []): ?string
    {
        return self::curlPostDetailed($url, $body, $pins, $curlHandle, $timeoutSec, $maxResponseBytes, $headers)['body'];
    }

    /**
     * curl leg with the answer's SHAPE surfaced (once-S45,
     * php-dup-finder-once-111): identical mechanics and identical
     * null-body policy to {@see self::curlPost()}, plus the HTTP status
     * (0 = the dial never saw a status line) and the parsed
     * Retry-After of the response — a 429 that only ever came back to
     * its caller as `null` is the exact hole the pair tier's retry
     * storm fell through. The response headers are collected through a
     * per-call HEADERFUNCTION bound to this call's own local, so a
     * reused keep-alive handle carries no header state forward (the
     * engine-S21 state-bleed posture extends to them for free).
     *
     * @param list<string>|null   $pins      CURLOPT_RESOLVE entries from curlPinEntries(); null = pinning refusal (engine-012 hole c)
     * @param \CurlHandle|null    $curlHandle reused keep-alive handle (pair tier, engine-S21); null = fresh handle for this call
     * @param int                 $timeoutSec total-transfer deadline, enforced in-call by CURLOPT_TIMEOUT on this leg; <= 0 keeps libcurl's own no-total-bound behavior
     * @param list<string>        $headers   extra request headers APPENDED to the
     *                                       default Content-Type line, same shape and
     *                                       law as {@see self::curlPost()}'s leg
     *                                       (transportHeaders()/Item 8.2's bearer);
     *                                       the empty default keeps every pre-8.2
     *                                       caller byte-identical; the engine-013
     *                                       CR/LF guard binds first, so a forged
     *                                       entry throws before the handle exists
     *
     * @return array{body: string|null, status: int, retryAfterSec: int|null}
     */
    public static function curlPostDetailed(string $url, string $body, ?array $pins, ?\CurlHandle $curlHandle, int $timeoutSec, int $maxResponseBytes, array $headers = []): array
    {
        // engine-013: the caller-contract check runs BEFORE the pin
        // refusal — a forged header is a bug in the caller whatever
        // the dial would have decided, and it must never be masked
        // behind a plausible null.
        self::refuseSmuggledHeaders($headers);
        if ($pins === null) {
            return ['body' => null, 'status' => 0, 'retryAfterSec' => null];
        }
        $ch = $curlHandle ?? curl_init();
        if ($ch === false) {
            return ['body' => null, 'status' => 0, 'retryAfterSec' => null];
        }
        // engine-015 (write-callback cap): the callback owns response
        // collection and aborts the transfer (CURLE_WRITE_ERROR) the
        // moment the body would cross the bound — no RETURNTRANSFER
        // buffering, so a hostile sidecar cannot balloon this worker's
        // RSS.
        $buffer          = '';
        $overflowed      = false;
        $responseHeaders = [];
        $opts            = [
            CURLOPT_URL            => $url,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_HTTPHEADER     => $headers === []
                ? ['Content-Type: application/json']
                : array_merge(['Content-Type: application/json'], $headers), // Item 8.2 bearer
            CURLOPT_TIMEOUT        => $timeoutSec,
            CURLOPT_CONNECTTIMEOUT => $timeoutSec,
            // Refuse silly redirects to file:// / gopher:// / ftp://
            // — only http(s) on the original request is allowed.
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_WRITEFUNCTION  => function (\CurlHandle $handle, string $chunk) use (&$buffer, &$overflowed, $maxResponseBytes): int {
                if (strlen($chunk) > $maxResponseBytes - strlen($buffer)) {
                    $overflowed = true;
                    return 0;
                }
                $buffer .= $chunk;
                return strlen($chunk);
            },
            // once-S45: response headers ride a per-call callback bound
            // to this call's own local — the status line and a 429's
            // Retry-After survive the transfer without the body ever
            // being polluted (RETURNTRANSFER posture unchanged).
            CURLOPT_HEADERFUNCTION => function (\CurlHandle $handle, string $line) use (&$responseHeaders): int {
                $responseHeaders[] = $line;
                return strlen($line);
            },
        ];
        // engine-012(c) (pin): preload the DNS cache with the gate-
        // checked records so connect resolves nothing on its own.
        if ($pins !== []) {
            $opts[CURLOPT_RESOLVE] = $pins;
        }
        // engine-S21 (handle economics, now told once): when a reused
        // handle arrives, every per-request option above is re-applied
        // on every call, so no request state (URL, body, write-callback
        // binding) bleeds forward; the only option that could persist
        // is CURLOPT_RESOLVE, and the memoized decision pins the SAME
        // host:port for the client's whole life, so its entries cannot
        // drift to a second authority.
        // CI-85: no curl_close — deprecated in PHP 8.5 and a no-op
        // since 8.0 (the handle closes on GC); a fresh handle closes
        // when this method's local goes out of scope, a reused one when
        // its owning client is dropped.
        curl_setopt_array($ch, $opts);
        $ok       = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        // once-S45: the answer's SHAPE rides out even when the body is
        // refused — status 0 only ever means "no status line arrived".
        $retryAfterSec = self::parseRetryAfter($responseHeaders);
        if ($ok !== true || $overflowed) {
            return ['body' => null, 'status' => $httpCode, 'retryAfterSec' => $retryAfterSec];
        }
        if ($httpCode < 200 || $httpCode >= 300) {
            return ['body' => null, 'status' => $httpCode, 'retryAfterSec' => $retryAfterSec];
        }
        return ['body' => $buffer, 'status' => $httpCode, 'retryAfterSec' => $retryAfterSec];
    }

    /**
     * stream leg: POST through the PHP http wrapper with the named
     * host already rewritten to its gate-checked address by
     * pinnedStreamRequest() (the wrapper has no CURLOPT_RESOLVE
     * analogue), carrying the original authority in the pin's explicit
     * Host header and https identity in ssl.peer_name.
     *
     * Total-deadline conversion (php-dup-finder-once-115, once-S92;
     * php-dup-finder-once-189, once-S43).
     * The wrapper's context 'timeout' bounds each socket operation —
     * connect, and every individual read — NOT the transfer as a
     * whole; a sidecar that drips bytes faster than that window could
     * previously hold a score() call open far past the caller's
     * configured deadline (and a stalled read yielded a PARTIAL body
     * that the checks below used to wave through — probed on PHP 8.3
     * before this change landed). $timeoutSec is therefore enforced
     * here at three granularities:
     *
     * - both arms anchor the deadline at dial time and hand it (as an
     *   absolute hrtime(ns) instant) to {@see self::readStreamUntil()},
     *   which aborts the body read IN-CALL the moment the deadline (or a
     *   per-read window) passes — on the PHP >= 8.4 arm through this
     *   class's own handle, on the pre-8.4 arm inside
     *   LegacyStreamPost::request(), whose scope the CI-85 magic-variable
     *   isolation pins closed (before once-S43 the pre-8.4 arm had only
     *   the post-arm total check, so a drip was refused LATE rather than
     *   in-call — the follow-up once-S92 reported and once-189 named);
     * - both arms keep that post-arm total check as the refusal-
     *   granularity net (a transfer completing at the EOF boundary just
     *   as the deadline passes);
     * - both arms cross-check the body against the declared
     *   Content-Length after the read, so an inactivity-aborted
     *   partial becomes an explicit protocol refusal (mirrors
     *   once-S91's length/partial refusal on the update transport).
     *
     * @param null|array{url: string, header: string, peer_name: string|null} $pin pinnedStreamRequest() shape; null = refusal, dial nothing
     * @param list<string>        $headers   extra request headers APPENDED to the
     *                                      pin's own header block (Item 8.2 audit
     *                                      bearer); the empty default keeps the
     *                                      pre-8.2 request bytes identical; an
     *                                      entry carrying CR or LF is header
     *                                      smuggling — refused with an
     *                                      InvalidArgumentException before any dial
     *                                      (engine-013)
     * @param int $timeoutSec total-transfer deadline per this method's docblock; <= 0 disables the total bound and keeps the wrapper's per-operation behavior
     *
     * @return string|null raw response body, or null on refusal/transport error/non-2xx/over-cap/late, or short against a declared Content-Length; a cut-short body that declares NO length is handed up unchanged for the caller's decode fence to refuse (see {@see self::declaredLengthMismatch()}'s absent-CL note)
     */
    public static function streamPost(?array $pin, string $body, int $timeoutSec, int $maxResponseBytes, array $headers = []): ?string
    {
        return self::streamPostDetailed($pin, $body, $timeoutSec, $maxResponseBytes, $headers)['body'];
    }

    /**
     * Stream leg with the answer's SHAPE surfaced (once-S45,
     * php-dup-finder-once-111): mechanics and null-body policy identical
     * to {@see self::streamPost()} — the whole total-deadline ladder
     * untouched — plus the HTTP status (0 = no status line ever arrived)
     * and the parsed Retry-After of the response, surfaced on non-2xx
     * too, so a rate-limiting sidecar is distinguishable from a dead
     * one at this layer. The answer's headers gather into the one
     * `$responseHeaders` local of the class-docblock header contract:
     * `http_get_last_response_headers()` on the >= 8.4 arm (the boundary
     * is that function's 8.4 arrival, not the 8.5 deprecation), the
     * helper's returned list on the pre-8.4 arm — and the plain leg
     * above never touches either, it only takes the delegate's body. A
     * read that died before any header surfaced yields status 0 — the
     * same "silence" the once-S70 classifier already reasons about.
     *
     * @param null|array{url: string, header: string, peer_name: string|null} $pin pinnedStreamRequest() shape; null = refusal, dial nothing
     * @param list<string>        $headers   extra request headers (see streamPost;
     *                                      the engine-013 CR/LF guard binds here
     *                                      first — a forged entry throws before the
     *                                      context is even built)
     * @param int $timeoutSec total-transfer deadline per streamPost's docblock; <= 0 disables the total bound
     *
     * @return array{body: string|null, status: int, retryAfterSec: int|null}
     */
    public static function streamPostDetailed(?array $pin, string $body, int $timeoutSec, int $maxResponseBytes, array $headers = []): array
    {
        // engine-013: caller-contract check first — same law as the
        // curl leg's comment above; the stream leg is where the finding
        // bit, because the wrapper SPLITS this context 'header' string
        // on CRLF, so one forged entry silently becomes two headers.
        self::refuseSmuggledHeaders($headers);
        if ($pin === null) {
            return ['body' => null, 'status' => 0, 'retryAfterSec' => null];
        }
        // once-S92: the deadline starts at dial time, before the
        // fopen/header phase, so a sidecar that dribbles response
        // headers cannot stack its header dribble on top of a total it
        // already missed.
        $deadlineNs = $timeoutSec > 0
            ? (int) hrtime(true) + $timeoutSec * 1_000_000_000
            : null;
        $ctxOpts = [
            'http' => [
                'method'          => 'POST',
                // Item 8.2: extra request headers (audit bearer) append
                // after the pin's Content-Type/Host block; empty default
                // keeps every pre-8.2 caller byte-identical.
                'header'          => $headers === []
                    ? $pin['header']
                    : $pin['header'] . implode("\r\n", $headers) . "\r\n",
                'content'         => $body,
                'timeout'         => $timeoutSec,
                'ignore_errors'   => true,
                'follow_location' => 0,
            ],
        ];
        if ($pin['peer_name'] !== null) {
            $ctxOpts['ssl'] = ['peer_name' => $pin['peer_name']];
        }
        if (function_exists('http_get_last_response_headers')) {
            // PHP >= 8.4 arm of the header contract: the function exists
            // from 8.4, which is the boundary this function_exists tests
            // — the magic variable it replaces is deprecated only in
            // 8.5, so 8.4 takes this arm just the same as 8.5 does.
            $ctx = stream_context_create($ctxOpts);
            $fh  = @fopen($pin['url'], 'r', false, $ctx);
            if ($fh === false) {
                return ['body' => null, 'status' => 0, 'retryAfterSec' => null];
            }
            // engine-015 (bounded read) + once-S92/once-S43 (total
            // deadline): pull at most $maxResponseBytes + 1 bytes through
            // the shared loop that REFUSES — never truncates — when the
            // dial-anchored deadline passes or a read stalls; a longer
            // body is still refused whole by the caller-side over-cap
            // check below.
            $resp = self::readStreamUntil($fh, $maxResponseBytes, $deadlineNs);
            fclose($fh);
            if ($resp === null) {
                return ['body' => null, 'status' => 0, 'retryAfterSec' => null];
            }
            $responseHeaders = (array) http_get_last_response_headers();
        } else {
            // PHP < 8.4 arm of the header contract via LegacyStreamPost —
            // the same 8.4 boundary the if() tests, seen from the side that
            // has no replacement function to call. A compiled read of the
            // magic variable MUST NOT exist anywhere in this file: PHP 8.5
            // deprecates the COMPILED mention itself, so a literal in the
            // never-taken branch still fires on every class load (CI-85
            // leg 5 — the exact defect php-dup-finder-once-112 caught
            // MlClient still carrying after its twin was fixed). A
            // variable-variable read cannot substitute either (the wrapper
            // materialises the symbol only for direct compiled reads —
            // proven red by the transport tests' pinned-stream pins).
            // This class is referenced solely inside the branch that
            // never executes on >= 8.4, so PSR-4 lazy loading keeps the
            // literal out of every 8.4/8.5 opcache: on 8.3 (the floor)
            // the identical dial happens inside the helper's own scope,
            // and since once-S43 (php-dup-finder-once-189) the identical
            // DEADLINE LOOP too — the helper reads through
            // Http::readStreamUntil() with this method's dial-anchored
            // deadline, so a drip is refused in-call on both arms.
            [$resp, $responseHeaders] = LegacyStreamPost::request(
                $pin['url'],
                $ctxOpts,
                $maxResponseBytes,
                $deadlineNs
            );
            if ($resp === null) {
                return ['body' => null, 'status' => 0, 'retryAfterSec' => null];
            }
        }
        $httpCode      = self::parseStatusCode($responseHeaders);
        $retryAfterSec = self::parseRetryAfter($responseHeaders);
        if ($deadlineNs !== null && (int) hrtime(true) >= $deadlineNs) {
            // The transfer finished after the total deadline. Both arms
            // now refuse in-call through the shared read loop; this is
            // the refusal-granularity net for a transfer that completed
            // at the EOF boundary just as the deadline passed. The
            // headers it did send still describe the endpoint (once-S45:
            // status/refused-shape honesty), the body never surfaces.
            return ['body' => null, 'status' => $httpCode, 'retryAfterSec' => $retryAfterSec];
        }
        if ($httpCode < 200 || $httpCode >= 300) {
            return ['body' => null, 'status' => $httpCode, 'retryAfterSec' => $retryAfterSec];
        }
        if (strlen($resp) > $maxResponseBytes) {
            return ['body' => null, 'status' => $httpCode, 'retryAfterSec' => $retryAfterSec];
        }
        if (self::declaredLengthMismatch($resp, $responseHeaders)) {
            return ['body' => null, 'status' => $httpCode, 'retryAfterSec' => $retryAfterSec];
        }
        return ['body' => $resp, 'status' => $httpCode, 'retryAfterSec' => $retryAfterSec];
    }

    /**
     * GET leg with the detailed shape (E-23, php-dup-finder-once-083/
     * once-152/once-154/once-163): the update transport's raw
     * stream_context_create arm lives here now, so every wrapper dial in
     * the codebase shares one venue family. Like the POST detailed legs
     * this method is mechanics only — the caller owns the ctx (method
     * headers, TLS posture, redirect policy) and the meaning of the
     * reply; this leg opens, reads bounded, and reports.
     *
     * The engine-013 smuggling guard is deliberately NOT repeated on the
     * GET legs: unlike the POST legs, there is no caller-supplied header
     * LIST parameter to screen — the request headers arrive already
     * joined into the context 'header' block by the caller, from shape-
     * constrained inputs (the update lane mints its header lines from
     * fixed names and a token it reads itself). Screening a joined
     * string on CRLF would be meaningless: CRLF is the block's own line
     * delimiter.
     *
     * Arm law (once-S43/shell-S24, byte-for-byte the update lane's
     * historic granularities): on the PHP >= 8.4 arm the wrapper
     * completes the header phase inside fopen, so a reply DECLARING an
     * over-cap Content-Length is refused BEFORE a body byte is pulled —
     * `declaredOverCap` says true and no body was ever buffered. On the
     * pre-8.4 arm the opening scope belongs to LegacyStreamPost, which
     * cannot peek before the body, so that refusal collapses into the
     * bounded read instead (`declaredOverCap` is false there; the caller
     * still decides on at most cap+1 bytes — the same asymmetry the
     * duplicated update arms carried before this consolidation).
     *
     * @param array<string, mixed> $ctxOpts         full stream-context options for the dial, owned by the caller
     * @param int                  $maxResponseBytes byte ceiling for the read (cap+1 is pulled to distinguish exactly-at-cap from larger; {@see self::NO_BYTE_CAP} for none)
     * @param int|null             $deadlineNs      absolute hrtime(ns) total-transfer deadline, or null for no total bound
     * @param bool                 $isHttpDial      whether the scheme carries an HTTP reply (false = local file:// seam: no header read, empty header list)
     *
     * @return array{body: string|null, headers: array<array-key, mixed>, declaredOverCap: bool, declaredLength: int|null} body null = no trustworthy body arrived (open failed, stalled read, deadline overrun); headers is the wrapper's final reply block ([] on the file:// seam and on open failure); declaredLength is the single declared Content-Length when exactly one was announced on the peek-capable arm (null: absent, malformed, duplicate, or pre-8.4 arm) — declaredOverCap is true exactly when it exceeds the cap
     * @internal
     */
    public static function streamGetDetailed(string $url, array $ctxOpts, int $maxResponseBytes, ?int $deadlineNs, bool $isHttpDial): array
    {
        if (function_exists('http_get_last_response_headers')) {
            // PHP >= 8.4 arm of the header contract: the function exists
            // from 8.4, which is the boundary this function_exists tests
            // — the magic variable it replaces is deprecated only in 8.5,
            // so 8.4 takes this arm just the same as 8.5 does.
            $fh = @fopen($url, 'r', false, stream_context_create($ctxOpts));
            if ($fh === false) {
                return ['body' => null, 'headers' => [], 'declaredOverCap' => false, 'declaredLength' => null];
            }
            // shell-S24 (php-dup-finder-shell-025): the header phase is
            // complete inside fopen, so the declared length is known
            // BEFORE a body byte is pulled — an endpoint that announces
            // an over-cap reply is refused here, without ever waiting on
            // the drip it advertised.
            $responseHeaders = $isHttpDial ? (array) http_get_last_response_headers() : [];
            $declared        = $isHttpDial ? self::declaredBodyLength($responseHeaders) : null;
            if ($declared !== null && $declared > $maxResponseBytes) {
                fclose($fh);
                return ['body' => null, 'headers' => $responseHeaders, 'declaredOverCap' => true, 'declaredLength' => $declared];
            }
            // The deadline stays the time bound; the cap is the size
            // bound — the read takes at most cap+1 bytes and REFUSES
            // (never truncates) at either boundary.
            $body = self::readStreamUntil($fh, $maxResponseBytes, $deadlineNs);
            fclose($fh);

            return ['body' => $body, 'headers' => $responseHeaders, 'declaredOverCap' => false, 'declaredLength' => $declared];
        }

        // PHP < 8.4 arm via LegacyStreamPost — the scope that performs
        // the fopen owns the response-header read, so no compiled read
        // of the deprecated magic variable exists in this caller (CI-85
        // leg 5; the same reasoning the POST detailed legs document).
        [$body, $responseHeaders] = LegacyStreamPost::request(
            $url,
            $ctxOpts,
            $maxResponseBytes,
            $deadlineNs,
            $isHttpDial
        );

        return ['body' => $body, 'headers' => $isHttpDial ? $responseHeaders : [], 'declaredOverCap' => false, 'declaredLength' => null];
    }

    /**
     * GET leg that hands back the OPEN STREAM instead of the buffered
     * body (E-23): the artifact download reads through
     * {@see \Phpdup\Cli\UpdateCommand::pipeStream()} with completion
     * honesty and ceiling checks that belong to the caller, so this leg
     * only dials and reports the final reply block. One hop per call —
     * the redirect policy (follow, gate, refuse) is the caller's, which
     * is exactly what closes the redirect-gate hole E-23 names: the
     * caller re-admits every EFFECTIVE url before the next dial.
     *
     * Like its buffered sibling, the engine-013 guard does not apply:
     * request headers ride the caller-joined context 'header' block
     * only. Failure posture matches the wrapper's own: an open that
     * fails yields a null handle and no headers — the caller treats it
     * as "nothing arrived".
     *
     * @param array<string, mixed> $ctxOpts    full stream-context options for the dial, owned by the caller
     * @param bool                 $isHttpDial whether the scheme carries an HTTP reply (false = local file:// seam: no header read, empty header list)
     *
     * @return array{handle: resource|null, headers: array<array-key, mixed>} the wrapper's final reply block on success ([] on the file:// seam and on open failure)
     * @internal
     */
    public static function streamGetOpen(string $url, array $ctxOpts, bool $isHttpDial): array
    {
        if (function_exists('http_get_last_response_headers')) {
            // PHP >= 8.4 arm of the header contract (same 8.4/8.5
            // boundary the docblock family documents; the download leg
            // reads 'rb' exactly as the update lane always did).
            $handle = @fopen($url, 'rb', false, stream_context_create($ctxOpts));
            if ($handle === false) {
                return ['handle' => null, 'headers' => []];
            }

            return ['handle' => $handle, 'headers' => $isHttpDial ? (array) http_get_last_response_headers() : []];
        }

        // PHP < 8.4 arm via LegacyStreamPost::open() — the scope that
        // performs the fopen owns the header read (CI-85 leg 5).
        [$handle, $raw] = LegacyStreamPost::open($url, $ctxOpts, $isHttpDial);
        if ($handle === null) {
            return ['handle' => null, 'headers' => []];
        }

        return ['handle' => $handle, 'headers' => $isHttpDial ? $raw : []];
    }

    /**
     * engine-013 (request-header smuggling): both POST legs write the
     * caller's $headers straight into the outbound request — the stream
     * leg joins them into the context 'header' block (where the wrapper
     * treats CRLF as the line delimiter, so an embedded break CREATES a
     * header line), the curl leg merges them into CURLOPT_HTTPHEADER —
     * so any CR or LF byte inside an entry smuggles arbitrary headers
     * onto the wire. The live leg is LlmClient's bearer: tokenFromEnv()
     * trims edge whitespace only, so an env value with an embedded CRLF
     * reaches this transport intact. This method is the single choke
     * point every caller-supplied request header passes through, and a
     * match is a caller contract breach, not a transport event: unlike
     * the null-body failure posture it throws loudly, from the first
     * statement of both detailed legs, before any handle or socket
     * exists. The offending value is never echoed into the message —
     * it may carry the bearer token.
     *
     * @param list<string> $headers
     *
     * @throws \InvalidArgumentException on the first entry carrying a CR or LF byte
     */
    private static function refuseSmuggledHeaders(array $headers): void
    {
        foreach ($headers as $index => $header) {
            if (preg_match('/[\r\n]/', $header) === 1) {
                throw new \InvalidArgumentException(
                    'Http request header #' . $index . ' carries a CR or LF byte — request-header '
                    . 'smuggling refused before any dial (engine-013); the offending value is not '
                    . 'echoed because it may carry a bearer token'
                );
            }
        }
    }

    /**
     * Timeout-shaped seam over {@see self::readStreamUntil()}: computes
     * a fresh deadline from now and delegates. Kept because
     * tests/Unit/Ml/MlPairClientTest.php pins this signature directly
     * over socketpair fixtures; internal callers that already own an
     * absolute dial-anchored deadline use readStreamUntil.
     *
     * @param resource $stream
     * @internal
     */
    public static function readStreamWithDeadline($stream, int $maxResponseBytes, int $timeoutSec): ?string
    {
        $deadlineNs = $timeoutSec > 0
            ? (int) hrtime(true) + $timeoutSec * 1_000_000_000
            : null;
        return self::readStreamUntil($stream, $maxResponseBytes, $deadlineNs);
    }

    /**
     * Chunked bounded read with a total wall-clock deadline: read
     * until EOF (a complete body — at most $maxResponseBytes + 1
     * bytes, so the caller's over-cap check still distinguishes
     * exactly-at-cap from larger; {@see self::NO_BYTE_CAP} reads to
     * EOF with no byte ceiling), and REFUSE — never truncate — when
     * the deadline passes, a read aborts, or a blocking read returns
     * nothing without EOF. $deadlineNs null disables the deadline;
     * the loop then behaves like the pre-once-S92 bounded read,
     * governed only by socket defaults.
     *
     * This is the ONE deadline loop every wrapper read now shares
     * (php-dup-finder-once-189, landed by once-S43): streamPost's
     * PHP >= 8.4 arm calls it directly, the pre-8.4 arm reaches it
     * through the lazily-loaded LegacyStreamPost::request(), and the
     * update transport (Cli\UpdateCommand) reaches it through the
     * same helper — what once-S92 could only promise at return
     * granularity on the legacy arm is now enforced in-call on both.
     * Exposed as a seam so the mechanism stays testable
     * branch-independently (socketpair fixtures in
     * tests/Unit/Ml/MlPairClientTest.php; drip pins in
     * tests/Unit/Util/).
     *
     * @param resource $stream
     * @param int|null  $deadlineNs absolute hrtime(ns) instant, or null for no total bound
     * @internal
     */
    public static function readStreamUntil($stream, int $maxResponseBytes, ?int $deadlineNs): ?string
    {
        $limit  = $maxResponseBytes === self::NO_BYTE_CAP
            ? PHP_INT_MAX
            : $maxResponseBytes + 1;
        $buffer = '';
        while (strlen($buffer) < $limit) {
            if ($deadlineNs !== null) {
                $remainingNs = $deadlineNs - (int) hrtime(true);
                if ($remainingNs <= 0) {
                    return null;
                }
                stream_set_timeout($stream, intdiv($remainingNs, 1_000_000_000), intdiv($remainingNs % 1_000_000_000, 1_000));
            }
            $chunk = fread($stream, min(8192, $limit - strlen($buffer)));
            if ($chunk === false) {
                return null;
            }
            if ($chunk === '') {
                if (feof($stream)) {
                    break;
                }
                // A blocking read that returned nothing without EOF
                // stalled (probe on 8.3: the http wrapper surfaces
                // timed-out reads as false or ''-with-timed-out;
                // either shape means no progress to wait for).
                return null;
            }
            $buffer .= $chunk;
        }
        return $buffer;
    }

    /**
     * Protocol-error verdict for a body that does not answer its own
     * declared length (php-dup-finder-once-115, once-S92):
     *
     * - two Content-Length lines, or a non-numeric one, is a framing
     *   lie (request-smuggling class) — mismatch, refuse;
     * - exactly one numeric line must equal the bytes actually read:
     *   an inactivity-aborted stream read returns a short partial,
     *   and that is precisely the shape this check turns into null
     *   instead of a body whose JSON might happen to decode;
     * - absent (chunked/HTTP-1.0-style sidecars) — nothing to
     *   cross-check; status, the size cap and the deadline legs still
     *   apply unchanged.
     *
     * @param array<string> $headers
     */
    private static function declaredLengthMismatch(string $resp, array $headers): bool
    {
        $seen     = 0;
        $declared = 0;
        foreach ($headers as $header) {
            if (preg_match('/^content-length\s*:\s*(.*)$/i', $header, $m) !== 1) {
                continue;
            }
            $seen++;
            if ($seen > 1 || preg_match('/^\d+$/', trim($m[1])) !== 1) {
                return true;
            }
            $declared = (int) $m[1];
        }
        return $seen === 1 && $declared !== strlen($resp);
    }

    /**
     * The declared Content-Length of a reply in bytes, when it declares
     * exactly one (shell-S24, php-dup-finder-shell-025). Absent or
     * malformed is "unknown" — null, never zero: the bounded read is the
     * backstop. Duplicate numeric lines are a framing-lie shape (the
     * request-smuggling class {@see self} refuses whole on streamPost);
     * here they resolve to unknown too, and the cap+1 read still binds.
     *
     * E-23 promoted the venue out of Cli\UpdateCommand's private copy:
     * both Http GET arms need the same screen (the pre-read declared-
     * length refusal), and one framing-lie parser must not exist twice.
     *
     * @param array<array-key, mixed> $headers
     */
    public static function declaredBodyLength(array $headers): ?int
    {
        $declared = null;
        foreach ($headers as $header) {
            if (!is_string($header) || preg_match('/^Content-Length:\s*(\d+)\s*$/i', trim($header), $m) !== 1) {
                continue;
            }
            if ($declared !== null) {
                return null; // duplicate label — trust none of it
            }
            $declared = (int) $m[1];
        }

        return $declared;
    }

    /**
     * Extract HTTP status code from a response-header list: the first
     * status line wins, 0 when the headers carry none (the callers'
     * 2xx-window check then refuses — an absent status never parses as
     * success).
     *
     * @param array<string> $headers
     */
    public static function parseStatusCode(array $headers): int
    {
        foreach ($headers as $h) {
            if (preg_match('/^HTTP\/[\d.]+\s+(\d{3})/', $h, $m)) {
                return (int)$m[1];
            }
        }
        return 0;
    }

    /**
     * Extract a Retry-After delay in whole seconds from a response
     * header list (once-S45, php-dup-finder-once-111). RFC 9110 allows
     * two spellings and both decode here:
     *
     * - delta-seconds (`Retry-After: 7`) — a non-negative integer;
     * - HTTP-date (`Retry-After: Wed, 21 Oct 2015 07:28:00 GMT`) —
     *   converted against the current clock and clamped at 0 once the
     *   moment has passed.
     *
     * The FIRST `retry-after` line wins (header-name match is
     * case-insensitive, and transport header lines may carry trailing
     * CRLF — trimmed before matching). Absent, unparseable, or a
     * value that is neither spelling yields null: this class is
     * mechanics, and "no usable hint" is the honest answer it hands
     * up. No ceiling or flooring of the parsed magnitude happens here
     * — bounding is the caller's policy (see
     * {@see \Phpdup\Parallel\PairScoreWorker::backoffDelaySec()}).
     *
     * @param array<string> $headers
     */
    public static function parseRetryAfter(array $headers): ?int
    {
        foreach ($headers as $header) {
            if (preg_match('/^retry-after\s*:\s*(.*)$/i', $header, $m) !== 1) {
                continue;
            }
            $value = trim($m[1]);
            if (preg_match('/^\d+$/', $value) === 1) {
                return (int) $value;
            }
            // HTTP-date arm: only the RFC 1123 shape (day-name, DD
            // Mon YYYY HH:MM:SS + zone) is admitted. strtotime() alone
            // would happily eat relative junk like "-5" or "tomorrow"
            // and mint a fake hint out of a malformed header — the
            // grammar fence keeps the parser strict, matching this
            // class's refuse-don't-repair posture.
            if (preg_match('/^(?:Mon|Tue|Wed|Thu|Fri|Sat|Sun), \d{2} [A-Z][a-z]{2} \d{4} \d{2}:\d{2}:\d{2}/', $value) !== 1) {
                return null;
            }
            $when = strtotime($value);
            if ($when === false) {
                return null;
            }
            return max(0, $when - time());
        }
        return null;
    }
}
