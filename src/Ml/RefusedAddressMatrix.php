<?php

declare(strict_types=1);

namespace Phpdup\Ml;

/**
 * The one shared refused-address matrix behind BOTH ML URL gates.
 *
 * engine-S19 (php-dup-finder-engine-021 + once-193 + once-194): the two
 * ML clients each carried their own bit checks over the inet_pton wire
 * form, and the IPv6 side of that law drifted. The pair door learned the
 * NAT64 64:ff9b::/96 embedding class (php-dup-finder-once-083) while
 * MlClient never gained the sibling arm, and neither client recursed
 * into the 6to4 2002::/16 (RFC 3056) or Teredo 2001:0000::/32 (RFC 4380)
 * embeddings at all — once-193/once-194's unshielded class-cousins of
 * once-083's bypass. `http://[64:ff9b::7f00:1]/` is 127.0.0.1 wearing
 * IPv6 bytes; `http://[2002:7f00:1::]/` and the Teredo client field are
 * the same trick under different prefixes. One law, one home, both gates.
 *
 * Venue choice: a dedicated final class inside src/Ml (NOT Util/Http,
 * NOT a cross-namespace helper) keeps both clients' public surfaces
 * byte-unchanged — each still exposes its own private matrix name
 * (MlClient::isBlockedBytes(), MlPairClient::refusedAddressReason()) as
 * a one-line delegate to this class, so every existing call site,
 * structural pin and refusal-grammar test keeps its anchor.
 *
 * The verdicts are policy sentences naming the refused space. Under
 * allowPrivate=false (default policy, and the only policy MlClient ever
 * applies) the refused set is:
 * - IPv4: 0.0.0.0/8, RFC 1918 (10/8, 172.16-31, 192.168), CGNAT
 *   100.64.0.0/10, 127.0.0.0/8, 169.254.0.0/16, 192.0.0.0/24,
 *   198.18.0.0/15, and 224.0.0.0/4 (multicast/reserved/broadcast).
 * - IPv6: ::1, ff00::/8, fc00::/7, fe80::/10, and the IPv4-embedded
 *   classes — IPv4-compatible ::/96, IPv4-mapped ::ffff:0:0/96, NAT64
 *   64:ff9b::/96, 6to4 2002::/16, and Teredo 2001:0000::/32 (server
 *   field plaintext in bytes 4-7, client field bitwise-complemented in
 *   bytes 12-15 per RFC 4380 §2.2) — each of which defers to the IPv4
 *   matrix over the embedded address, so a public embed (e.g. NAT64 to
 *   192.0.2.3) is admitted and only refused embeds refuse.
 *
 * allowPrivate=true is the pair door's ml_pair_allow_private opt-in: it
 * admits the PRIVATE families (loopback, RFC 1918, CGNAT, link-local,
 * ULA, ::1 and their embedded forms) while the reserved classes (0/8,
 * 192.0.0.0/24, 198.18.0.0/15, all multicast, Teredo/6to4/NAT64
 * recursions onto reserved space) stay refused. The sentence split lets
 * the door distinguish the two, unchanged since once-108/once-S39.
 */
