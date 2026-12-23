<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Util;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar;
use PHPUnit\Framework\TestCase;
use Phpdup\Cli\Config;
use Phpdup\Extraction\BlockExtractor;
use Phpdup\Fingerprint\FingerprintIdMode;
use Phpdup\Fingerprint\SubtreeHasher;
use Phpdup\Normalization\Normalizer;
use Phpdup\Parsing\AstParser;
use Phpdup\Pipeline\PipelineState;
use Phpdup\Pipeline\Stages\PreprocessStage;
use Phpdup\Pipeline\Stages\ScanningStage;
use Phpdup\Util\AstSerializer;
use Phpdup\Util\Delimiters;
use Phpdup\Util\PathCanonical;
use Symfony\Component\Console\Output\NullOutput;

/**
 * Tests for AstSerializer node-count invariants.
 *
 * Verifies:
 * - subtreeSize(node) = 1 + sum(children subtreeSize) for all nodes
 * - nodeCount() is idempotent (same result on repeated calls)
 */
final class AstSerializerTest extends TestCase
{
    private static AstParser $parser;

    public static function setUpBeforeClass(): void
    {
        self::$parser = new AstParser();
    }

    /**
     * Recursively computes the expected subtree size of a node using the
     * bottom-up definition: size = 1 + sum(child sizes).
     */
    private static function expectedSubtreeSize(Node $node): int
    {
        $size = 1;
        foreach ($node->getSubNodeNames() as $sub) {
            $val = $node->$sub;
            if ($val instanceof Node) {
                $size += self::expectedSubtreeSize($val);
            } elseif (is_array($val)) {
                foreach ($val as $v) {
                    if ($v instanceof Node) {
                        $size += self::expectedSubtreeSize($v);
                    }
                }
            }
        }
        return $size;
    }

    /**
     * Collects all nodes in the tree (pre-order) so we can verify the
     * invariant for every node individually.
     *
     * @return list<Node>
     */
    private static function collectAllNodes(Node $node): array
    {
        $nodes = [$node];
        foreach ($node->getSubNodeNames() as $sub) {
            $val = $node->$sub;
            if ($val instanceof Node) {
                foreach (self::collectAllNodes($val) as $n) {
                    $nodes[] = $n;
                }
            } elseif (is_array($val)) {
                foreach ($val as $v) {
                    if ($v instanceof Node) {
                        foreach (self::collectAllNodes($v) as $n) {
                            $nodes[] = $n;
                        }
                    }
                }
            }
        }
        return $nodes;
    }

    public function testFloatLiteralsSerializeAsCanonicalIeeeBytes(): void
    {
        // phpver-fix: float literals used to ride the ini- and version-
        // dependent decimal cast ('f:1.5', and 'f:1' vs 'f:1.0' style
        // drift), moving every structuralHash that covered a float. The
        // token is now the big-endian IEEE-754 hex — permanently pinned
        // so any future re-decimalization fails loudly.
        $stmts = self::$parser->parseCode('<?php function f() { return 1.5; }');
        $this->assertNotNull($stmts);
        $floatTokens = array_values(array_filter(
            AstSerializer::tokens($stmts[0]),
            static fn(string $t): bool => str_contains($t, 'f:F'),
        ));
        $this->assertSame(['Scalar_Float_|f:F3FF8000000000000'], $floatTokens);

        // Whole-valued floats lose their decimal entirely: 1.0 is byte 3FF0…
        $whole = self::$parser->parseCode('<?php function g() { return 1.0; }');
        $this->assertNotNull($whole);
        $this->assertSame(
            ['Scalar_Float_|f:F3FF0000000000000'],
            array_values(array_filter(
                AstSerializer::tokens($whole[0]),
                static fn(string $t): bool => str_contains($t, 'f:F'),
            )),
        );
    }

    public function testNodeCountInvariant(): void
    {
        // Parse a small but non-trivial PHP snippet containing:
        // - a function definition with a return statement
        // - an assignment expression
        $code = '<?php function foo() { return 42; } $x = "hello";';
        $stmts = self::$parser->parseCode($code);
        $root = $stmts[0];

        $allNodes = self::collectAllNodes($root);

        // For each node, verify: AstSerializer::nodeCount(node) == expectedSubtreeSize(node)
        foreach ($allNodes as $node) {
            $actualCount = AstSerializer::nodeCount($node);
            $expectedCount = self::expectedSubtreeSize($node);
            $this->assertSame(
                $expectedCount,
                $actualCount,
                sprintf(
                    'NodeCount invariant violated for %s: expected %d, got %d',
                    $node::class,
                    $expectedCount,
                    $actualCount
                )
            );
        }
    }

    public function testNodeCountConsistency(): void
    {
        // Parse a function with multiple statements
        $code = '<?php function bar() { $x = 1; return $x + 2; }';
        $stmts = self::$parser->parseCode($code);
        $root = $stmts[0];

        // Call nodeCount 5 times and verify stable result
        $counts = [];
        for ($i = 0; $i < 5; $i++) {
            $counts[] = AstSerializer::nodeCount($root);
        }

        $uniqueCounts = array_unique($counts);
        $this->assertCount(1, $uniqueCounts, sprintf(
            'nodeCount() returned inconsistent results: %s',
            implode(', ', array_map('strval', $counts))
        ));
    }

