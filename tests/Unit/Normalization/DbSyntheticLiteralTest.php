<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Normalization;

use PHPUnit\Framework\TestCase;
use Phpdup\Extraction\BlockExtractor;
use Phpdup\Fingerprint\SubtreeHasher;
use Phpdup\Normalization\Normalizer;
use Phpdup\Parsing\AstParser;
use Phpdup\Util\AstSerializer;
use Phpdup\Util\IdentifierIds;

/**
 * engine-002 / eng-02: the DB synthetics' table/verb/entity payloads
 * ride NAME tokens (`__DB_T_*` / `__DB_V_*`), never string literals.
 *
 * While those payloads were string-shaped, aggressive mode's literal
 * erasure (`→ __STR`) deleted the exact identity the canonicalisation
 * exists to carry: `User::find()` and `Order::find()` canonicalised to
 * byte-identical token streams and were stamped EXACT clones across
 * unrelated entities. These pins walk the REAL
 * BlockExtractor → Normalizer → SubtreeHasher chain (never a hand-built
 * synthetic) in ALL THREE normalization modes, so every fabricated-
 * EXACT dimension — entity (class-keyed, static, builder-seeded, and
 * the trinity collapse), verb, and column payload — stays name-honest.
 *
 * The no-flags arms prove the lane-boundary claim: an aggressive lane
 * without db-aware/trinity never reaches a synthetic mint at all, so
 * its streams are byte-identical to the pre-002 posture by
 * construction (there is nothing here for the retarget to change).
 */
final class DbSyntheticLiteralTest extends TestCase
{
    private const ALL_MODES = ['strict', 'default', 'aggressive'];

    /**
     * @dataProvider modeProvider
     */
    public function testCrossEntityStaticFindPairIsNotExact(string $mode): void
    {
        $user  = $this->hash('<?php function f($id) { return User::find($id); }', $mode, dbAware: true);
        $order = $this->hash('<?php function f($id) { return Order::find($id); }', $mode, dbAware: true);
        $this->assertNotSame($user, $order,
            "User::find vs Order::find must not fold EXACT in $mode with db-aware");

        $tokens = $this->tokens('<?php function f($id) { return User::find($id); }', $mode, dbAware: true);
        $this->assertContains('Name|n:__DB_T_user', $tokens,
            "the entity payload must ride its name token in $mode");
    }

    /**
     * @dataProvider modeProvider
     */
    public function testCrossEntityDoctrineClassConstPairIsNotExact(string $mode): void
    {
        $user  = $this->hash('<?php function f($em, $id) { return $em->find(User::class, $id); }', $mode, dbAware: true);
        $order = $this->hash('<?php function f($em, $id) { return $em->find(Order::class, $id); }', $mode, dbAware: true);
        $this->assertNotSame($user, $order,
            "Doctrine find(User::class) vs find(Order::class) must not fold EXACT in $mode");
    }

    /**
     * @dataProvider modeProvider
     */
    public function testCrossEntityBuilderSeedPairIsNotExact(string $mode): void
    {
        $users  = $this->hash('<?php function f($x) { return $x->table("users")->where("id", 1)->get(); }', $mode, dbAware: true);
        $orders = $this->hash('<?php function f($x) { return $x->table("orders")->where("id", 1)->get(); }', $mode, dbAware: true);
        $this->assertNotSame($users, $orders,
            "table('users') vs table('orders') builder reads must not fold EXACT in $mode");
    }

    /**
     * @dataProvider modeProvider
     */
    public function testCrossPropertyColumnPayloadPairIsNotExact(string $mode): void
    {
        // Same entity, same verb, different mutated payload — the
        // column set is the only discriminator (it already rode a name
        // token via engine-003 half B; pinned across the whole matrix
        // so the new name family cannot regress it).
        $name    = $this->hash('<?php function f($db) { return $db->query("UPDATE users SET name = ?"); }', $mode, dbAware: true);
        $credits = $this->hash('<?php function f($db) { return $db->query("UPDATE users SET credits = ?"); }', $mode, dbAware: true);
        $this->assertNotSame($name, $credits,
            "UPDATE users SET name vs SET credits must not fold EXACT in $mode");
    }

    /**
     * @dataProvider modeProvider
     */
    public function testCrossVerbWritePairIsNotExact(string $mode): void
    {
        // Same table, same column set, same folded op (both WRITE) —
        // the SQL verb is the ONLY discriminator. Under the old
        // string-shaped verb arg aggressive erased both to `__STR` and
        // this pair fabricated EXACT; `__DB_V_INSERT` vs
        // `__DB_V_REPLACE` keeps them name-honest in every mode.
        $insert = $this->hash('<?php function f($db) { return $db->query("INSERT INTO users (name) VALUES (?)"); }', $mode, dbAware: true);
        $replace = $this->hash('<?php function f($db) { return $db->query("REPLACE INTO users (name) VALUES (?)"); }', $mode, dbAware: true);
        $this->assertNotSame($insert, $replace,
            "INSERT vs REPLACE on the same table/columns must not fold EXACT in $mode");

        $tokens = $this->tokens('<?php function f($db) { return $db->query("INSERT INTO users (name) VALUES (?)"); }', 'aggressive', dbAware: true);
        $this->assertContains('Name|n:__DB_V_INSERT', $tokens,
            'the verb payload must ride its name token');
    }