final class RefusedAddressMatrix
{
    /**
     * Shared refused-address vectors for the parity pins — the ONE home
     * of the vector list both test files iterate through both gates
     * (engine-S19 acceptance 2; once-061 law: no copy-paste predicate
     * and no per-test diverging lists). Each entry maps a label to
     * [inet_pton-parseable host text, the family sentence this matrix
     * must name for it]. @internal test seam — production code must not
     * branch on this list; it mirrors the bit logic, it does not drive it.
     */
    public const REFUSED_ADDRESS_VECTORS = [
        'IPv4 loopback'            => ['127.0.0.1', 'loopback 127.0.0.0/8'],
        'IPv4 this-network'        => ['0.0.0.0', '0.0.0.0/8 (this-network/unspecified)'],
        'IPv4 RFC 1918'            => ['10.1.2.3', 'RFC 1918 private'],
        'IPv4 CGNAT'               => ['100.64.0.1', 'CGNAT 100.64.0.0/10'],
        'IPv4 cloud metadata'      => ['169.254.169.254', 'link-local 169.254.0.0/16'],
        'IPv4 benchmarking'        => ['198.18.0.1', 'benchmarking 198.18.0.0/15'],
        'IPv4 multicast'           => ['224.0.0.1', 'multicast/reserved 224.0.0.0/4'],
        'IPv6 loopback ::1'        => ['::1', 'IPv6 loopback ::1'],
        'IPv6 link-local'          => ['fe80::1', 'link-local fe80::/10'],
        'IPv6 ULA'                 => ['fd12:3456::8', 'unique-local fc00::/7'],
        'IPv6 multicast'           => ['ff02::1', 'IPv6 multicast ff00::/8'],
        'v4-compatible ::/96'      => ['::127.0.0.1', 'IPv4-compatible ::/96 wrapping loopback 127.0.0.0/8'],
        'v4-mapped ::ffff/96'      => ['::ffff:127.0.0.1', 'IPv4-mapped ::ffff:0:0/96 wrapping loopback 127.0.0.0/8'],
        'NAT64 loopback'           => ['64:ff9b::7f00:1', 'NAT64 64:ff9b::/96 wrapping loopback 127.0.0.0/8'],
        'NAT64 RFC 1918'           => ['64:ff9b::a00:1', 'NAT64 64:ff9b::/96 wrapping RFC 1918 private'],
        'NAT64 this-network'       => ['64:ff9b::1', 'NAT64 64:ff9b::/96 wrapping 0.0.0.0/8 (this-network/unspecified)'],
        '6to4 loopback'            => ['2002:7f00:1::', '6to4 2002::/16 wrapping loopback 127.0.0.0/8'],
        '6to4 cloud metadata'      => ['2002:a9fe:a9fe::', '6to4 2002::/16 wrapping link-local 169.254.0.0/16'],
        'Teredo client loopback'   => ['2001:0000:4e1c:72ed:ffff:ffff:80ff:fffe', 'Teredo 2001:0000::/32 client wrapping loopback 127.0.0.0/8'],
        'Teredo server RFC 1918'   => ['2001:0000:0a01:203:ffff:ffff:f7f7:f7f7', 'Teredo 2001:0000::/32 server wrapping RFC 1918 private'],
    ];

    /**
     * Publicly routable (and boundary-under) hosts BOTH gates must keep
     * admitting — the over-refusal half of the parity pin. TEST-NET and
     * documentation prefixes are not refused space. @internal test seam.
     */
    public const PUBLICLY_ROUTABLE_VECTORS = [
        '8.8.8.8',
        '203.0.113.7',
        '198.51.100.10',
        '192.0.2.3',
        '2001:db8::1',
        'fbff::1',
        'fe7f::1',
        '::ffff:8.8.8.8',
        '64:ff9b::c000:203',
        '2002:c000:203::',
        '2001:0000:4e1c:72ed:ffff:ffff:f7f7:f7f7',
    ];

    /**
     * URL form for a vector host: bracketed for IPv6 text (both gates
     * refuse bracket-less IPv6 literals by grammar), bare for IPv4.
     *
     * @internal test seam (parity pins in both client test files).
     */
    public static function vectorUrl(string $host): string
    {
        return str_contains($host, ':')
            ? 'http://[' . $host . ']/'
            : 'http://' . $host . '/';
    }

    /** Pure static venue — never instantiated. */
    private function __construct()
    {
    }

    /**
     * Classify an inet_pton wire form against the refused address space.
     *
     * @param string $bytes 4-byte AF_INET or 16-byte AF_INET6 wire form
     *                      (the only shapes inet_pton produces).
     *
     * @return null|string Null when the address is admitted under this
     *                     policy, or the sentence naming the refused
     *                     space. Embedded-IPv4 classes report as
     *                     '<class> wrapping <inner space>'.
     */
    public static function refusedReason(string $bytes, bool $allowPrivate = false): ?string
    {
        return strlen($bytes) === 4
            ? self::refusedIPv4Reason($bytes, $allowPrivate)
            : self::refusedIPv6Reason($bytes, $allowPrivate);
    }

    /** @param string $bytes 4-byte inet_pton AF_INET wire form */
    private static function refusedIPv4Reason(string $bytes, bool $allowPrivate): ?string
    {
        $a0 = ord($bytes[0]);
        $a1 = ord($bytes[1]);
        if ($a0 === 0) {
            return '0.0.0.0/8 (this-network/unspecified)';
        }
        if ($a0 === 127) {
            return $allowPrivate ? null : 'loopback 127.0.0.0/8';
        }
        if ($a0 === 10 || ($a0 === 172 && $a1 >= 16 && $a1 <= 31) || ($a0 === 192 && $a1 === 168)) {
            return $allowPrivate ? null : 'RFC 1918 private';
        }
        if ($a0 === 100 && $a1 >= 64 && $a1 <= 127) {
            return $allowPrivate ? null : 'CGNAT 100.64.0.0/10';
        }
        if ($a0 === 169 && $a1 === 254) {
            return $allowPrivate ? null : 'link-local 169.254.0.0/16';
        }
        if ($a0 === 192 && $a1 === 0 && ord($bytes[2]) === 0) {
            return 'IETF protocol assignments 192.0.0.0/24';
        }
        if ($a0 === 198 && ($a1 === 18 || $a1 === 19)) {
            return 'benchmarking 198.18.0.0/15';
        }
        if ($a0 >= 224) {
            return 'multicast/reserved 224.0.0.0/4';
        }
        return null;
    }

