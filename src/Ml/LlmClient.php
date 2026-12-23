<?php
declare(strict_types=1);

namespace Phpdup\Ml;

use Phpdup\Util\Http;
use Phpdup\Util\Json;

/**
 * Item 8.2 — generative transport for `phpdup audit`. The skeleton rides
 * the ml-pair machinery this repo already trusts for SSRF: admission
 * reuses MlPairClient::pairUrlAdmissionError() relabelled to the llm_*
 * key names, and every dial uses the pinned pairEndpointDecision() path
 * (DNS-checked once, addresses pinned into the transport, curl-then-
 * stream like the other clients — with the curl leg behind the same
 * ext-curl availability gate the siblings check, so a curl-less host
 * rides the documented stream degrade instead of a fatal curl_init()
 * (once-S14 / once-033)).
 *
 * Posture rulings this class encodes (info-doc §5c / PLAN):
 *  - the auth token rides ONLY the PHPDUP_LLM_TOKEN env var — it never
 *    enters Config, a report, or any doc, because JsonReporter embeds
 *    the config section into shipped artifacts (secrets-in-artifact law);
 *  - every outbound leg (curl and stream, and the injected transport
 *    seam's header set) carries the shared transport identity, {@see
 *    MlPairClient::transportHeaders()} with tier token 'llm-audit'
 *    (once-S82) — a sidecar log match for phpdup's audit dials;
 *  - null-on-failure everywhere: a refused address, a dead endpoint, a
 *    torn connection or a non-conforming reply all collapse to null and
 *    the audit run ships UN-ANNOTATED with a note — judgment is an
 *    enrichment, never a dependency;
 *  - responses are shape-guarded per row; partial garbage loses only the
 *    garbage rows (each verdict is independently trustworthy);
 *  - this is a one-shot CLI transport, so the ml-tier degraded-probe /
 *    backoff economics are deliberately absent (audit dials once per
 *    batch; there is no per-pair loop to protect).
 */
final class LlmClient
{
    /** Env var carrying the bearer token (the ONLY token surface). */
    public const TOKEN_ENV = 'PHPDUP_LLM_TOKEN';

    /**
     * Response cap. Own constant rather than MlClient::MAX_RESPONSE_BYTES
     * (1 MiB): a batch of verdicts for 20 packs — each with a proposal
     * paragraph — legitimately crosses 1 MiB, and truncation would look
     * like a transport failure. 4 MiB bounds a hostile endpoint's memory
     * while fitting real batches with room.
     */
    public const MAX_RESPONSE_BYTES = 4_194_304;

    public const DEFAULT_TIMEOUT_SEC = 15;

    /** Hard ceiling on packs per request — the §8.2 letter's batching. */
    public const BATCH_SIZE = 20;

    /** @var (callable(string, string, list<string>): ?string)|null */
    private $transport;

    /** @var (callable(): bool) ext-curl availability gate (once-S14) */
    private $curlAvailable;

    /** @var null|array{host: string, port: int, addresses: list<string>} */
    private ?array $decision = null;
    private bool $decisionResolved = false;

    /**
     * @param (callable(string $url, string $body, list<string> $headers): ?string)|null $transport
     *                                     injection seam — hermetic tests never open a socket
     * @param (callable(): bool)|null      $curlAvailable
     *                                     availability seam — production reads the host truth
     *                                     (function_exists('curl_init')); a curl-less pin
     *                                     forces the stream selection without uninstalling
     *                                     the extension
     */
    public function __construct(
        private readonly string $baseUrl,
        private readonly string $model = '',
        private readonly ?string $token = null,
        private readonly bool $allowPrivate = false,
               private readonly int $timeoutSec = self::DEFAULT_TIMEOUT_SEC,
        ?callable $transport = null,
        ?callable $curlAvailable = null,
    ) {
        $this->transport     = $transport;
        $this->curlAvailable = $curlAvailable ?? static fn (): bool => function_exists('curl_init');
    }