    /**
     * The trinity collapse carries the same fabrication: read + mutate
     * + save on unrelated entities folded to one `__DB_UPSERT__(s:__STR)`
     * stream under aggressive. With the flag on the pair must stay
     * distinct in every mode.
     *
     * @dataProvider modeProvider
     */
    public function testCrossEntityTrinityPairIsNotExactWithFlagOn(string $mode): void
    {
        $user = $this->hash(
            '<?php function f($id) { $u = User::find($id); $u->name = "x"; $u->save(); }',
            $mode, trinity: true,
        );
        $order = $this->hash(
            '<?php function f($id) { $o = Order::find($id); $o->name = "x"; $o->save(); }',
            $mode, trinity: true,
        );
        $this->assertNotSame($user, $order,
            "User and Order trinity collapses must not fold EXACT in $mode with the flag on");

        $tokens = $this->tokens(
            '<?php function f($id) { $u = User::find($id); $u->name = "x"; $u->save(); }',
            'aggressive', trinity: true,
        );
        $this->assertContains('Name|n:__DB_UPSERT__', $tokens);
        $this->assertContains('Name|n:__DB_T_user', $tokens,
            'the trinity entity must ride its name token');
    }

    /**
     * Lane-boundary proof: with neither flag armed the aggressive lane
     * never constructs a synthetic (both mint pre-passes are gated),
     * so no `__DB_T_` / `__DB_V_` token can exist and the streams are
     * byte-identical to the pre-002 posture by construction.
     */
    public function testUnarmedAggressiveLanesCarryNoSyntheticPayloadTokens(): void
    {
        $corpus = [
            '<?php function f($id) { return User::find($id); }',
            '<?php function f($em, $id) { return $em->find(User::class, $id); }',
            '<?php function f($db) { return $db->query("SELECT * FROM users WHERE id = ?"); }',
        ];
        foreach ($corpus as $code) {
            $stream = implode(' ', $this->tokens($code, 'aggressive'));
            $this->assertStringNotContainsString('__DB_T_', $stream,
                'an unarmed run must not mint table payload tokens');
            $this->assertStringNotContainsString('__DB_V_', $stream,
                'an unarmed run must not mint verb payload tokens');
        }
    }

    /**
     * IdentifierIds' deliberate no-op contract for the new family:
     * the fold walks must leave every payload spelling byte-identical
     * — including adversarial shapes (the lower-cased table segment
     * cannot spell the upper-case stamp prefixes, the upper-cased verb
     * segment likewise; run-byte reachability guards the rest).
     *
     * @dataProvider syntheticTokenProvider
     */
    public function testIdentifierIdsLeavesSyntheticPayloadNamesUnfolded(string $token): void
    {
        $this->assertSame($token, IdentifierIds::foldStamps($token),
            'foldStamps must leave the synthetic payload name intact');
        $this->assertSame($token, IdentifierIds::strip($token),
            'strip must leave the synthetic payload name intact');
        $this->assertFalse(IdentifierIds::isNumbered($token));
    }

    /**
     * @return array<string,array{0:string}>
     */
    public static function syntheticTokenProvider(): array
    {
        return [
            'table entity'        => ['Name|n:__DB_T_user'],
            'table plural'        => ['Name|n:__DB_T_users'],
            'table placeholder'   => ['Name|n:__DB_T_?'],
            'table trailing digit'=> ['Name|n:__DB_T_wp_stats2'],
            'verb select'         => ['Name|n:__DB_V_SELECT'],
            'verb delete'         => ['Name|n:__DB_V_DELETE'],
            'lower-cased stamp bait' => ['Name|n:__DB_T_user__call1'],
            'lower-cased counter bait' => ['Name|n:__DB_T_x__v1'],
            'cols payload (prior family)' => ['Name|n:__DB_COLS_credits'],
        ];
    }

    /**
     * @return array<string,array{0:string}>
     */
    public static function modeProvider(): array
    {
        $out = [];
        foreach (self::ALL_MODES as $mode) {
            $out[$mode] = [$mode];
        }
        return $out;
    }

    /** @return list<string> */
    private function tokens(
        string $code,
        string $mode,
        bool $dbAware = false,
        bool $trinity = false,
    ): array {
        return $this->normalize($code, $mode, $dbAware, $trinity)['tokens'];
    }

    private function hash(
        string $code,
        string $mode,
        bool $dbAware = false,
        bool $trinity = false,
    ): string {
        return $this->normalize($code, $mode, $dbAware, $trinity)['hash'];
    }

    /**
     * One real-chain pass: parse → extract → normalize (flags as
     * given) → canonical tokens + structural hash. No hand-built
     * synthetic nodes anywhere on this path — the mints under test
     * run exactly as production reaches them.
     *
     * @return array{tokens: list<string>, hash: string}
     */
    private function normalize(
        string $code,
        string $mode,
        bool $dbAware = false,
        bool $trinity = false,
    ): array {
        $parser = new AstParser();
        $stmts = $parser->parseCode($code);
        $blocks = (new BlockExtractor(minSize: 1))->extract('test.php', $stmts);
        $this->assertNotEmpty($blocks, "chain must yield a block for: $code");
        $normalizer = new Normalizer(mode: $mode, dbAware: $dbAware, trinityCollapse: $trinity);
        $normalizer->normalize($blocks[0]);
        return [
            'tokens' => AstSerializer::tokens($blocks[0]->canonical),
            'hash'   => (new SubtreeHasher())->hash($blocks[0]->canonical),
        ];
    }
}
