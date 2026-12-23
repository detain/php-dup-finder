<?php
declare(strict_types=1);

namespace Phpdup\Util;

use Phpdup\Server\Application;
use SugarCraft\Async\ForkChannel;

/**
 * Single ledger of the inter-process wire ceilings and the two
 * primitives that enforce them (once-S74 / php-dup-finder-once-089,
 * the UP-02 carry-over that adopts the hardened frame codec in one
 * shared home instead of a per-channel fork). once-S166/UP-07 completes
 * the picture: the frame ceiling is no longer a local number at all —
 * it names sugar-async's ForkChannel::MAX_FRAME_BYTES, so the pool's
 * dialect and the family's forked-channel codec share ONE truth.
 *
 * Two channels speak two dialects: the forked worker pool streams
 * length-prefixed frames (a four-byte big-endian prefix followed by
 * exactly that many serialized payload bytes), and the serve worker
 * speaks newline-terminated request lines. Before this class each
 * channel carried its own discipline: the pool accepted any announced
 * length up to the uint32 range of the prefix field and buffered
 * toward it with no ceiling, and the line reader's bound was a
 * derivation private to the one class that happened to own it. Both
 * are single-source here.
 *
 * The byte format is deliberately unchanged — encode emits exactly the
 * prefix shape the pool has always written — so frames crossing a
 * mixed-version wire still decode, and every S13-era byte pin replays
 * untouched. What is new is refusal: a record larger than the cap
 * fails loud at encode time, and an announced length larger than the
 * cap fails loud at header time, before a single payload byte is
 * buffered. Callers keep their own error vocabulary (worker indices,
 * ACK texts, exit taxonomy) and ask Framing only for the numbers and
 * the enforcement points.
 *
 * Deliberate non-feature: no self-imposed read deadlines live here.
 * shell-S13's doctrine governs both transports — a stuck peer is a
 * lifecycle question answered by the pool's cancel/escalation and the
 * serve layer's timeouts, never laundered into a codec-level clock
 * that would invent a second failure taxonomy.
 */
final class Framing
{
    /**
     * Bytes in the big-endian length prefix of one pool frame.
     * The uint32 range of the field itself (four gigabytes) is a
     * transport fact, not a policy — {@see MAX_FRAME_BYTES} is the
     * policy that keeps a hostile or corrupt announcement from
     * turning into an unbounded parent buffer.
     */
    public const HEADER_BYTES = 4;

    /**
     * Ceiling for one length-prefixed pool frame payload, in bytes,
     * enforced in BOTH directions (encode refuses to emit above it,
     * the drain loop refuses to buffer an announcement above it).
     *
     * once-S166 (UP-07, owner ruling b): this number no longer lives
     * here. The same four-byte dialect ships in sugar-async's
     * {@see ForkChannel}, and the two ceilings had drifted apart —
     * phpdup's pool accepted 256 MiB while the family's forked-channel
     * codec caps at 16 MiB, so a mixed-version relay silently
     * disagreed about which frames are lawful. The split is resolved
     * in code by naming the upstream constant as the single source:
     * one dialect, one cap, one home. The adoption LOWERS the pool
     * ceiling from 256 MiB to 16 MiB; legitimate pool records are
     * per-block, per-pair or per-cluster rows — kilobytes to low
     * megabytes — and the serve layer's HTTP body admission
     * ({@see Application::MAX_BODY_BYTES}, which already sources the
     * line cap below) carries the SAME 16 MiB number, so both phpdup
     * wire ceilings and the family codec now agree. Raising it stays
     * a deliberate policy edit — at the single upstream home, not a
     * local widening.
     */
    public const MAX_FRAME_BYTES = ForkChannel::MAX_FRAME_BYTES;

    /**
     * Ceiling for one newline-terminated wire line, shared by the
     * worker's RUN-frame reader and every future serve-side reader of
     * worker lines (the acceptance cap the plan asked both readers to
     * share). Derived from the HTTP body admission ceiling — the
     * +1024 headroom covers the frame decoration many times over —
     * so the two layers cannot silently drift: one number, two
     * readers.
     */
    public const MAX_LINE_BYTES = Application::MAX_BODY_BYTES + 1024;

    /**
     * E-05 (php-dup-finder-once-014): the terminal `plugin_notes` row
     * flavor of the forked worker pool — the wire leg that carries
     * normalization-plugin skip notes minted INSIDE a child out to the
     * master, where PreprocessStage ingests them onto the run's
     * `summary.scan_notes` carrier. Before this flavor existed the
     * child's Normalizer memoised its throws perfectly and the notes
     * died with the child: the run exited 0 and never named a skip.
     *
     * The record shape is SCALAR-JSON ONLY — the Socketpair law:
     * `array{type: 'plugin_notes', payload: string}` where the payload
     * is a JSON list of single-line note strings (the exact text
     * Normalizer::pluginSkipNotes() renders on the in-process legs).
     * No class, no object ever rides it, so the SerializedClassAllowList
     * admission posture and the shell-S11/S12 class-header byte gate
     * stay untouched by this flavor — a conforming frame carries zero
     * class headers to screen.
     *
     * Terminal-by-contract: the row is yielded once, AFTER every file
     * of the worker's batch completed. A child killed mid-plugin
     * never emits it, so a contained failure stays contained — the
     * master can only ever ingest notes a worker actually minted.
     */
    public const ROW_PLUGIN_NOTES = 'plugin_notes';