    /**
     * The token, read exactly once at use time by the command that arms
     * the client. Empty env = unset (a blank bearer is never sent).
     */
    public static function tokenFromEnv(): ?string
    {
        $raw = getenv(self::TOKEN_ENV);
        if (!is_string($raw)) {
            return null;
        }
        $trim = trim($raw);

        return $trim === '' ? null : $trim;
    }

    /**
     * Shape-only admission for the llm_url key family (zero resolver
     * calls). Name the operator's own knobs in an llm refusal, never a
     * foreign pair spelling: the leg reuses the ml-pair guard's full
     * address matrix (one refusal truth for both doors — engine-S19)
     * and relabels every pair token out of the text it returns. The
     * llm_* family is config-file-only (no argv spelling exists —
     * AuditCommand registers only --audit/--dry-run-packs), so the
     * pair guidance's CLI twin rides the strip list (and the legacy
     * allow-private hint stays stripped): an operator reading an llm
     * refusal sees exactly the keys they can set.
     */
    public static function urlAdmissionError(string $baseUrl, bool $allowPrivate): ?string
    {
        $refusal = MlPairClient::pairUrlAdmissionError(
            self::endpointUrl($baseUrl, '/annotate'),
            $allowPrivate,
        );
        if ($refusal === null) {
            return null;
        }

        return str_replace(
            [' (CLI: --ml-pair-allow-private)', ' (CLI: --ml-pair-url)', 'ml_pair_allow_private', 'ml_pair_url'],
            ['', '', 'llm_allow_private', 'llm_url'],
            $refusal,
        );
    }

    public static function endpointUrl(string $baseUrl, string $path): string
    {
        return rtrim($baseUrl, '/') . $path;
    }

    /**
     * Host portion of the configured base, for cache scoping and for the
     * audit doc's provenance block (never a token, never a URL query).
     */
    public function host(): string
    {
        $host = parse_url($this->baseUrl, PHP_URL_HOST);

        return is_string($host) && $host !== '' ? strtolower($host) : '';
    }

    public function model(): string
    {
        return $this->model;
    }

    /**
     * The bearer exists only when it carries bytes: `''` is treated as
     * unset so no request can ever ship an empty Authorization header.
     */
    public function hasToken(): bool
    {
        return $this->token !== null && $this->token !== '';
    }

    /**
     * @param list<array<string, mixed>> $packs
     * @return list<array<string, mixed>>|null normalized annotation rows, or null on any failure
     */
    public function annotateBatch(array $packs): ?array
    {
        $payload = [
            'model'        => $this->model,
            'temperature'  => 0,
            'instructions' => LlmPrompts::annotatePrompt($packs),
            'packs'        => array_map(
                static fn (array $pack): array => [
                    'finding_id' => $pack['finding_id'] ?? null,
                    'pack'       => $pack,
                ],
                $packs,
            ),
        ];
        $decoded = $this->postJson('/annotate', $payload);
        if ($decoded === null || !array_key_exists('annotations', $decoded) || !is_array($decoded['annotations'])) {
            return null;
        }

        $rows = [];
        foreach ($decoded['annotations'] as $row) {
            $normalized = self::normalizeAnnotation($row);
            if ($normalized === null) {
                continue; // per-row shape guard: garbage rows lose only themselves
            }
            $rows[$normalized['finding_id']] ??= $normalized;
        }

        return $rows === [] ? null : array_values($rows);
    }

    /**
     * @param list<array<string, mixed>> $annotated
     * @return array{themes: list<array<string, mixed>>, summary: string, landing_order: list<string>}|null
     */
    public function mergeThemes(array $annotated): ?array
    {
        $payload = [
            'model'        => $this->model,
            'temperature'  => 0,
            'instructions' => LlmPrompts::themesPrompt($annotated),
            'findings'     => $annotated,
        ];
        $decoded = $this->postJson('/themes', $payload);
        if ($decoded === null) {
            return null;
        }

        return self::normalizeThemes($decoded);
    }

