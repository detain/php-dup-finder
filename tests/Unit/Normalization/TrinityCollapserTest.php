<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Normalization;

use PHPUnit\Framework\TestCase;
use Phpdup\Extraction\BlockExtractor;
use Phpdup\Fingerprint\SubtreeHasher;
use Phpdup\Normalization\Normalizer;
use Phpdup\Parsing\AstParser;
use Phpdup\Util\AstSerializer;

/**
 * End-to-end tests for {@see \Phpdup\Normalization\TrinityCollapser}
 * via the public {@see Normalizer} API.
 *
 * The collapser detects the canonical CRUD trinity (read → mutate →
 * save) and rewrites it as a single `__DB_UPSERT__("entity")` token
 * so an ORM upsert clusters with the equivalent raw `UPDATE` query
 * after DbOpCanonicalizer collapses the latter to its own
 * `__DB_*` token.
 */
final class TrinityCollapserTest extends TestCase
{
    public function testEloquentTrinityCollapsesToUpsert(): void
    {
        $code = '<?php function f($id) {
            $user = User::find($id);
            $user->name = "Bob";
            $user->save();
        }';
        $tokens = $this->canonicalTokens($code, trinity: true);
        $this->assertContains('Name|n:__DB_UPSERT__', $tokens,
            'trinity must collapse to a single __DB_UPSERT__ token');
        // The original three statements are gone — only the upsert
        // remains as the function body.
        $this->assertNotContains('Name|n:User', $tokens);
        $this->assertNotContains('Identifier|id:save', $tokens);
    }

    public function testDoctrineTrinityCollapsesToUpsert(): void
    {
        $code = '<?php function f($em, $id) {
            $user = $em->find(User::class, $id);
            $user->setName("Bob");
            $em->flush();
        }';
        $tokens = $this->canonicalTokens($code, trinity: true);
        $this->assertContains('Name|n:__DB_UPSERT__', $tokens,
            'Doctrine trinity must collapse to __DB_UPSERT__');
    }

    public function testEloquentAndDoctrineTrinitiesClusterTogether(): void
    {
        $eloquent = '<?php function f($a, $b) {
            $x = User::find($b);
            $x->name = "Bob";
            $x->save();
        }';
        $doctrine = '<?php function f($a, $b) {
            $x = $a->find(User::class, $b);
            $x->setName("Bob");
            $a->flush();
        }';
        $this->assertSame(
            $this->canonicalHash($eloquent, trinity: true),
            $this->canonicalHash($doctrine, trinity: true),
            'Eloquent and Doctrine trinities must produce the same canonical hash',
        );
    }

    public function testDoctrinePersistThenFlushIsRecognisedAsSave(): void
    {
        $code = '<?php function f($em) {
            $user = $em->find(User::class, 1);
            $user->setName("Bob");
            $em->persist($user);
        }';
        // persist($user) recognised as save terminator (treats the
        // first arg as the bound variable).
        $tokens = $this->canonicalTokens($code, trinity: true);
        $this->assertContains('Name|n:__DB_UPSERT__', $tokens);
    }

    public function testTrinityRequiresAtLeastOneMutate(): void
    {
        // Read+save with no mutation in between should NOT collapse —
        // it's a load + immediate save (e.g. touch). The collapser
        // requires evidence of state change.
        $code = '<?php function f($id) {
            $user = User::find($id);
            $user->save();
        }';
        $tokens = $this->canonicalTokens($code, trinity: true);
        $this->assertNotContains('Name|n:__DB_UPSERT__', $tokens);
    }

    public function testUnrelatedStatementBetweenReadAndSaveAbandonsTrinity(): void
    {
        // The walker is conservative — an unrelated statement breaks
        // the chain and the read is left alone.
        $code = '<?php function f($id, $log) {
            $user = User::find($id);
            $user->name = "Bob";
            $log->info("about to save");
            $user->save();
        }';
        $tokens = $this->canonicalTokens($code, trinity: true);
        $this->assertNotContains('Name|n:__DB_UPSERT__', $tokens,
            'unrelated stmt between mutate and save must abandon trinity');
    }

    public function testMultipleMutationsAllAbsorbed(): void
    {
        // Multiple property assignments + setters absorb cleanly.
        $code = '<?php function f($id) {
            $u = User::find($id);
            $u->name = "Bob";
            $u->setEmail("bob@example.com");
            $u->setActive(true);
            $u->save();
        }';
        $tokens = $this->canonicalTokens($code, trinity: true);
        $this->assertContains('Name|n:__DB_UPSERT__', $tokens);
        // Original setter names should not survive the collapse.
        $this->assertNotContains('Identifier|id:setEmail', $tokens);
    }

    public function testTrinityInsideIfBranchCollapses(): void
    {
        // The visitor should walk into nested stmt arrays.
        $code = '<?php function f($id, $cond) {
            if ($cond) {
                $user = User::find($id);
                $user->name = "Bob";
                $user->save();
            }
        }';
        $tokens = $this->canonicalTokens($code, trinity: true);
        $this->assertContains('Name|n:__DB_UPSERT__', $tokens);
    }

    public function testTrinityCollapseOffByDefault(): void
    {
        $code = '<?php function f($id) {
            $user = User::find($id);
            $user->name = "Bob";
            $user->save();
        }';
        $tokens = $this->canonicalTokens($code, trinity: false);
        // Without the flag, no upsert token is synthesised.
        $this->assertNotContains('Name|n:__DB_UPSERT__', $tokens);
    }

    public function testArrayAccessMutationIsRecognized(): void
    {
        // $user['name'] = 'Bob' is a recognised ArrayDimFetch mutation.
        $code = '<?php function f($id) {
            $user = User::find($id);
            $user["name"] = "Bob";
            $user->save();
        }';
        $tokens = $this->canonicalTokens($code, trinity: true);
        $this->assertContains('Name|n:__DB_UPSERT__', $tokens,
            'ArrayAccess mutation must be recognised as mutate step');
    }

    public function testMagicSetMutationIsRecognized(): void
    {
        // $x->name = 'Bob' on a class with __set is still a property
        // assignment and must be recognised as a mutation.
        $code = '<?php function f($id) {
            $data = DataArray::find($id);
            $data->name = "Bob";
            $data->save();
        }';
        $tokens = $this->canonicalTokens($code, trinity: true);
        $this->assertContains('Name|n:__DB_UPSERT__', $tokens,
            '__set magic property assignment must be recognised as mutation');
    }

    public function testExtendedMutatorPrefixesAreRecognized(): void
    {
        // Extended ORM mutator prefixes: forceFill, updateQuietly, changeEmail.
        $code = '<?php function f($id) {
            $user = User::find($id);
            $user->forceFill(["name" => "Bob"]);
            $user->updateQuietly(["email" => "bob@example.com"]);
            $user->changeEmail("new@example.com");
            $user->save();
        }';
        $tokens = $this->canonicalTokens($code, trinity: true);
        $this->assertContains('Name|n:__DB_UPSERT__', $tokens,
            'forceFill/updateQuietly/changeEmail must be recognised as mutations');
    }

    public function testArrayAppendMutationIsRecognized(): void
    {
        // $items[] = $item is a direct array append (dim === null).
        $code = '<?php function f() {
            $items = [];
            $item = Item::find(1);
            $items[] = $item;
            $items[] = $item;
        }';
        // No save step, so just verify the mutations are absorbed
        // without crashing (no trinity collapse without save).
        $tokens = $this->canonicalTokens($code, trinity: true);
        // Items array appends are mutations but without a read+mutate+save
        // trinity they should not produce upsert (no save terminator).
        $this->assertNotContains('Name|n:__DB_UPSERT__', $tokens,
            'append without save should not produce upsert');
    }

    public function testRawSqlUpdateAndOrmTrinityClusterUnderBothFlags(): void
    {
        // The plan's worked example: ORM upsert clusters with raw SQL
        // UPDATE after both passes run.
        //
        // ORM trinity → __DB_UPSERT__("user")
        // Raw SQL    → __DB_WRITE__("users", "UPDATE")
        //
        // These remain *similar* (both __DB_* writes on the same
        // table) but not byte-identical. The acceptance bar here is
        // that both fold to a __DB_*__ token *family* — the existing
        // n-gram + Jaccard scorer takes it from there.
        $orm = '<?php function f($id) {
            $u = User::find($id);
            $u->name = "Bob";
            $u->save();
        }';
        $raw = '<?php function f($pdo, $id) {
            $pdo->query("UPDATE users SET name = \'Bob\' WHERE id = " . $id);
        }';
        $ormTokens = $this->canonicalTokens($orm, trinity: true, dbAware: true);
        $rawTokens = $this->canonicalTokens($raw, trinity: true, dbAware: true);
        $this->assertTrue(
            in_array('Name|n:__DB_UPSERT__', $ormTokens, true)
                || in_array('Name|n:__DB_WRITE__', $ormTokens, true),
            'ORM trinity must produce a __DB_UPSERT__ or __DB_WRITE__ token',
        );
        $this->assertContains('Name|n:__DB_WRITE__', $rawTokens,
            'raw SQL UPDATE must produce __DB_WRITE__');
    }

    public function testPlaceholderFirstReadStillCollapsesToUpsert(): void
    {
        // The Doctrine-style read may carry a partial-application hole as
        // its first argument ($em->find(?, $id)): the entity is unknown,
        // but the placeholder must not break the read -> mutate -> save
        // chain — the trinity still collapses.
        $code = '<?php function f($em, $id) {
            $user = $em->find(?, $id);
            $user->name = "Bob";
            $em->flush();
        }';
        $tokens = $this->canonicalTokens($code, trinity: true);
        $this->assertContains('Name|n:__DB_UPSERT__', $tokens,
            'a hole-prefixed read must still collapse to __DB_UPSERT__');
        $this->assertNotContains('Identifier|id:find', $tokens);
    }

    /**
     * engine-005: a read whose mutate run reaches end-of-body without a
     * save terminator never persisted anything. Collapsing it to
     * `__DB_UPSERT__` fabricates a write the code does not perform.
     */
    public function testEndOfBodyMutateRunDoesNotCollapse(): void
    {
        $code = '<?php function f($id) {
            $user = User::find($id);
            $user->name = "Bob";
            $user->setEmail("bob@example.com");
        }';
        $tokens = $this->canonicalTokens($code, trinity: true);
        $this->assertNotContains('Name|n:__DB_UPSERT__', $tokens,
            'read -> mutates -> EOF must NOT collapse: nothing was saved');
        // The dead store stays visible in the canonical stream.
        $this->assertContains('Identifier|id:__CALL_setEmail', $tokens,
            'unfolded mutates must survive in the stream');
        $this->assertContains('Name|n:__CLASS_User', $tokens,
            'unfolded read must survive in the stream');
    }

    /** Same fabrication through the ArrayDimFetch mutate form. */
    public function testEndOfBodyArrayDimMutateRunDoesNotCollapse(): void
    {
        $code = '<?php function f($id) {
            $row = Repo::find($id);
            $row["name"] = "Bob";
        }';
        $tokens = $this->canonicalTokens($code, trinity: true);
        $this->assertNotContains('Name|n:__DB_UPSERT__', $tokens);
    }

    /**
     * engine-005 read arm: the generic name tier (`get`/`all`) is
     * consultable through requiresReceiverEvidence() — a tier verb
     * without DB receiver evidence never classifies as a trinity
     * read. The DI-container repro: `$container->get('mailer')` is
     * service wiring, not a DB read, so the read→setter→save run must
     * stay unfolded instead of collapsing to a fabricated
     * `__DB_UPSERT__` clone.
     */
    public function testGenericTierReadWithoutEvidenceDoesNotCollapse(): void
    {
        $code = '<?php function wire($container){
            $svc = $container->get("mailer");
            $svc->setName("primary");
            $svc->save();
        }';
        $tokens = $this->canonicalTokens($code, trinity: true);
        $this->assertNotContains('Name|n:__DB_UPSERT__', $tokens,
            'a generic-tier read without receiver evidence must not classify as a trinity read');
        // The whole wiring run stays visible in the canonical stream.
        $this->assertContains('Identifier|id:__CALL_get', $tokens);
        $this->assertContains('Identifier|id:__CALL_setName', $tokens);
        $this->assertContains('Identifier|id:__CALL_save', $tokens);

        // DB-evidence control (acceptance clause 1): the non-tier read
        // `User::find($id)` + bound `$user->save()` still collapses.
        $control = '<?php function f($id) {
            $user = User::find($id);
            $user->name = "Bob";
            $user->save();
        }';
        $controlTokens = $this->canonicalTokens($control, trinity: true);
        $this->assertContains('Name|n:__DB_UPSERT__', $controlTokens,
            'the DB-evidence control trinity must still collapse');
    }

    /** Static face of the same gate: `Config::get()` facade wiring is not a DB read. */
    public function testGenericTierStaticReadWithoutEvidenceDoesNotCollapse(): void
    {
        $code = '<?php function wire($x){
            $svc = Config::get("mailer");
            $svc->setName("primary");
            $svc->save();
        }';
        $tokens = $this->canonicalTokens($code, trinity: true);
        $this->assertNotContains('Name|n:__DB_UPSERT__', $tokens,
            'a tier verb on a non-evidence class must not classify as a trinity read');
    }

    /**
     * Recall guard for the same gate: tier verbs that DO carry
     * evidence still classify as reads — receiver name, builder-seed
     * literal, evidence class seed (static and chained). Mirrors the
     * three arms of the shared DbOpRegistry oracle.
     */
    public function testGenericTierReadWithEvidenceStillCollapses(): void
    {
        $receiverName = '<?php function f($db, $id) {
            $user = $db->get("users", $id);
            $user->name = "Bob";
            $user->save();
        }';
        $seedLiteral = '<?php function f($id) {
            $user = DB::table("users")->get($id);
            $user->name = "Bob";
            $user->save();
        }';
        $evidenceClass = '<?php function f() {
            $m = Model::all();
            $m->setName("x");
            $m->save();
        }';
        $chainedEvidenceClass = '<?php function f($id) {
            $u = Model::where("id", $id)->get();
            $u->name = "Bob";
            $u->save();
        }';
        $this->assertContains('Name|n:__DB_UPSERT__', $this->canonicalTokens($receiverName, trinity: true),
            'evidence receiver name must still admit the tier read');
        $this->assertContains('Name|n:__DB_UPSERT__', $this->canonicalTokens($seedLiteral, trinity: true),
            'table-seed literal in the chain must still admit the tier read');
        $this->assertContains('Name|n:__DB_UPSERT__', $this->canonicalTokens($evidenceClass, trinity: true),
            'evidence class seed must still admit the static tier read');
        $this->assertContains('Name|n:__DB_UPSERT__', $this->canonicalTokens($chainedEvidenceClass, trinity: true),
            'chain bottoming out at an evidence class must still admit the tier read');
    }

    /**
     * Doctrine pin for the engine-005 lift: the oracle consulted here
     * is the single lifted definition on DbOpRegistry — no parallel
     * receiver-evidence walk may reappear in this namespace.
     */
    public function testReceiverEvidenceOracleIsLiftedNotCopied(): void
    {
        $source = (string) file_get_contents(
            dirname(__DIR__, 3) . '/src/Normalization/TrinityCollapser.php',
        );
        $this->assertStringNotContainsString(
            'function hasReceiverEvidence',
            $source,
            'TrinityCollapser must consume the lifted DbOpRegistry oracle, not carry its own',
        );
    }

    /**
     * End-to-end face of engine-005: the lost-update function and the
     * correct one must not canonicalise to the same stream (they used to
     * both fold to `__DB_UPSERT__('user')` → reported 1.00 EXACT).
     */
    public function testNeverSavedFnIsNotAnExactCloneOfSavedFn(): void
    {
        $saved = '<?php function f($id) {
            $u = User::find($id);
            $u->name = "Bob";
            $u->save();
        }';
        $deadStore = '<?php function f($id) {
            $u = User::find($id);
            $u->name = "Bob";
        }';
        $this->assertNotSame(
            $this->canonicalHash($saved, trinity: true),
            $this->canonicalHash($deadStore, trinity: true),
            'a never-saved run must not hash equal to the saved trinity',
        );
    }

    /**
     * PDDETECT secondary (engine-005): absorbing `$x->prop = <RHS>`
     * drops the RHS from the stream, so an effectful RHS must abort the
     * collapse instead of being silently forgotten.
     */
    /** @dataProvider effectfulRhsProvider */
    public function testMutateWithEffectfulRhsDoesNotCollapse(string $rhs, string $survivor): void
    {
        $code = '<?php function f($id, $other) {
            $user = User::find($id);
            $user->name = ' . $rhs . ';
            $user->save();
        }';
        $tokens = $this->canonicalTokens($code, trinity: true);
        $this->assertNotContains('Name|n:__DB_UPSERT__', $tokens,
            "side-effecting RHS '$rhs' must refuse the fold");
        $this->assertContains($survivor, $tokens,
            "the effect inside '$rhs' must remain in the canonical stream");
        $this->assertContains('Identifier|id:__CALL_save', $tokens,
            'the save terminator must remain in the canonical stream');
    }

    /** @return iterable<string, array{string, string}> */
    public static function effectfulRhsProvider(): iterable
    {
        yield 'function call' => ['fetchName()', 'Name|n:__CALL_fetchName'];
        yield 'method call' => ['$other->getName()', 'Expr_MethodCall('];
        yield 'nullsafe method call' => ['$other?->getName()', 'Expr_NullsafeMethodCall('];
        yield 'static call' => ['NameFactory::make($id)', 'Name|n:__CLASS_NameFactory'];
        yield 'new instance' => ['new NameTag($id)', 'Expr_New_('];
        yield 'clone' => ['clone $other', 'Expr_Clone_('];
        yield 'nested assignment' => ['($user->raw = "Bob")', 'Identifier|id:__PROP_raw'];
        yield 'post-increment' => ['[$count++][0]', 'Expr_PostInc('];
        yield 'compound mutate' => ['["x" => $y .= "z"]', 'Expr_AssignOp_Concat('];
        yield 'call nested in array literal' => ['["ts" => time()]', 'Name|n:__CALL_time'];
        yield 'shell exec' => ['`whoami`', 'Expr_ShellExec('];
        yield 'throw expression' => ['(throw new LogicError("nope"))', 'Expr_Throw_('];
    }

    /**
     * Boundary pin for the same clause: a right-hand side that computes
     * nothing observable still folds cleanly (magic `__get` receivers are
     * invisible to the AST and are deliberately treated as pure).
     */
    /** @dataProvider plainRhsProvider */
    public function testMutateWithPlainRhsStillCollapses(string $rhs): void
    {
        $code = '<?php function f($id, $other) {
            $user = User::find($id);
            $user->name = ' . $rhs . ';
            $user->save();
        }';
        $tokens = $this->canonicalTokens($code, trinity: true);
        $this->assertContains('Name|n:__DB_UPSERT__', $tokens,
            "plain RHS '$rhs' must still collapse");
        $this->assertNotContains('Identifier|id:__CALL_save', $tokens);
    }

    /** @return iterable<string, array{string}> */
    public static function plainRhsProvider(): iterable
    {
        yield 'literal' => ['"Bob"'];
        yield 'variable' => ['$id'];
        yield 'property fetch' => ['$other->title'];
        yield 'array dim fetch' => ['$other["title"]'];
        yield 'constant' => ['self::DEFAULT_NAME'];
        yield 'literal concatenation' => ['"a" . "b"'];
        yield 'array of literals' => ['["name" => "Bob"]'];
        yield 'ternary of literals' => ['true ? "a" : "b"'];
    }

    /** @return list<string> */
    private function canonicalTokens(
        string $code,
        bool $trinity = false,
        bool $dbAware = false,
    ): array {
        $parser = new AstParser();
        $stmts = $parser->parseCode($code);
        $extractor = new BlockExtractor(minSize: 1);
        $blocks = $extractor->extract('test.php', $stmts);
        $this->assertNotEmpty($blocks);
        $normalizer = new Normalizer(
            mode: 'aggressive',
            dbAware: $dbAware,
            trinityCollapse: $trinity,
        );
        $normalizer->normalize($blocks[0]);
        return AstSerializer::tokens($blocks[0]->canonical);
    }

    private function canonicalHash(
        string $code,
        bool $trinity = false,
        bool $dbAware = false,
    ): string {
        $parser = new AstParser();
        $stmts = $parser->parseCode($code);
        $extractor = new BlockExtractor(minSize: 1);
        $blocks = $extractor->extract('test.php', $stmts);
        $this->assertNotEmpty($blocks);
        $normalizer = new Normalizer(
            mode: 'aggressive',
            dbAware: $dbAware,
            trinityCollapse: $trinity,
        );
        $normalizer->normalize($blocks[0]);
        return (new SubtreeHasher())->hash($blocks[0]->canonical);
    }
}
