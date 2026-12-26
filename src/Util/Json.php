<?php
declare(strict_types=1);

namespace Phpdup\Util;

/**
 * The tool's single JSON serializer.
 *
 * `json_encode()` returns `false` on any failure. Under `declare(strict_types=1)`
 * a `false` handed to a `string` parameter — a report file's contents — aborts
 * the run with a bare `TypeError`, and the `(string)` cast variant collapses it
 * to an empty line written silently into an append-only report. Every report
 * payload here can carry raw filesystem path bytes (`Block::$file`) and observed
 * source literals that are not valid UTF-8: exactly the input that makes a
 * plain `json_encode` return `false`.
 *
 * {@see Json::encode()} centralises the two flags that make that bug class
 * impossible — `JSON_THROW_ON_ERROR` (a failure becomes a loud, named
 * {@see \JsonException}, never a falsy value) and `JSON_INVALID_UTF8_SUBSTITUTE`
 * (invalid bytes become U+FFFD, so a hostile file name degrades to a
 * substituted, still-valid record instead of killing the whole report). Callers
 * pass their own formatting flags; the safety flags are always added on top, so
 * a clean payload serializes byte-for-byte as before.
 *
 * The class carries exactly two voices, in one file (shell-S50): the record
 * voice of {@see Json::encode()} — degrade-to-keep — for payloads whose bytes
 * are READ, and the wire voice of {@see Json::encodeWire()} — refuse-to-keep —
 * for payloads whose exact bytes ARE their identity (digests, cache keys,
 * dispatch frames). Choosing a voice is the call site's only decision; the
 * flags behind each voice live here and nowhere else.
 *
 * Since sh-34 the sentence above is literally true tree-wide: the sweep
 * retired the last hand-rolled `json_encode` sites — the mined-row and
 * plugin-note frames in Parallel\PreprocessWorker (wire voice; the note
 * frame keeps its documented E-05 substitution through the record voice),
 * the pack-sizing and audit-document arms in Cli\AuditCommand (record
 * voice, shipper-parity flags), and the 500 body in Cli\ServeCommand
 * (record voice) — leaving this file as the only place in src/ that calls
 * the native encoder.
 */
final class Json
{
    /**
     * Flags forced into every encode. A caller's formatting flags are OR-ed
     * with these and never override or clear them.
     */
    public const SAFETY_FLAGS = JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE;

    /**
     * Flags forced into every {@see encodeWire()} call. Deliberately WITHOUT
     * `JSON_INVALID_UTF8_SUBSTITUTE`: on an identity lane a substitution would
     * silently rewrite the bytes that ARE the identity — two payloads
     * differing only in their invalid bytes would collapse onto one digest,
     * and a retained descriptor would fingerprint bytes no wire ever carried.
     * Malformed UTF-8 is therefore corruption to REFUSE on these lanes, not a
     * record to degrade; `JSON_THROW_ON_ERROR` alone makes the refusal total.
     */
    public const WIRE_FLAGS = JSON_THROW_ON_ERROR;

    /**
     * Serialize `$value` to a JSON string, guaranteeing a real string or a
     * thrown {@see \JsonException} — never `false`, never a silent empty write.
     *
     * @param int $flags caller's formatting flags (e.g. `JSON_PRETTY_PRINT`);
     *                   {@see SAFETY_FLAGS} are added automatically.
     * @throws \JsonException when the value has no JSON representation that
     *                        substitution can save (an unencodable resource,
     *                        a reference cycle, or a depth overrun).
     */
    public static function encode(mixed $value, int $flags = 0): string
    {
        try {
            $json = json_encode($value, $flags | self::SAFETY_FLAGS);
        } catch (\JsonException $e) {
            // Re-surface the terse native error as a self-documenting
            // failure: the previous exception is chained so `--debug` still
            // reaches the original reason. The house prefix rides the
            // surfacing venue (the audit door's `phpdup: ` line, the CLI's
            // error box) — RIDER-B (E-52 CARRYOF): a bake here doubled the
            // prefix on the audit route and broke the serve tier's bare
            // JSON message field.
            throw new \JsonException(
                'report payload could not be encoded to JSON ('
                . $e->getMessage() . ') — it holds a value with no JSON representation.',
                (int) $e->getCode(),
                $e,
            );
        }

        // Defensive: JSON_THROW_ON_ERROR makes this unreachable, but the
        // declared return type is string|false, so fail closed rather than
        // let a hypothetical falsy slip into a `string` report writer.
        if ($json === false) {
            throw new \JsonException(
                'report payload could not be encoded to JSON (unknown error).',
                JSON_ERROR_NONE,
            );
        }

        return $json;
    }

    /**
     * Serialize a WIRE FRAME — bytes whose exactness is their identity.
     *
     * This is the encode voice for digests, cache keys and dispatch frames
     * (shell-S50, the json-venue consolidation). Two differences from
     * {@see encode()} are deliberate and total:
     *
     * - invalid UTF-8 is NOT substituted — see {@see WIRE_FLAGS}: on these
     *   lanes a U+FFFD would fold distinct payloads onto one fingerprint, so
     *   a malformed byte raises the same {@see \JsonException} the strict
     *   native encode raises, before any row, blob or socket exists;
     * - the native exception passes through UNWRAPPED. Wire callers name the
     *   refusal in their own grammar at the call site (the serve 400
     *   "job payload is not wire-encodable: …", the worker ERR frame, the
     *   pack-key belt), and those surfaces keep their documented reason text
     *   byte-identical — the venue must not re-voice a refusal that another
     *   venue leg has already pinned.
     *
     * @param int $flags caller's formatting flags; {@see WIRE_FLAGS} are
     *                   added automatically.
     * @throws \JsonException on any value json cannot represent strictly —
     *                        invalid UTF-8, INF/NAN, a reference cycle, a
     *                        resource, or a depth overrun.
     */
    public static function encodeWire(mixed $value, int $flags = 0): string
    {
        $json = json_encode($value, $flags | self::WIRE_FLAGS);

        // Defensive: JSON_THROW_ON_ERROR makes this unreachable, but the
        // declared return type is string|false, so fail closed — mirroring
        // encode()'s posture without re-voicing (native messages flow
        // through unwrapped by contract above; this arm carries no native
        // reason to pass on).
        if ($json === false) {
            throw new \JsonException('wire payload could not be encoded to JSON (unknown error)');
        }

        return $json;
    }
}