    public function testNodeCountSurvivesPathologicalNestingDepth(): void
    {
        // engine-004: nodeCount() used to recurse per descendant node, so a
        // legal-but-pathological nesting depth (the parser itself survives
        // it) blew the worker stack mid-count. The iterative count must
        // return the exact total without coming near the call-stack limit.
        $levels = 2000;
        $current = new Scalar\Int_(1);
        $built = 1;
        for ($i = 0; $i < $levels; ++$i) {
            $current = new Expr\Array_([new Expr\ArrayItem($current)]);
            $built += 2; // Array_ + ArrayItem
        }
        $root = new Node\Stmt\Expression($current);

        self::assertSame($built + 1, AstSerializer::nodeCount($root));
    }

    // ------------------------------------------------------------------
    // engine-S34a — prefix-free stream (php-dup-finder-engine-037)
    // ------------------------------------------------------------------

    /** @return list<string> */
    private function streamOf(string $code, string $mode = 'strict'): array
    {
        $stmts = self::$parser->parseCode($code);
        self::assertNotNull($stmts, 'fixture code must parse');
        $blocks = (new BlockExtractor(minSize: 1))->extract('t.php', $stmts);
        self::assertNotEmpty($blocks, 'fixture must yield a block');
        (new Normalizer($mode))->normalize($blocks[0]);
        return AstSerializer::tokens($blocks[0]->canonical);
    }

    private function hashOf(string $code, string $mode = 'strict'): string
    {
        $stmts = self::$parser->parseCode($code);
        self::assertNotNull($stmts, 'fixture code must parse');
        $blocks = (new BlockExtractor(minSize: 1))->extract('t.php', $stmts);
        self::assertNotEmpty($blocks, 'fixture must yield a block');
        (new Normalizer($mode))->normalize($blocks[0]);
        return (new SubtreeHasher())->hash($blocks[0]->canonical);
    }

    /**
     * Independent left-to-right decoder for the framed stream grammar —
     * the oracle the uniqueness properties are fenced against. A
     * FRAME_MARK byte may only open a `MARK len ':' body` frame (safe
     * values never contain it), so a reader skews zero knowledge of the
     * node grammar: read bytes, on MARK take the decimal length and skip
     * that many body bytes verbatim, on $sep flush the current token.
     *
     * @return list<string>
     */
    private static function decodeStream(string $stream, string $sep): array
    {
        $tokens = [];
        $current = '';
        $i = 0;
        $n = strlen($stream);
        while ($i < $n) {
            $byte = $stream[$i];
            if ($byte === AstSerializer::FRAME_MARK) {
                $colon = strpos($stream, ':', $i + 1);
                self::assertNotFalse($colon, 'frame marker without a length colon');
                $len = (int) substr($stream, $i + 1, $colon - $i - 1);
                $bodyEnd = $colon + 1 + $len;
                self::assertLessThanOrEqual(strlen($stream), $bodyEnd, 'frame body overruns the stream');
                $current .= substr($stream, $i, $bodyEnd - $i);
                $i = $bodyEnd;
                continue;
            }
            if ($byte === $sep) {
                $tokens[] = $current;
                $current = '';
                ++$i;
                continue;
            }
            $current .= $byte;
            ++$i;
        }
        $tokens[] = $current;
        return $tokens;
    }

    public function testCleanScalarsRideTheStreamByteIdentical(): void
    {
        // The no-move law of the framing leg: a value free of the framing
        // bytes ({FRAME_MARK}, TOKEN_JOIN, NGRAM_SEP — plus ';' inside L:
        // segments) passes through unframed, so every honest corpus keeps
        // its pre-framing stream bytes. The absolute digest below is the
        // structural hash captured from the pre-framing build (engine-S34a
        // baseline probe on the pristine extract); drifting it here means
        // the framing changed byte identity of clean code — a cache/golden
        // mass-migration this half must never cause.
        $tokens = $this->streamOf('<?php function c() { $s = "notify@x.org"; $n = send($s, 7); return $n > 0 ? "ok" : $s; }');
        $this->assertContains('Scalar_String_|s:notify@x.org', $tokens);
        $this->assertContains('Scalar_String_|s:ok', $tokens);
        $this->assertSame('ab38abd589f9919e27634084903d1220', $this->hashOf(
            '<?php function c() { $s = "notify@x.org"; $n = send($s, 7); return $n > 0 ? "ok" : $s; }'
        ));
    }

