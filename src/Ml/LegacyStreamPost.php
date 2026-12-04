<?php
declare(strict_types=1);

namespace Phpdup\Ml;

use Phpdup\Util\Http;

/**
 * Legacy stream transport: the ONLY home of a compiled read of the
 * $http_response_header magic variable in the whole tree.
 *
 * PHP 8.5 deprecates that magic variable (replaced by
 * http_get_last_response_headers()) — and the deprecation flags the
 * compiled read itself, so any literal in a file loaded on 8.5 fires even
 * when its branch never executes. A variable-variable cannot substitute:
 * the stream wrapper materialises the symbol only for direct compiled CV
 * reads in the scope that performed the fopen. This class therefore keeps
 * each fopen and its magic read in ONE pre-8.4-only scope, and — critically
 * — is reached ONLY from function_exists('http_get_last_response_headers')
 * false branches. PHP resolves those class references lazily at execution
 * time, so on PHP >= 8.4/8.5 this file is never compiled and the
 * deprecation stays silent.
 *
 * Since once-S43 (php-dup-finder-once-189, absorbing once-S09/once-025)
 * this is the single legacy home for EVERY wrapper dial in the tree: the
 * Ml transport legs (Util\Http::streamPost) and, from this change, the
 * self-update legs (Cli\UpdateCommand::fetchJson/downloadFile) whose
 * inline fallback reads it replaces. DO NOT reference LegacyStreamPost
 * outside those transports (tests included); their pre-8.5 pins exercise
 * it exactly as the callers do.
 *
 * The census pin in tests/Unit/Util/HttpTest.php keeps this file at
 * EXACTLY its compiled-read count (two since once-S43: request() and
 * open()) and everything on the always-compiled path — both Ml clients,
 * Util\Http, UpdateCommand and bin/phpdup — at zero.
 */
final class LegacyStreamPost
{
    /**
     * GET-or-POST through the PHP stream wrapper with the caller-supplied
     * context options, reading the body in bounded chunks against a total
     * wall-clock deadline (php-dup-finder-once-189, once-S43): the old
     * single stream_get_contents carried no in-call bound at all, so a
     * slow-drip endpoint held the call for the whole transfer and only
     * the caller's post-hoc total check refused the late reply. The loop
     * is the same core Util\Http uses on the >= 8.4 arm
     * ({@see Http::readStreamUntil()}), which is what makes the two arms
     * refuse at the same granularity.
     *
     * The deadline is honoured from the CALLER's dial anchor: pass the
     * absolute hrtime(ns) instant, null disables the in-call bound (the
     * caller's post-arm net still refuses a late completion, and the
     * context's own 'timeout' continues to govern the fopen window —
     * unchanged shape from before this change).
     *
     * @param array<string, mixed> $ctxOpts         stream context options (method/header/content/timeout…)
     * @param int                  $maxResponseBytes response ceiling; the read takes at most one byte more so a cap-length body survives and a longer one is still refused whole by the caller's over-cap check; {@see Http::NO_BYTE_CAP} reads to EOF uncapped
     * @param int|null             $deadlineNs      absolute hrtime(ns) total-transfer deadline, or null
     * @param bool                 $isHttpDial      whether the URL's scheme is one the wrapper sets response headers for; false (file:/custom seam) skips the magic read, whose symbol the wrapper never binds there — the same guard the inline update legs carried before this isolation
     *
     * @return array{0: ?string, 1: list<string>} body (null on transport failure, deadline overrun or stalled read) and response headers
     */
    public static function request(string $url, array $ctxOpts, int $maxResponseBytes, ?int $deadlineNs, bool $isHttpDial = true): array
    {
        $ctx = stream_context_create($ctxOpts);
        $fh  = @fopen($url, 'r', false, $ctx);
        if ($fh === false) {
            return [null, []];
        }
        $resp = Http::readStreamUntil($fh, $maxResponseBytes, $deadlineNs);
        // The (array) cast mirrors MlPairClient's original inline pattern:
        // it pins the value to a definite list<string> for psalm's
        // possibly-undefined modelling of the magic variable.
        $headers = $isHttpDial ? (array) $http_response_header : [];
        fclose($fh);
        if ($resp === null) {
            return [null, $headers];
        }
        return [$resp, $headers];
    }

    /**
     * Open a wrapper stream and return the handle WITH its response
     * headers, read in the opening scope (the magic variable belongs to
     * the scope that performed the fopen — it cannot be recovered by a
     * later caller-side read from here). This is the download leg: the
     * caller streams the body itself and needs the headers (status,
     * Content-Length) up front, exactly as the >= 8.4 arm reads them via
     * http_get_last_response_headers() after its own fopen.
     *
     * No deadline binds the fopen window here — the caller's context
     * 'timeout' governs connect as before, and the caller's wall-clock
     * deadline governs the copy loop it owns.
     *
     * @param array<string, mixed> $ctxOpts stream context options
     * @param bool                 $isHttpDial scheme guard as in {@see self::request()}
     *
     * @return array{0: resource|null, 1: list<string>} open handle (null when the dial failed) and response headers
     */
    public static function open(string $url, array $ctxOpts, bool $isHttpDial = true): array
    {
        $ctx = stream_context_create($ctxOpts);
        $fh  = @fopen($url, 'r', false, $ctx);
        if ($fh === false) {
            return [null, []];
        }
        $headers = $isHttpDial ? (array) $http_response_header : [];
        return [$fh, $headers];
    }
}