    /** @param string $bytes 16-byte inet_pton AF_INET6 wire form */
    private static function refusedIPv6Reason(string $bytes, bool $allowPrivate): ?string
    {
        if ($bytes === inet_pton('::1')) {
            return $allowPrivate ? null : 'IPv6 loopback ::1';
        }
        $b0 = ord($bytes[0]);
        if ($b0 === 0xFF) {
            return 'IPv6 multicast ff00::/8';
        }
        if (($b0 & 0xFE) === 0xFC) {
            return $allowPrivate ? null : 'unique-local fc00::/7';
        }
        if ($b0 === 0xFE && (ord($bytes[1]) & 0xC0) === 0x80) {
            return $allowPrivate ? null : 'link-local fe80::/10';
        }
        if (substr($bytes, 0, 10) === str_repeat("\x00", 10)) {
            $b10 = ord($bytes[10]);
            $b11 = ord($bytes[11]);
            if ($b10 === 0x00 && $b11 === 0x00) {
                // Deprecated IPv4-compatible ::/96 (::, ::1 both land
                // in the embedded forms handled around this branch).
                $why = self::refusedIPv4Reason(substr($bytes, 12, 4), $allowPrivate);
                return $why === null ? null : 'IPv4-compatible ::/96 wrapping ' . $why;
            }
            if ($b10 === 0xFF && $b11 === 0xFF) {
                // IPv4-mapped ::ffff:0:0/96 — classify the embedded v4.
                $why = self::refusedIPv4Reason(substr($bytes, 12, 4), $allowPrivate);
                return $why === null ? null : 'IPv4-mapped ::ffff:0:0/96 wrapping ' . $why;
            }
        }
        // 64:ff9b::/96 on the wire is 00 64 ff 9b followed by eight
        // zero bytes (hextets are 16 bits — "64" means 0x0064).
        if (substr($bytes, 0, 4) === "\x00\x64\xff\x9b" && substr($bytes, 4, 8) === str_repeat("\x00", 8)) {
            // NAT64 well-known prefix (RFC 6052): 64:ff9b::7f00:1 is
            // 127.0.0.1 wearing IPv6 bytes — the php-dup-finder-once-083
            // bypass of the pre-existing gate. The embedded v4 decides.
            $why = self::refusedIPv4Reason(substr($bytes, 12, 4), $allowPrivate);
            return $why === null ? null : 'NAT64 64:ff9b::/96 wrapping ' . $why;
        }
        // 6to4 (RFC 3056): 2002::/16 carries the edge router's IPv4 in
        // bytes 2-5 — 2002:7f00:1:: is 127.0.0.1 wearing a 6to4 prefix,
        // once-193's unshielded class-cousin of once-083.
        if ($b0 === 0x20 && ord($bytes[1]) === 0x02) {
            $why = self::refusedIPv4Reason(substr($bytes, 2, 4), $allowPrivate);
            return $why === null ? null : '6to4 2002::/16 wrapping ' . $why;
        }
        // Teredo (RFC 4380): 2001:0000::/32 — bytes 2-3 must be exactly
        // zero so the documentation prefix 2001:db8::/32 (bytes 2-3 =
        // 0x0db8) is NOT swept in. The relay-server IPv4 rides plaintext
        // in bytes 4-7; the client IPv4 rides bitwise-complemented in
        // bytes 12-15 (§2.2) and is recovered with ~, not with a hextet
        // read. Traffic lands at EITHER endpoint, so either refused
        // embed refuses the address.
        if ($b0 === 0x20 && ord($bytes[1]) === 0x01
            && ord($bytes[2]) === 0x00 && ord($bytes[3]) === 0x00
        ) {
            /** @var array<string, string> $legs */
            $legs = [
                'server' => substr($bytes, 4, 4),
                'client' => ~substr($bytes, 12, 4),
            ];
            foreach ($legs as $leg => $embedded) {
                $why = self::refusedIPv4Reason($embedded, $allowPrivate);
                if ($why !== null) {
                    return 'Teredo 2001:0000::/32 ' . $leg . ' wrapping ' . $why;
                }
            }
            return null;
        }
        return null;
    }
}