    public function testControlBytesInScalarsAreLengthFramed(): void
    {
        // engine-037 mechanism pin: a literal carrying the stream joiner
        // is framed `MARK len ':' raw` inside the s: payload…
        $forged = $this->streamOf('<?php function g() { return "a\x1fb"; }');
        $needle = 'Scalar_String_|s:' . AstSerializer::FRAME_MARK . '3:a' . Delimiters::TOKEN_JOIN . 'b';
        $this->assertContains($needle, $forged);

        // …and so is a literal carrying the n-gram separator or the mark
        // itself (the mark forces framing precisely so a frame can never
        // be confused with raw text).
        $gramForged = $this->streamOf('<?php function g() { return "a\x1eb"; }');
        $this->assertContains('Scalar_String_|s:' . AstSerializer::FRAME_MARK . '3:a' . Delimiters::NGRAM_SEP . 'b', $gramForged);

        $mark = $this->streamOf('<?php function g() { return "a' . AstSerializer::FRAME_MARK . 'b"; }');
        $this->assertContains('Scalar_String_|s:' . AstSerializer::FRAME_MARK . '3:a' . AstSerializer::FRAME_MARK . 'b', $mark);

        // The framed stream still decodes to exactly its token list.
        $decoded = self::decodeStream(implode(Delimiters::TOKEN_JOIN, $forged), Delimiters::TOKEN_JOIN);
        $this->assertSame($forged, $decoded);
    }

    public function testInterpolatedSegmentsTerminateUnambiguously(): void
    {
        // ';' terminates an L: segment, so a part whose text contains ';'
        // must be framed; a ';' free part rides byte-identical.
        $withSemi = $this->streamOf('<?php function i() { return "a;X{$v}"; }');
        $framed = 'is:L:' . AstSerializer::FRAME_MARK . '3:a;X;X;';
        $this->assertContains('Scalar_InterpolatedString|' . $framed, $withSemi);
        $this->assertSame(
            $withSemi,
            self::decodeStream(implode(Delimiters::TOKEN_JOIN, $withSemi), Delimiters::TOKEN_JOIN)
        );

        $plain = $this->streamOf('<?php function j() { return "pre{$v}"; }');
        $this->assertContains('Scalar_InterpolatedString|is:L:pre;X;', $plain);
    }

    public function testAppendedStringAttributesAreFramed(): void
    {
        // walk() appends raw scalar sub-node attributes after '#'; the
        // InlineHTML value is free text and takes the same frame.
        $tokens = AstSerializer::tokens(new Node\Stmt\InlineHTML("a\x1Fb"));
        $this->assertSame(
            ['Stmt_InlineHTML#' . AstSerializer::FRAME_MARK . '3:a' . Delimiters::TOKEN_JOIN . 'b'],
            $tokens
        );
    }

    public function testPd07CollisionPairNowHashesDifferently(): void
    {
        // PDDETECT-07: a one-argument call whose literal splices the
        // forged tokens `)`, `Arg#false#false(` and `Scalar_String_|s:b`
        // joined to byte-identical streams with a real two-argument call
        // (baseline probe at HEAD: both hash 71302f1d9c36d43cc5267b921b3bf4df).
        $twoArg = '<?php function q() { e("a", "b"); return 1; }';
        $forged = '<?php function q() { e("a\x1f)\x1fArg#false#false(\x1fScalar_String_|s:b"); return 1; }';

        // The forged literal's bytes frame ⇒ the streams part company.
        $this->assertNotSame($this->hashOf($twoArg), $this->hashOf($forged));

        // The clean side is byte-frozen (unframed): its digest is the one
        // the pre-framing build produced for it, too.
        $this->assertSame('71302f1d9c36d43cc5267b921b3bf4df', $this->hashOf($twoArg));

        // And the forgery attempt is visible in the stream: the spliced
        // bytes survive inside a length frame, never as token structure.
        $forgedTokens = $this->streamOf($forged);
        $joined = implode(Delimiters::TOKEN_JOIN, $forgedTokens);
        $this->assertSame($forgedTokens, self::decodeStream($joined, Delimiters::TOKEN_JOIN));
    }

    public function testFuzz04CollisionPairNowHashesDifferently(): void
    {
        // ENGINE-FUZZ-04: the two-argument variant over an Int token —
        // f("a", 1) vs f(<forge of ")" + "Arg#false#false(" + "Scalar_Int_|i:1">).
        // Baseline probe at HEAD: identical names ⇒ both hash
        // fb3d807498ada2cfc99bb2fbc753e27a.
        $real = '<?php function w() { f("a", 1); }';
        $forge = '<?php function w() { f("a\x1F)\x1FArg#false#false(\x1FScalar_Int_|i:1"); }';

        $this->assertNotSame($this->hashOf($real), $this->hashOf($forge));
        $this->assertSame('fb3d807498ada2cfc99bb2fbc753e27a', $this->hashOf($real));
    }

