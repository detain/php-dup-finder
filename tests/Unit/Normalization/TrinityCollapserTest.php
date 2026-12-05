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

    // ------------------------------------------------------------------
    // engine-001 — flush() save terminator requires receiver evidence
    // (kills the receiver-blind fold behind PDDETECT `t1` EXACT pair).
    // The fixtures below mirror /tmp/pddetect/t1{,b} verbatim and are
    // pinned by CONTENT HASH, not by the temp path existing at exec.
    // ------------------------------------------------------------------

    /** PDDETECT fixture t1/A.php — the saved trinity, byte-exact. */
    private const PDDETECT_T1_A = <<<'PHP'
<?php
declare(strict_types=1);
class Alpha
{
    public function persist(int $id): string
    {
        $user = User::find($id);
        $user->name = 'Bob';
        $user->save();
        return $user->name;
    }
}
PHP . "\n";
    private const PDDETECT_T1_A_SHA256 = '72d066cf53988b1f42c800f73728e8b2b000c6e6eeb95a5eabab9e7dfff7f477';

    /** PDDETECT fixture t1/B.php — foreign stream flush, byte-exact. */
    private const PDDETECT_T1_B = <<<'PHP'
<?php
declare(strict_types=1);
class Beta
{
    public function persist(int $id): string
    {
        $user = User::find($id);
        $user->name = 'Bob';
        $stream->flush();
        return $user->name;
    }
}
PHP . "\n";
    private const PDDETECT_T1_B_SHA256 = 'c6945827bb4cc65f70c125399ef2446cdfd7336a7cb5cd5c24bf09c41994ee3a';

    /** PDDETECT fixture t1b/C.php — lost update (no terminator), byte-exact. */
    private const PDDETECT_T1B_C = <<<'PHP'