    /**
     * Shape gate + normalization for a themes payload, shared by the wire
     * decode (mergeThemes) and the cache READ leg (m-1, item 8.2 r1): a
     * stored T- entry is operator-writable disk and must clear the SAME
     * contract a fresh response clears before it is trusted into the
     * document — a hand-edited or half-migrated entry degrades to a miss,
     * never to a render-time TypeError.
     *
     * @param array<mixed> $decoded
     * @return array{themes: list<array{name: string, label: string, members: list<string>}>, summary: string, landing_order: list<string>}|null
     */
    public static function normalizeThemes(array $decoded): ?array
    {
        if (!is_array($decoded['themes'] ?? null) || !is_string($decoded['summary'] ?? null)
            || !is_array($decoded['landing_order'] ?? null)) {
            return null;
        }

        $themes = [];
        foreach ($decoded['themes'] as $theme) {
            if (!is_array($theme) || !is_string($theme['name'] ?? null) || $theme['name'] === ''
                || !is_array($theme['members'] ?? null)) {
                return null;
            }
            $members = [];
            foreach ($theme['members'] as $member) {
                if (!is_string($member) || $member === '') {
                    return null;
                }
                $members[] = $member;
            }
            $themes[] = [
                'name'    => $theme['name'],
                'label'   => is_string($theme['label'] ?? null) ? $theme['label'] : '',
                'members' => $members,
            ];
        }
        $landing = [];
        foreach ($decoded['landing_order'] as $step) {
            if (!is_string($step) || $step === '') {
                return null;
            }
            $landing[] = $step;
        }

        return ['themes' => $themes, 'summary' => $decoded['summary'], 'landing_order' => $landing];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<mixed>|null
     */
    private function postJson(string $path, array $payload): ?array
    {
        // shell-S50 (json-venue consolidation, acceptance-1): the OUTBOUND
        // request body encodes through the shared venue BEFORE any dial is
        // opened — the Socketpair-Law discipline of encode-first, send-
        // second — so a failure is a named refusal with no half-open
        // request. The venue's substitution is this class's outbound
        // doctrine: a scanned byte that is not valid UTF-8 inside a pack
        // excerpt crosses the wire as U+FFFD instead of the whole request
        // dying on the encoder. What substitution cannot save (an INF/NAN
        // echoed from a persisted `1e999`, a cycle — programming-error
        // class on hand-built payloads) keeps this leg's never-fatal audit
        // contract but stops laundering the reason: the full detail rides
        // the operator channel (the once-S97 voice — error_log here, wire
        // untouched), and the batch answers its existing 'transport or
        // shape refusal' degrade note through the null the command already
        // handles. The old silent `=== false → null` is gone.
        try {
            $body = Json::encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (\JsonException $e) {
            error_log('phpdup audit: LLM request body for ' . $path . ' is not wire-encodable: ' . $e->getMessage());

            return null;
        }
        $raw = $this->transport === null
            ? $this->post($path, $body)
            : ($this->transport)(self::endpointUrl($this->baseUrl, $path), $body, $this->wireHeaders());
        if ($raw === null || $raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : null;
    }

    /** @return list<string> */
    private function headerLines(): array
    {
        $headers = [];
        if ($this->token !== null && $this->token !== '') {
            $headers[] = 'Authorization: Bearer ' . $this->token;
        }

        return $headers;
    }

    /**
     * once-S82 (php-dup-finder-once-188): the FULL header set every
     * outbound leg of this client sends — the stable transport
     * identity first (the shared pair-door policy, {@see
     * MlPairClient::transportHeaders()}, tier token 'llm-audit' so a
     * sidecar access log distinguishes audit dials from pair scoring
     * with one grep), then the optional bearer. One authority for all
     * three doors: the curl leg, the stream leg, and the injected
     * transport seam, which now receives exactly what the real legs
     * would send.
     *
     * @return list<string>
     */
    private function wireHeaders(): array
    {
        return array_merge(MlPairClient::transportHeaders('llm-audit'), $this->headerLines());
    }

    private function post(string $path, string $body): ?string
    {
        $url      = self::endpointUrl($this->baseUrl, $path);
        $decision = $this->decision();
        if ($decision === null) {
            return null;
        }

        // Transport selection (once-S14): mirrors the sibling clients
        // (MlClient::postJson, MlPairClient::postJson) — the curl leg
        // is reached only under the ext-curl gate, so a curl-less host
        // rides the stream leg instead of fataling in Http::curlPost's
        // curl_init(). On a curl-bearing host the pre-existing ladder
        // is unchanged: curl first, stream on any curl-level failure.
        if (($this->curlAvailable)()) {
            $response = $this->postCurl($url, $body, $decision);
            if ($response !== null) {
                return $response;
            }
        }

        return $this->postStream($url, $body, $decision);
    }

    /**
     * curl seam (the gated helper the once-033 grep-ban names): this is
     * the only `Http::curlPost` call site in this file, reachable only
     * through post()'s ext-curl gate. Fresh handle per call — like
     * MlClient, this transport dials once per batch, so the pair
     * client's keep-alive economics (engine-S21) would buy nothing.
     *
     * @param array{host: string, port: int, addresses: list<string>} $decision
     */
    private function postCurl(string $url, string $body, array $decision): ?string
    {
        return Http::curlPost(
            $url,
            $body,
            MlClient::curlPinEntries($decision),
            null,
            $this->timeoutSec,
            self::MAX_RESPONSE_BYTES,
            $this->wireHeaders(),
        );
    }

    /**
     * stream seam: the documented degrade path (curl-less host, or a
     * curl-level failure on a bearing one), shared with both siblings
     * through Util\Http::streamPost.
     *
     * @param array{host: string, port: int, addresses: list<string>} $decision
     */
    private function postStream(string $url, string $body, array $decision): ?string
    {
        return Http::streamPost(
            MlClient::pinnedStreamRequest($url, $decision),
            $body,
            $this->timeoutSec,
            self::MAX_RESPONSE_BYTES,
            $this->wireHeaders(),
        );
    }

    /**
     * @return array{host: string, port: int, addresses: list<string>}|null
     */
    private function decision(): ?array
    {
        if ($this->decisionResolved) {
            return $this->decision;
        }
        $this->decisionResolved = true;
        // The Config door already admitted llm_url's SHAPE under the
        // llm_* spelling (LlmClient::urlAdmissionError). This call is the
        // dial-time DNS + address-matrix decision feeding the pinning;
        // its internal re-admission speaks the ml_* key names because it
        // is the shared MlPairClient guard reached with default params.
        $this->decision = MlPairClient::pairEndpointDecision(
            self::endpointUrl($this->baseUrl, '/annotate'),
            $this->allowPrivate,
        );

        return $this->decision;
    }

    /**
     * Public shape gate for cached verdict entries: the cache directory is
     * operator-writable disk, so a cached row is re-validated through the
     * SAME normalizeAnnotation contract before it is trusted into a
     * document — a corrupted or hand-edited entry degrades to a miss.
     *
     * @param array<mixed> $row
     */
    public static function annotationRowValid(array $row): bool
    {
        return self::normalizeAnnotation($row) !== null;
    }

    /**
     * @param array<mixed> $row
     * @return array{finding_id:string,title:string,proposal:string,risk:string,effort:string,intentional:bool}|null
     */
    private static function normalizeAnnotation(mixed $row): ?array
    {
        if (!is_array($row)) {
            return null;
        }
        $findingId = $row['finding_id'] ?? null;
        if (!is_string($findingId) || $findingId === '') {
            return null;
        }
        foreach (['title', 'proposal', 'risk', 'effort'] as $field) {
            if (!is_string($row[$field] ?? null)) {
                return null;
            }
        }
        $risk = strtolower(trim((string) $row['risk']));
        if (!in_array($risk, LlmPrompts::RISKS, true)) {
            return null;
        }
        $effort = strtoupper(trim((string) $row['effort']));
        if (!in_array($effort, LlmPrompts::EFFORTS, true)) {
            return null;
        }
        if (!is_bool($row['intentional'] ?? null)) {
            return null;
        }

        return [
            'finding_id'  => $findingId,
            'title'       => trim((string) $row['title']),
            'proposal'    => trim((string) $row['proposal']),
            'risk'        => $risk,
            'effort'      => $effort,
            'intentional' => $row['intentional'],
        ];
    }
}