    public function testDistinctTokenListsJoinToDistinctStreams(): void
    {
        // The prefix-free property, fenced over the serializer's image:
        // build a corpus of function blocks whose literals, interpolated
        // parts, variable names and identifiers are drawn from an
        // adversarial alphabet (stream joiners, frame mark, '|', '#',
        // ':', ';', digits+colon strings that imitate a frame header,
        // and UTF-8 edge sequences). Two distinct token lists must never
        // join to the same stream at either the TOKEN_JOIN or the
        // NGRAM_SEP layer, and every stream must decode back to exactly
        // its token list.
        $alphabet = [
            'a', 'ok', '', 'notify@x.org', '__V1', '__CALL_send',
            'a' . "\x1E" . 'b', 'a' . "\x1F" . 'b', 'a' . AstSerializer::FRAME_MARK . 'b',
            'x)y', 'Arg#false#false(', '|s:b', 'a;b', 'a:L:x', ';L:x', 'L:a;X;',
            "\x1E", "\x1F", AstSerializer::FRAME_MARK, '|', '#', ':', ';', '3:ab',
            '5:' . "\x1E" . 'x', '2:' . "\x1F", '€', 'é', "\xC3\x28", "\xF0\x9F\x98\x80x",
            'a' . "\x1D" . '3:a', '0:', 'x' . "\x1F" . ')',
        ];
        mt_srand(20261122); // deterministic corpus
        $quoteChars = "\0..\x1F\x7F" . chr(92) . chr(34) . chr(39) . chr(36) . chr(123) . chr(125);
        $interpChars = $quoteChars; // same set: '$' '{' '}' must not leak either

        /** @var list<array{name:string,tokens:list<string>}> $corpus */
        $corpus = [];
        for ($i = 0; $i < 260; $i++) {
            $s1 = $alphabet[mt_rand(0, count($alphabet) - 1)];
            $s2 = $alphabet[mt_rand(0, count($alphabet) - 1)];
            $kind = mt_rand(0, 3);
            if ($kind === 0) {
                $code = sprintf(
                    '<?php function %s() { return "%s"; }',
                    'f' . $i . ($s1 === '' ? '' : '_'),
                    addcslashes($s1, $quoteChars) // keep it a single literal
                );
            } elseif ($kind === 1) {
                $code = sprintf(
                    '<?php function %s() { return "%s{$v}%s"; }',
                    'f' . $i,
                    addcslashes($s1, $interpChars),
                    addcslashes($s2, $interpChars)
                );
            } elseif ($kind === 2) {
                // Non-UTF-8-safe names cannot be parsed, so drive the
                // name/id channels synthetically instead.
                $call = new Expr\FuncCall(new Node\Name(preg_replace('/[^\x20-\x7E]/', '', $s1) ?: 'fz'));
                $stmt = new Node\Stmt\Expression(new Expr\Assign(
                    new Expr\Variable(preg_replace('/[^\x20-\x7E]/', '', $s2) ?: 'vz'),
                    new Scalar\String_($s1)
                ));
                $corpus[] = ['name' => "syn$i", 'tokens' => AstSerializer::tokens(new Node\Stmt\Expression($call))];
                $corpus[] = ['name' => "synv$i", 'tokens' => AstSerializer::tokens($stmt)];
                continue;
            } else {
                $code = sprintf(
                    '<?php function %s() { $h = "%s"; $k = "%s"; return $h . $k; }',
                    'f' . $i,
                    addcslashes($s1, "\0..\x1F\x7F\\\"'"),
                    addcslashes($s2, "\0..\x1F\x7F\\\"'")
                );
            }
            $stmts = self::$parser->parseCode($code);
            if ($stmts === null) {
                continue; // escape-sequence round trip not re-parseable — corpus keeps going
            }
            $blocks = (new BlockExtractor(minSize: 1))->extract('t.php', $stmts);
            if ($blocks === []) {
                continue;
            }
            (new Normalizer('strict'))->normalize($blocks[0]);
            $corpus[] = ['name' => "b$i", 'tokens' => AstSerializer::tokens($blocks[0]->canonical)];
        }
        $this->assertGreaterThan(180, count($corpus), 'property corpus must stay substantial');

        // Injectivity: group by joined stream; every group must hold one
        // and the same token list.
        /** @var array<string,list<string>> $byStream */
        $byStream = [];
        /** @var array<string,list<string>> $byGram */
        $byGram = [];
        foreach ($corpus as $entry) {
            $joined = implode(Delimiters::TOKEN_JOIN, $entry['tokens']);
            $digest = hash('xxh128', $joined);
            if (isset($byStream[$digest])) {
                $this->assertSame(
                    $byStream[$digest],
                    $entry['tokens'],
                    "distinct token lists joined to one TOKEN_JOIN stream (corpus member {$entry['name']})"
                );
            } else {
                $byStream[$digest] = $entry['tokens'];
            }

            $gramJoined = implode(Delimiters::NGRAM_SEP, $entry['tokens']);
            $gramDigest = hash('xxh128', $gramJoined);
            if (isset($byGram[$gramDigest])) {
                $this->assertSame(
                    $byGram[$gramDigest],
                    $entry['tokens'],
                    "distinct token lists joined to one NGRAM_SEP stream (corpus member {$entry['name']})"
                );
            } else {
                $byGram[$gramDigest] = $entry['tokens'];
            }

            // Unique decodability at both join layers.
            $this->assertSame(
                $entry['tokens'],
                self::decodeStream($joined, Delimiters::TOKEN_JOIN),
                "TOKEN_JOIN stream failed to decode back to its token list ({$entry['name']})"
            );
            $this->assertSame(
                $entry['tokens'],
                self::decodeStream($gramJoined, Delimiters::NGRAM_SEP),
                "NGRAM_SEP stream failed to decode back to its token list ({$entry['name']})"
            );
        }
    }