<?php
declare(strict_types=1);
class NoSave
{
    public function persist(int $id): string
    {
        $user = User::find($id);
        $user->name = 'Bob';
        return $user->name;
    }
}
PHP . "\n";
    private const PDDETECT_T1B_C_SHA256 = '532e87d7893096446a7464a8d209eaff5f80cf62e4808d70c87a5ed8eae3c736';

    /**
     * Fixture fidelity (acceptance 1 preamble): the embedded mirrors are
     * byte-identical to the reviewed PDDETECT sources, so the pins below
     * prove the same streams the finding was minted on.
     */
    public function testPddetectMirrorsAreContentPinned(): void
    {
        $this->assertSame(self::PDDETECT_T1_A_SHA256, hash('sha256', self::PDDETECT_T1_A));
        $this->assertSame(self::PDDETECT_T1_B_SHA256, hash('sha256', self::PDDETECT_T1_B));
        $this->assertSame(self::PDDETECT_T1B_C_SHA256, hash('sha256', self::PDDETECT_T1B_C));
    }

    /**
     * engine-001 regression pin (acceptance 1): under `--mode default
     * --trinity-collapse` the saved trinity and the foreign-stream twin
     * must hash DISTINCT. Before the cure both folded to
     * `__DB_UPSERT__('user')` — the receiver-blind flush() arm turned
     * `$stream->flush()` (somebody else's unit of work) into this
     * entity's save, reporting the lost update as a 1.00 EXACT clone.
     */
    public function testPddetectSaveVsStreamFlushPairIsNoLongerExact(): void
    {
        $saved = $this->pddetectMethod(self::PDDETECT_T1_A, 'default', true);
        $blind = $this->pddetectMethod(self::PDDETECT_T1_B, 'default', true);
        $this->assertNotSame(
            $saved['hash'],
            $blind['hash'],
            'no EXACT pair may survive between the saved trinity and the foreign-flush twin',
        );
        $this->assertContains('Name|n:__DB_UPSERT__', $saved['tokens'],
            'the save-side trinity must still fold');
        $this->assertNotContains('Name|n:__DB_UPSERT__', $blind['tokens'],
            'a foreign $stream->flush() must not stand in for the save');
        $this->assertContains('Identifier|id:flush', $blind['tokens'],
            'the unfolded foreign flush must remain visible in the stream');
    }

    /**
     * Control isolation (acceptance 2): the t1b no-terminator fixture
     * still does not fold — the cure must not resurrect the old
     * no-save-needed behaviour either.
     */
    public function testPddetectNoTerminatorControlStillDoesNotFold(): void
    {
        $tokens = $this->pddetectMethod(self::PDDETECT_T1B_C, 'default', true)['tokens'];
        $this->assertNotContains('Name|n:__DB_UPSERT__', $tokens,
            'the lost-update control (no terminator) must stay unfolded');
    }

    /**
     * DB-evidence control (acceptance 1, arm 2 of the new flush gate):
     * an evidence-named receiver folds through the lifted S01 oracle.
     */
    public function testFlushOnEvidenceReceiverStillFolds(): void
    {
        $code = '<?php function f($db, $id) {
            $user = User::find($id);
            $user->name = "Bob";
            $db->flush();
        }';
        $this->assertContains('Name|n:__DB_UPSERT__', $this->canonicalTokens($code, trinity: true),
            '$db->flush() on an evidence-named receiver must still terminate the trinity');
    }

    /** Same arm via a property hop: `$svc->em->flush()` is `$this->em`-shaped evidence. */
    public function testFlushOnEvidencePropertyChainStillFolds(): void
    {
        $code = '<?php function f($svc, $id) {
            $user = User::find($id);
            $user->name = "Bob";
            $svc->em->flush();
        }';
        $this->assertContains('Name|n:__DB_UPSERT__', $this->canonicalTokens($code, trinity: true),
            'an evidence-named property hop must still carry the flush terminator');
    }

    /**
     * Trinity-bound control (acceptance 1, arm 1 of the new flush gate,
     * isolated): `$a` is neither an evidence name nor the bound read
     * variable — it is the receiver the trinity's own read was issued
     * on, so the set collected from the read/mutate run admits it.
     * (This is the shape testEloquentAndDoctrineTrinitiesClusterTogether
     * folds via its parameterised manager.)
     */
    public function testFlushOnTrinityBoundReceiverStillFolds(): void
    {
        $code = '<?php function f($a, $b) {
            $x = $a->find(User::class, $b);
            $x->name = "Bob";
            $a->flush();
        }';
        $this->assertContains('Name|n:__DB_UPSERT__', $this->canonicalTokens($code, trinity: true),
            'a flush receiver among the trinity read/mutate vars must still terminate');
    }

    /**
     * Negative face beyond the fixture: `logger` is deliberately absent
     * from the evidence vocabulary (engine-003), so a logger flush is
     * foreign work and abandons the fold.
     */
    public function testForeignNonEvidenceFlushDoesNotFold(): void
    {
        $code = '<?php function f($id, $logger) {
            $user = User::find($id);
            $user->name = "Bob";
            $logger->flush();
        }';
        $tokens = $this->canonicalTokens($code, trinity: true);
        $this->assertNotContains('Name|n:__DB_UPSERT__', $tokens,
            'a non-evidence, non-trinity receiver must not fake the save');
        $this->assertContains('Identifier|id:__CALL_flush', $tokens,
            'the foreign flush must survive unfolded');
    }

    /**
     * Acceptance 3 source pin: the receiver-blind arm must never return
     * (the runtime faces are the PDDETECT pair and the logger control).
     */
    public function testReceiverBlindFlushArmIsGone(): void
    {
        $source = (string) file_get_contents(
            dirname(__DIR__, 3) . '/src/Normalization/TrinityCollapser.php',
        );
        $this->assertStringNotContainsString(
            'accept regardless of receiver',
            $source,
            'engine-001: isSaveOf() must not document a receiver-blind flush() arm',
        );
    }

    /**
     * PDDETECT mirror harness: replays the reviewer's prove.php pipeline
     * (whole-file source, method blocks only via minSize 2, explicit
     * normalisation mode) so the pins hash exactly those streams.
     *
     * @return array{name: string, tokens: list<string>, hash: string}
     */
    private function pddetectMethod(string $source, string $mode, bool $trinity): array
    {
        $parser = new AstParser();
        $stmts = $parser->parseCode($source);
        $this->assertNotNull($stmts, 'PDDETECT mirror source must parse');
        $method = null;
        foreach ((new BlockExtractor(minSize: 2))->extract('pddetect.php', $stmts) as $block) {
            if ($block->kind === 'method') {
                $method = $block;
            }
        }
        $this->assertNotNull($method, 'PDDETECT mirror must yield a method block');
        (new Normalizer(mode: $mode, dbAware: false, trinityCollapse: $trinity))->normalize($method);
        return [
            'name' => (string) $method->name,
            'tokens' => AstSerializer::tokens($method->canonical),
            'hash' => (new SubtreeHasher())->hash($method->canonical),
        ];
    }

    /** @return list<string> */
    private function canonicalTokens(
        string $code,
        bool $trinity = false,
        bool $dbAware = false,
        string $mode = 'aggressive',
    ): array {
        $parser = new AstParser();
        $stmts = $parser->parseCode($code);
        $extractor = new BlockExtractor(minSize: 1);
        $blocks = $extractor->extract('test.php', $stmts);
        $this->assertNotEmpty($blocks);
        $normalizer = new Normalizer(
            mode: $mode,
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
        string $mode = 'aggressive',
    ): string {
        $parser = new AstParser();
        $stmts = $parser->parseCode($code);
        $extractor = new BlockExtractor(minSize: 1);
        $blocks = $extractor->extract('test.php', $stmts);
        $this->assertNotEmpty($blocks);
        $normalizer = new Normalizer(
            mode: $mode,
            dbAware: $dbAware,
            trinityCollapse: $trinity,
        );
        $normalizer->normalize($blocks[0]);
        return (new SubtreeHasher())->hash($blocks[0]->canonical);
    }
}