    /**
     * sh-27 (php-dup-finder-shell-029): the per-file block row flavor of
     * the forked worker pool — ONE row carrying ONE serialized envelope
     * with every comparable block the worker minted for one file, where
     * the historic wire paid one frame per block. The row itself stays
     * SCALAR (array{type: 'blockfile', file: string, payload: string}):
     * the Socketpair law is honoured even harder than by the per-block
     * stream it replaces, because the Block objects now ride a nested
     * byte string that the pool never unserializes at the frame layer —
     * the master-side screen (IndexStore::decodeBlockFileBlob) admits
     * them through the same SerializedClassAllowList posture as before.
     */
    public const ROW_BLOCK_FILE = 'blockfile';

    /**
     * sh-27: self-identifying prefix of the per-file block envelope —
     * the ONE shape both the cold-path wire row and the IndexStore disk
     * payload speak, so the persisted bytes are literally the received
     * bytes (disk payload = wire payload, wrapped only in the cache
     * blob framing and the existing hash/config-key/version header).
     * Bumping the envelope means bumping IndexStore::PARSER_VERSION in
     * the same commit: old stores refuse through the version gate and
     * this prefix never has to be parsed twice.
     */
    public const BLOCK_FILE_PREFIX = 'PHPDUP-BF1:';

    /**
     * sh-27: mint the per-file block envelope — the prefix plus the
     * serialization of the file's block list under its one 'blocks'
     * key, the same array shape the historic per-file cache payload
     * carried. Pure byte codec: no policy, no allow-list, no clock.
     *
     * @param list<\Phpdup\Extraction\Block> $blocks
     */
    public static function encodeBlockFilePayload(array $blocks): string
    {
        return self::BLOCK_FILE_PREFIX . serialize(['blocks' => $blocks]);
    }

    /**
     * Whether $bytes carry the per-file block envelope prefix.
     */
    public static function isBlockFilePayload(string $bytes): bool
    {
        return str_starts_with($bytes, self::BLOCK_FILE_PREFIX);
    }

    /**
     * Strip the envelope prefix, returning the serialized payload body
     * for the caller's screened unserialize — or null when $bytes are
     * not a per-file block envelope at all (foreign shape).
     */
    public static function unwrapBlockFilePayload(string $bytes): ?string
    {
        if (!self::isBlockFilePayload($bytes)) {
            return null;
        }
        return substr($bytes, strlen(self::BLOCK_FILE_PREFIX));
    }

    /**
     * Frame one pool record into the unchanged wire shape: the
     * four-byte big-endian payload length followed by the serialized
     * payload.
     *
     * @param mixed $record           anything the worker may stream
     * @param int   $maxPayloadBytes  ceiling for the serialized payload;
     *                                defaults to the shared
     *                                {@see self::MAX_FRAME_BYTES} and is
     *                                parameterised ONLY so the boundary
     *                                is unit-provable without allocating
     *                                a cap-sized string (the production
     *                                call site passes no second argument —
     *                                pinned structurally in WorkerPoolTest)
     * @throws \RuntimeException when the payload exceeds the cap, naming
     *                           both numbers: an oversized record is an
     *                           explicit protocol error, never a silent
     *                           unbounded buffer
     */
    public static function encode(mixed $record, int $maxPayloadBytes = self::MAX_FRAME_BYTES): string
    {
        $payload = serialize($record);
        self::checkPayloadLength(strlen($payload), $maxPayloadBytes);

        return pack('N', strlen($payload)) . $payload;
    }

    /**
     * Integer boundary check behind {@see self::encode()} — public so
     * the cap can be pinned at its exact edge without paying for a
     * cap-sized allocation.
     *
     * @throws \RuntimeException naming the announced size and the cap.
     */
    public static function checkPayloadLength(int $bytes, ?int $cap = null): void
    {
        $cap ??= self::MAX_FRAME_BYTES;
        if ($bytes > $cap) {
            throw new \RuntimeException(
                'Framing: refusing to emit a ' . $bytes . '-byte frame payload above the '
                    . $cap . '-byte wire cap — shrink the record or raise the cap deliberately.'
            );
        }
    }

    /**
     * Bounded accumulation of one newline-terminated line (once-S74
     * extraction of the once-S46 discipline, byte-for-byte identical
     * semantics — the worker reader's three refusal arms still live
     * in AnalysisWorker and read this result).
     *
     * A chunk-wise read, never an unbounded `fgets` without a length
     * argument: accumulation stops the moment the delimiter is seen,
     * and can never pass the cap plus one byte of slack, so neither a
     * peer dribbling an endless line nor one announcing more than a
     * line's worth can grow a reader's buffer without bound.
     * `pastCap` distinguishes "refused at the cap" from "peer closed
     * short"; a line whose delimiter lands exactly one byte past the
     * cap content is still complete.
     *
     * @param resource $stream
     * @return array{bytes: string, terminated: bool, pastCap: bool}
     */
    public static function readLineBounded($stream, int $maxBytes): array
    {
        $buffer = '';
        $terminated = false;
        while (strlen($buffer) <= $maxBytes) {
            $chunk = @fread($stream, min(4096, $maxBytes + 1 - strlen($buffer)));
            if ($chunk === false || $chunk === '') {
                break; // peer closed or read error: the sentinel never arrived
            }
            $buffer .= $chunk;
            $newline = strpos($buffer, "\n");
            if ($newline !== false) {
                $terminated = true;
                $buffer = substr($buffer, 0, $newline);
                break;
            }
        }

        return [
            'bytes' => $buffer,
            'terminated' => $terminated,
            'pastCap' => !$terminated && strlen($buffer) > $maxBytes,
        ];
    }
}