    /**
     * Replicates AntiUnifier::stmtHash (src/Refactor/AntiUnifier.php:523)
     * exactly — same token list, same HASH_JOIN joiner — so the NUL-joiner
     * collision is pinned at the statement-alignment channel itself while
     * the refactor stage stays byte-untouched in this fix round (its own
     * suite can't reach a private method; the probe keeps venue inside the
     * locked serializer test, disclosed in the fix report).
     */
    private function stmtHashOf(string $code): string
    {
        $stmts = self::$parser->parseCode($code);
        self::assertNotNull($stmts, 'fixture code must parse');
        return sha1(implode(Delimiters::HASH_JOIN, AstSerializer::tokens($stmts[0])));
    }

    public function testNullJoinerCollisionPairNowHashesDifferently(): void
    {
        // engine-S34a fix r1 F-1: the PD-07 construction with the joiner
        // swapped from \x1F to HASH_JOIN's "\0". At a674d90 the NUL bytes
        // inside the forged literal were unframed (NUL was not a danger
        // byte), so the two statements spliced to one \0-joined stream and
        // shared stmtHash 2cd8294e075e91882556a2f878d25672af284daa. With
        // "\x00" in FRAME_DANGER the value rides a length frame and the
        // joiner becomes injective at this layer too.
        $real = '<?php function z() { e("a", "b"); }';
        $forge = '<?php function z() { e("a\x00)\x00Arg#false#false(\x00Scalar_String_|s:b"); }';

        $this->assertNotSame($this->stmtHashOf($real), $this->stmtHashOf($forge));

        // Post-fix published identities (re-captured on the fix tip; old
        // value was the single collision digest quoted above on BOTH
        // sides). The clean side keeps its pre-framing hash: a NUL-free
        // value's framing decision does not change.
        $this->assertSame('2cd8294e075e91882556a2f878d25672af284daa', $this->stmtHashOf($real));

        // The forged literal is now visibly framed — the NUL bytes survive
        // inside `MARK len ':' raw`, never as token structure — and the
        // \0-joined stream decodes back to exactly its token list.
        $value = "a\x00)\x00Arg#false#false(\x00Scalar_String_|s:b";
        $forgeStmts = self::$parser->parseCode($forge);
        self::assertNotNull($forgeStmts);
        $forgeTokens = AstSerializer::tokens($forgeStmts[0]);
        $this->assertContains(
            'Scalar_String_|s:' . AstSerializer::FRAME_MARK . strlen($value) . ':' . $value,
            $forgeTokens,
            'a NUL-bearing literal must ride a length frame, not bare bytes'
        );
        $joined = implode(Delimiters::HASH_JOIN, $forgeTokens);
        $this->assertSame($forgeTokens, self::decodeStream($joined, Delimiters::HASH_JOIN));
    }

    public function testDangerByteSetIsTheClosedFramingNulRoster(): void
    {
        // engine-S34b final-state pin: FRAME_DANGER is closed at exactly
        // the four stream bytes — the NUL statement-alignment joiner
        // (fix1 e18d52e) on top of the framing mark and the two stream
        // joiners (a674d90). Widening or narrowing this set changes
        // which values frame, i.e. it is a new stream generation: the
        // edit must arrive as a roster bump + golden disclosure, and
        // this assertion is the tripwire that forces that conversation.
        $danger = (string) (new \ReflectionClassConstant(AstSerializer::class, 'FRAME_DANGER'))->getValue();
        $this->assertSame("\x00\x1D\x1E\x1F", $danger);
        foreach ([AstSerializer::FRAME_MARK, Delimiters::TOKEN_JOIN, Delimiters::NGRAM_SEP, Delimiters::HASH_JOIN] as $byte) {
            $this->assertStringContainsString($byte, $danger, 'a stream joiner escaped the danger set');
        }
    }

    public function testRosterEraWordTracksTheStreamContract(): void
    {
        // The serializer's framing and the cache identity are one con-
        // tract: the roster token must name the era this stream is in.
        // 'framing' entered with the length-frame; 'nul' entered when
        // \x00 joined the danger set. A danger-byte change that leaves
        // the era words stale (or vice versa) fails here on the very
        // diff that caused it.
        $danger = (string) (new \ReflectionClassConstant(AstSerializer::class, 'FRAME_DANGER'))->getValue();
        $token  = FingerprintIdMode::CACHE_IDENTITY;
        $this->assertStringContainsString('framing', $token);
        if (str_contains($danger, "\x00")) {
            $this->assertStringContainsString('-nul', $token, 'NUL danger without a nul era word — stale roster');
        }
        $this->assertSame(
            FingerprintIdMode::rootTokenBytes(),
            (string) file_get_contents(dirname(__DIR__, 3) . '/' . FingerprintIdMode::ROOT_TOKEN_FILE),
            'root roster file diverged from the cache identity'
        );
    }

    // ------------------------------------------------- engine-018 one-pass walk

    /**
     * eng-16 (engine-018) byte-equivalence fence. walk() used to churn
     * getSubNodeNames() twice per composite node — once inline for the
     * children, once through propTag() for the appended scalars. The fix
     * shares one collectSubNodes() pass; these pins are the streams the
     * PRE-fix double pass recorded (captured on origin/master before the
     * refactor), so any interleaving slip in the merged loop — tag order,
     * child order, the empty-children bare-tag arm, or a Delimiters
     * joiner spelling — fails here on the exact diff that caused it.
     * The fixtures cover every arm the merged loop dispatches on: a
     * scalar-then-Node name roster (Arg/Param: null, bool, int slots
     * between Node children), an all-Node composite with an empty tag
     * and an optional slot (If_/ElseIf_/Else), the bare no-children arm
     * (Return_ with a null expr), and the array-of-Node slot (FuncCall
     * args, foreach body, attrGroups/uses).
     *
     * @return array<string,array{code:string,tokens:list<string>,tags:list<string>}>
     */
    private static function recordedStreamFixtures(): array
    {
        return [
            'if_chain' => [
                'code' => '<?php function a() { if ($x > 0) { f($x); } elseif ($x < 0) { g(); } else { return; } }',
                'tokens' => [
                    'Stmt_Function_#false(',
                    'Identifier|id:a',
                    'Stmt_If_(',
                    'Expr_BinaryOp_Greater(',
                    'Expr_Variable|v:x',
                    'Scalar_Int_|i:0',
                    ')',
                    'Stmt_Expression(',
                    'Expr_FuncCall(',
                    'Name|n:f',
                    'Arg#false#false(',
                    'Expr_Variable|v:x',
                    ')',
                    ')',
                    ')',
                    'Stmt_ElseIf_(',
                    'Expr_BinaryOp_Smaller(',
                    'Expr_Variable|v:x',
                    'Scalar_Int_|i:0',
                    ')',
                    'Stmt_Expression(',
                    'Expr_FuncCall(',
                    'Name|n:g',
                    ')',
                    ')',
                    ')',
                    'Stmt_Else_(',
                    'Stmt_Return_',
                    ')',
                    ')',
                    ')',
                ],
                'tags' => [
                    'Stmt_Function_|#false',
                    'Stmt_If_|',
                    'Expr_BinaryOp_Greater|',
                    'Expr_FuncCall|',
                    'Arg|#false#false',
                    'Stmt_ElseIf_|',
                    'Expr_BinaryOp_Smaller|',
                    'Expr_FuncCall|',
                ],
            ],
            'args_refs' => [
                'code' => '<?php function b() { h(1, $y, ...$rest); }',
                'tokens' => [
                    'Stmt_Function_#false(',
                    'Identifier|id:b',
                    'Stmt_Expression(',
                    'Expr_FuncCall(',
                    'Name|n:h',
                    'Arg#false#false(',
                    'Scalar_Int_|i:1',
                    ')',
                    'Arg#false#false(',
                    'Expr_Variable|v:y',
                    ')',
                    'Arg#false#true(',
                    'Expr_Variable|v:rest',
                    ')',
                    ')',
                    ')',
                    ')',
                ],
                'tags' => [
                    'Stmt_Function_|#false',
                    'Expr_FuncCall|',
                    'Arg|#false#false',
                    'Arg|#false#false',
                    'Arg|#false#true',
                ],
            ],
            'params' => [
                'code' => '<?php function c(int $m, ?string $n = "z", ...$o): bool { return true; }',
                'tokens' => [
                    'Stmt_Function_#false(',
                    'Identifier|id:c',
                    'Param#0#false#false(',
                    'Identifier|id:int',
                    'Expr_Variable|v:m',
                    ')',
                    'Param#0#false#false(',
                    'NullableType(',
                    'Identifier|id:string',
                    ')',
                    'Expr_Variable|v:n',
                    'Scalar_String_|s:z',
                    ')',
                    'Param#0#false#true(',
                    'Expr_Variable|v:o',
                    ')',
                    'Identifier|id:bool',
                    'Stmt_Return_(',
                    'Expr_ConstFetch(',
                    'Name|n:true',
                    ')',
                    ')',
                    ')',
                ],
                'tags' => [
                    'Stmt_Function_|#false',
                    'Param|#0#false#false',
                    'Param|#0#false#false',
                    'Param|#0#false#true',
                ],
            ],
            'foreach_assign' => [
                'code' => '<?php function d() { foreach ([1, 2] as $k => $v) { $s .= $v; } }',
                'tokens' => [
                    'Stmt_Function_#false(',
                    'Identifier|id:d',
                    'Stmt_Foreach_#false(',
                    'Expr_Array_(',
                    'ArrayItem#false#false(',
                    'Scalar_Int_|i:1',
                    ')',
                    'ArrayItem#false#false(',
                    'Scalar_Int_|i:2',
                    ')',
                    ')',
                    'Expr_Variable|v:k',
                    'Expr_Variable|v:v',
                    'Stmt_Expression(',
                    'Expr_AssignOp_Concat(',
                    'Expr_Variable|v:s',
                    'Expr_Variable|v:v',
                    ')',
                    ')',
                    ')',
                    ')',
                ],
                'tags' => [
                    'Stmt_Function_|#false',
                    'Stmt_Foreach_|#false',
                    'ArrayItem|#false#false',
                    'ArrayItem|#false#false',
                    'Expr_AssignOp_Concat|',
                ],
            ],
            'closure' => [
                'code' => '<?php function e() { $fn = function (string $p) use ($q, &$r): int { return strlen($p) + $q; }; }',
                'tokens' => [
                    'Stmt_Function_#false(',
                    'Identifier|id:e',
                    'Stmt_Expression(',
                    'Expr_Assign(',
                    'Expr_Variable|v:fn',
                    'Expr_Closure#false#false(',
                    'Param#0#false#false(',
                    'Identifier|id:string',
                    'Expr_Variable|v:p',
                    ')',
                    'ClosureUse#false(',
                    'Expr_Variable|v:q',
                    ')',
                    'ClosureUse#true(',
                    'Expr_Variable|v:r',
                    ')',
                    'Identifier|id:int',
                    'Stmt_Return_(',
                    'Expr_BinaryOp_Plus(',
                    'Expr_FuncCall(',
                    'Name|n:strlen',
                    'Arg#false#false(',
                    'Expr_Variable|v:p',
                    ')',
                    ')',
                    'Expr_Variable|v:q',
                    ')',
                    ')',
                    ')',
                    ')',
                    ')',
                    ')',
                ],
                'tags' => [
                    'Stmt_Function_|#false',
                    'Expr_Assign|',
                    'Expr_Closure|#false#false',
                    'Param|#0#false#false',
                    'ClosureUse|#false',
                    'ClosureUse|#true',
                    'Expr_BinaryOp_Plus|',
                    'Expr_FuncCall|',
                    'Arg|#false#false',
                ],
            ],
        ];
    }

    /**
     * walk() leg provider: the keys match the test's parameter names
     * exactly (a leftover key would ride in positionally and swap the
     * expectations).
     *
     * @return array<string,array{code:string,tokens:list<string>}>
     */
    public static function recordedTokenStreams(): array
    {
        return array_map(
            static fn(array $f): array => ['code' => $f['code'], 'tokens' => $f['tokens']],
            self::recordedStreamFixtures()
        );
    }

    /**
     * propTag() leg provider, keyed to its own parameter names.
     *
     * @return array<string,array{code:string,tags:list<string>}>
     */
    public static function recordedTagStreams(): array
    {
        return array_map(
            static fn(array $f): array => ['code' => $f['code'], 'tags' => $f['tags']],
            self::recordedStreamFixtures()
        );
    }

    /**
     * walk() leg: the full pre-order token stream of each recorded
     * fixture must equal the pre-fix capture, token for token.
     *
     * @param list<string> $tokens
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('recordedTokenStreams')]
    public function testWalkEmitsTheRecordedTokenStreams(string $code, array $tokens): void
    {
        $stmts = self::$parser->parseCode($code);
        self::assertNotNull($stmts, 'fixture code must parse');
        self::assertSame(1, count($stmts), 'one recorded top-level statement per fixture');
        self::assertSame($tokens, AstSerializer::tokens($stmts[0]));
    }

    /**
     * propTag() leg: every node with two or more sub-names, visited in
     * pre-order, must carry its recorded fragment — the same collector
     * walk() now shares, so pinning the public entry pins the interleaved
     * emission inside the stream too.
     *
     * @param list<string> $tags
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('recordedTagStreams')]
    public function testPropTagEmitsTheRecordedFragmentsOnEveryMultiSubNameNode(string $code, array $tags): void
    {
        $stmts = self::$parser->parseCode($code);
        self::assertNotNull($stmts, 'fixture code must parse');

        /** @var \Closure(Node): list<string> $preOrder */
        $preOrder = static function (Node $node) use (&$preOrder): array {
            $rows = [];
            $names = $node->getSubNodeNames();
            if (count($names) >= 2) {
                $rows[] = AstSerializer::shortType($node) . '|' . AstSerializer::propTag($node);
            }
            foreach ($names as $sub) {
                $val = $node->$sub;
                if ($val instanceof Node) {
                    $rows = array_merge($rows, $preOrder($val));
                } elseif (is_array($val)) {
                    foreach ($val as $v) {
                        if ($v instanceof Node) {
                            $rows = array_merge($rows, $preOrder($v));
                        }
                    }
                }
            }
            return $rows;
        };
        $expected = [];
        foreach ($stmts as $stmt) {
            $expected = array_merge($expected, $preOrder($stmt));
        }

        self::assertSame($tags, $expected, 'recorded multi-sub-name propTag stream moved');
    }

    // ------------------------------------------------- once-S87 shuffle fence

    /**
     * DET-07's repo-side fence (php-dup-finder-once-109): the same tree
     * reached through duplicate or nested-overlapping scan roots — in
     * either argument order — must produce the identical extraction:
     * same file census, same canonical block ids, and byte-identical
     * normalized token streams (the deterministic-shuffle acceptance
     * property, golden-free). Before once-S87 the duplicate-root form
     * didn't even finish (second twin starved the loader → 'could not
     * relocate' exit 1), and the determinism claim lived only in manual
     * proof prose; this test is the pin that keeps it true.
     */
    public function testDedupedAndNestedRootOrderingsYieldIdenticalNormalizedBytesAndIds(): void
    {
        $root = $this->scratchDir() . '/s87tree';
        self::assertTrue(mkdir($root . '/sub', 0o775, true));
        $twin = static function (string $ns): string {
            return "<?php\n\nnamespace {$ns};\n\nfunction pair_gate(int \$x): int {\n"
                . "    if (\$x > 4) {\n        \$a = 1;\n        \$b = 2;\n    }\n"
                . "    if (\$x > 4) {\n        \$a = 3;\n        \$b = 4;\n    }\n"
                . "    return \$x;\n}\n";
        };
        file_put_contents($root . '/top.php', $twin('S87Top'));
        file_put_contents($root . '/sub/deep.php', $twin('S87Deep'));

        $run = function (array $paths, string $tag) use ($root): array {
            $config = new Config(
                paths: $paths,
                exclude: [],
                minBlockSize: 1,
                cacheDir: $this->scratchDir() . '/cc-' . $tag,
            );
            $state = new PipelineState($config);
            (new ScanningStage())->run($state, new NullOutput());
            (new PreprocessStage(false))->run($state, new NullOutput());
            self::assertNotEmpty($state->blocks, 'the fixture must extract real blocks');
            $rows = [];
            foreach ($state->blocks as $b) {
                self::assertNotSame('', (string) $b->id, 'blocks carry canonical ids after preprocessing');
                $rows[] = $b->id . '|' . md5(json_encode(AstSerializer::tokens($b->canonical)))
                    . '|' . substr((string) $b->file, strlen($root));
            }
            sort($rows);
            return [$rows, $state->totalFiles];
        };

        $plain = $run([$root], 'plain');
        [$dup, $nested, $nestedRev] = [
            $run([$root, $root], 'dup'),
            $run([$root, $root . '/sub'], 'nest'),
            $run([$root . '/sub', $root], 'nestrev'),
        ];

        self::assertSame($plain, $dup, 'a duplicated root collapses to a byte-identical scan');
        self::assertSame($plain, $nested, 'a nested overlapping root keeps the shared file counted once');
        self::assertSame($nested, $nestedRev, 'root argument order cannot move a byte of the extraction');
    }

    /**
     * PathCanonical::diskKey — the collapse key behind that determinism:
     * one disk location, one key (trailing/double separators fold through
     * realpath, a symlink spelling meets its target), while an
     * unresolvable path keeps a deterministic separator-folded literal
     * (the honest fallback: never false, never order-dependent).
     */
    public function testPathCanonicalDiskKeyCollapsesDiskIdentityAndFoldsFallback(): void
    {
        $base = $this->scratchDir() . '/dk';
        self::assertTrue(mkdir($base));
        $real = realpath($base);
        self::assertNotFalse($real);

        self::assertSame($real, PathCanonical::diskKey($base));
        self::assertSame($real, PathCanonical::diskKey($base . '/'));
        self::assertSame($real, PathCanonical::diskKey($base . '//'));

        $link = $base . '-link';
        if (!@symlink($base, $link)) {
            // Filesystem without symlink support: the target-vs-link arm
            // is unavailable here, the remaining arms still pin the key.
            self::markTestSkipped('symlink() unavailable on this filesystem');
        }
        self::assertSame($real, PathCanonical::diskKey($link), 'a symlink spelling meets its target');

        self::assertSame('missing-tree/sub', PathCanonical::diskKey('missing-tree\\sub'));
        self::assertSame('C:/proj/src', PathCanonical::diskKey('C:\\proj\\src'));
        self::assertNotSame(
            PathCanonical::diskKey($base),
            PathCanonical::diskKey($base . '/nowhere'),
            'distinct disk locations never share a key'
        );
    }

    private ?string $s87Scratch = null;

    private function scratchDir(): string
    {
        if ($this->s87Scratch === null) {
            $dir = sys_get_temp_dir() . '/s87-' . bin2hex(random_bytes(6));
            mkdir($dir, 0o775, true);
            $this->s87Scratch = $dir;
        }
        return $this->s87Scratch;
    }

    protected function tearDown(): void
    {
        if ($this->s87Scratch === null || !is_dir($this->s87Scratch)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->s87Scratch, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $entry) {
            $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
        }
        @rmdir($this->s87Scratch);
        $this->s87Scratch = null;
    }
}

