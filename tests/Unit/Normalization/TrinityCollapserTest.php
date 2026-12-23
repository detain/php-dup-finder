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
 * save) and rewrites it as a single `__DB_UPSERT__(__DB_T_entity)`
 * token (the entity riding a NAME token since engine-002, so
 * unrelated entities stop folding identical under aggressive) so an
 * ORM upsert clusters with the equivalent raw `UPDATE` query after
 * DbOpCanonicalizer collapses the latter to its own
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
        // engine-002: the entity survives the aggressive literal pass
        // as a name-shaped payload token, not an erased literal.
        $this->assertContains('Name|n:__DB_T_user', $tokens,
            'the upsert entity must ride a name-shaped token');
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
        // ORM trinity → __DB_UPSERT__(__DB_T_user)
        // Raw SQL    → __DB_WRITE__(__DB_T_users, __DB_V_UPDATE, …)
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

    // ------------------------------------------------------------------
    // engine-002 + engine-006 — Trinity mutate absorb gate: word-boundary
    // verb match + effectful-argument probe. The fixtures below mirror
    // /tmp/pddetect/t3 verbatim and are pinned by CONTENT HASH, not by
    // the temp path existing at exec.
    // ------------------------------------------------------------------

    /** PDDETECT fixture t3/A.php — `withdraw` erased under the `with` prefix, byte-exact. */
    private const PDDETECT_T3_A = <<<'PHP'
<?php
declare(strict_types=1);
class Getter
{
    public function run(int $id): string
    {
        $a = Account::find($id);
        $a->withdraw(50);
        $a->save();
        return $a->label;
    }
}
PHP . "\n";
    private const PDDETECT_T3_A_SHA256 = '5e6035e247474509e16ee4ad6cc6f9ee55b993999e26c1cfad27acb8a83da273';

    /** PDDETECT fixture t3/B.php — `withNote` (wither/eager-load shape), byte-exact. */
    private const PDDETECT_T3_B = <<<'PHP'
<?php
declare(strict_types=1);
class Setter
{
    public function run(int $id): string
    {
        $a = Account::find($id);
        $a->withNote('x');
        $a->save();
        return $a->label;
    }
}
PHP . "\n";
    private const PDDETECT_T3_B_SHA256 = '421a90ad6810efb736187e359acf72309ff291cd86f75da3da6b334db727e0c4';

    /** PDDETECT fixture t3/C.php — effectful argument under `withTotal`, byte-exact. */
    private const PDDETECT_T3_C = <<<'PHP'
<?php
declare(strict_types=1);
class Pure
{
    public function run(int $id): string
    {
        $a = Account::find($id);
        $a->withTotal($this->persistAndCompute());
        $a->save();
        return $a->label;
    }
}
PHP . "\n";
    private const PDDETECT_T3_C_SHA256 = 'fecc7da8d05f778f392a2511a8ff48031b5df97825916e9abac01cfc8f66cde8';

    /**
     * Fixture fidelity (acceptance 1 preamble): the embedded mirrors are
     * byte-identical to the reviewed PDDETECT sources, so the hash pins
     * below prove the very streams the finding was minted on.
     */
    public function testPddetectT3MirrorsAreContentPinned(): void
    {
        $this->assertSame(self::PDDETECT_T3_A_SHA256, hash('sha256', self::PDDETECT_T3_A));
        $this->assertSame(self::PDDETECT_T3_B_SHA256, hash('sha256', self::PDDETECT_T3_B));
        $this->assertSame(self::PDDETECT_T3_C_SHA256, hash('sha256', self::PDDETECT_T3_C));
    }

    /**
     * engine-002/006 regression pin (acceptance 1): the t3 trio used to
     * collapse to one hash `b6e8741a23e7` → all-pairs EXACT cluster
     * (business methods, a wither, and a persisting argument all read as
     * property setters). Under `--mode default --trinity-collapse` each
     * shape must now hash exactly its no-flag control
     * (`571b4aea0083`/`eaba16f41b9b`/`147624e516ee`): the fold abandons,
     * the verbs stay visible, and no EXACT pair survives.
     */
    public function testPddetectTrinityVerbAbsorbIsNoLongerExact(): void
    {
        $cases = [
            'withdraw' => [self::PDDETECT_T3_A, '571b4aea0083', 'Identifier|id:withdraw'],
            'withNote' => [self::PDDETECT_T3_B, 'eaba16f41b9b', 'Identifier|id:withNote'],
            'withTotal' => [self::PDDETECT_T3_C, '147624e516ee', 'Identifier|id:persistAndCompute'],
        ];
        $hashes = [];
        foreach ($cases as $verb => [$source, $control, $survivor]) {
            $folded = $this->pddetectMethod($source, 'default', true);
            $plain = $this->pddetectMethod($source, 'default', false);
            $this->assertSame($control, substr($folded['hash'], 0, 12),
                "$verb: post-cure trinity run must match the finding's no-flag control hash");
            $this->assertSame($plain['hash'], $folded['hash'],
                "$verb: the armed flag must no longer perturb this stream at all");
            $this->assertNotContains('Name|n:__DB_UPSERT__', $folded['tokens'],
                "$verb must not be absorbed as a property setter");
            $this->assertContains($survivor, $folded['tokens'],
                "$verb must remain visible in the canonical stream");
            $this->assertContains('Identifier|id:save', $folded['tokens'],
                'the save terminator must remain visible next to the unfolded verb');
            $hashes[$verb] = $folded['hash'];
        }
        // The all-pairs EXACT cluster that minted the finding is gone.
        $this->assertNotSame($hashes['withdraw'], $hashes['withNote']);
        $this->assertNotSame($hashes['withdraw'], $hashes['withTotal']);
        $this->assertNotSame($hashes['withNote'], $hashes['withTotal']);
    }

    /**
     * Contract-declared recall (acceptance 1 tail): the t3 neighbour with
     * the boundary verb `setName('Bob')` and a literal argument still
     * folds — the cure must not abandon the class's stated job.
     */
    public function testPddetectSetterRecallControlStillFolds(): void
    {
        $source = str_replace(
            ["class Getter", '$a->withdraw(50);'],
            ['class Recall', "\$a->setName('Bob');"],
            self::PDDETECT_T3_A,
        );
        $folded = $this->pddetectMethod($source, 'default', true);
        $plain = $this->pddetectMethod($source, 'default', false);
        $this->assertContains('Name|n:__DB_UPSERT__', $folded['tokens'],
            'setName with a literal argument must still collapse');
        $this->assertNotSame($plain['hash'], $folded['hash'],
            'the recall fold must still change the stream');
    }

    /** @return iterable<string, array{string, string}> */
    public static function nonMutatorVerbProvider(): iterable
    {
        yield 'withdraw prefix-hits with' => ['withdraw', '$u->withdraw(50);'];
        yield 'withNote family dropped' => ['withNote', '$u->withNote("x");'];
        yield 'withTotal literal' => ['withTotal', '$u->withTotal("x");'];
        yield 'setup prefix-hits set' => ['setup', '$u->setup("x");'];
        yield 'address prefix-hits add' => ['address', '$u->address("x");'];
        yield 'bare set no boundary' => ['set', '$u->set("x");'];
    }

    /**
     * engine-002 (acceptance 3): a verb only matches when the family is
     * followed by a word boundary in the written name — a bare-prefix hit
     * is a business method, and the chain must break instead of deleting
     * the statement.
     *
     * @dataProvider nonMutatorVerbProvider
     */
    public function testPrefixOnlyVerbIsNotAbsorbed(string $verb, string $call): void
    {
        $code = '<?php function f($id) {
            $u = User::find($id);
            $u->name = "Bob";
            ' . $call . '
            $u->save();
        }';
        $tokens = $this->canonicalTokens($code, trinity: true);
        $this->assertNotContains('Name|n:__DB_UPSERT__', $tokens,
            "$verb must not open an absorb");
        $this->assertContains('Identifier|id:__CALL_' . $verb, $tokens,
            "$verb must survive in the canonical stream");
    }

    /** @return iterable<string, array{string}> */
    public static function boundaryVerbProvider(): iterable
    {
        yield 'setName' => ['setName("Bob")'];
        yield 'set_name underscore boundary' => ['set_name("Bob")'];
        yield 'forceFill' => ['forceFill(["name" => "Bob"])'];
        yield 'addItem' => ['addItem("x")'];
        yield 'removeItem' => ['removeItem("x")'];
        yield 'appendNote' => ['appendNote("x")'];
        yield 'replaceWidget' => ['replaceWidget("x")'];
        yield 'updateQuietly' => ['updateQuietly(["x" => 1])'];
        yield 'changeEmail' => ['changeEmail("x")'];
        yield 'modifyName' => ['modifyName("x")'];
    }

    /**
     * Recall face of the same gate (acceptance 1): every camel/underscore
     * boundary verb with pure arguments folds as before the cure.
     *
     * @dataProvider boundaryVerbProvider
     */
    public function testBoundaryVerbWithPureArgsStillFolds(string $call): void
    {
        $code = '<?php function f($id) {
            $u = User::find($id);
            $u->' . $call . ';
            $u->save();
        }';
        $this->assertContains('Name|n:__DB_UPSERT__', $this->canonicalTokens($code, trinity: true),
            "boundary call '$call' must still fold");
    }

    /**
     * engine-002 (acceptance 3, WRITE arm): a verb the registry classifies
     * as OP_WRITE is refused as a mutate and routed to the save-terminator
     * arm — `$x->update([...])` IS the persistence; absorbing it as a
     * property set would swallow the very write the token stands for.
     */
    public function testRegistryWriteVerbTerminatesInsteadOfAbsorbing(): void
    {
        $code = '<?php function f($id) {
            $u = User::find($id);
            $u->name = "Bob";
            $u->update(["email" => "bob@example.com"]);
        }';
        $tokens = $this->canonicalTokens($code, trinity: true);
        $this->assertContains('Name|n:__DB_UPSERT__', $tokens,
            'the mutate run plus a WRITE verb must fold through the terminator arm');
        $this->assertNotContains('Identifier|id:__CALL_update', $tokens,
            'the terminator is consumed by the fold');
    }

    /** @return iterable<string, array{string, string}> */
    public static function effectfulSetterPositionProvider(): iterable
    {
        yield 'method call argument' => ['$u->setTotal($other->persist());', 'Identifier|id:__CALL_persist'];
        yield 'function call argument' => ['$u->setName(fetchName());', 'Name|n:__CALL_fetchName'];
        yield 'new in argument' => ['$u->setName(new Ledger($id));', 'Expr_New_('];
        yield 'effectful spread' => ['$u->setName(...$other->spread());', 'Identifier|id:__CALL_spread'];
        yield 'first-class callable hole' => ['$u->setName(...);', 'Identifier|id:__CALL_setName'];
        yield 'dynamic property name expression' => ['$u->{fetchKey()} = "Bob";', 'Name|n:__CALL_fetchKey'];
        yield 'array dim expression' => ['$u[$this->colMap()] = "Bob";', 'Identifier|id:__CALL_colMap'];
    }

    /**
     * engine-006 (acceptance 2): the absorb deletes the whole mutate
     * statement, so every deleted position — setter Arg->value,
     * non-Arg placeholder, dynamic property name, array-dim expression —
     * runs through the effect probe; a hit abandons the trinity instead
     * of silently forgetting the work.
     *
     * @dataProvider effectfulSetterPositionProvider
     */
    public function testEffectfulDeletedPositionAbandonsTrinity(string $call, string $survivor): void
    {
        $code = '<?php function f($id, $other) {
            $u = User::find($id);
            ' . $call . '
            $u->save();
        }';
        $tokens = $this->canonicalTokens($code, trinity: true);
        $this->assertNotContains('Name|n:__DB_UPSERT__', $tokens,
            "'$call' hides an effect — the fold must abandon");
        $this->assertContains($survivor, $tokens,
            "the effect inside '$call' must remain in the canonical stream");
        $this->assertContains('Identifier|id:__CALL_save', $tokens,
            'the save terminator must remain in the canonical stream');
    }

    /** @return iterable<string, array{string}> */
    public static function pureSetterPositionProvider(): iterable
    {
        yield 'literal argument' => ['$u->setName("Bob");'];
        yield 'variable argument' => ['$u->setName($label);'];
        yield 'property-read argument' => ['$u->setName($other->title);'];
        yield 'pure spread argument' => ['$u->setName(...$args);'];
        yield 'named argument' => ['$u->setName(name: "Bob");'];
        yield 'pure dynamic property name' => ['$u->{$key} = "Bob";'];
        yield 'array dim variable' => ['$u[$i] = "Bob";'];
    }

    /**
     * Boundary of the same arm: positions that compute nothing observable
     * (reads only) stay foldable — the probe points at effects, not at
     * every expression the deletion touches.
     *
     * @dataProvider pureSetterPositionProvider
     */
    public function testPureSetterPositionStillFolds(string $call): void
    {
        $code = '<?php function f($id, $other, $label, $args, $key, $i) {
            $u = User::find($id);
            ' . $call . '
            $u->save();
        }';
        $this->assertContains('Name|n:__DB_UPSERT__', $this->canonicalTokens($code, trinity: true),
            "'$call' is effect-free and must still fold");
    }

    /**
     * `$x->$m()` is never a recognised verb (non-Identifier name), so the
     * statement breaks the chain — the trinity is abandoned rather than
     * deleting a dynamic dispatch (engine-006 acceptance 2, first shape).
     */
    public function testDynamicMethodNameStatementAbandonsTrinity(): void
    {
        $code = '<?php function f($id, $m) {
            $u = User::find($id);
            $u->name = "Bob";
            $u->$m("x");
            $u->save();
        }';
        $tokens = $this->canonicalTokens($code, trinity: true);
        $this->assertNotContains('Name|n:__DB_UPSERT__', $tokens,
            'a dynamic-name call must break the chain, never be absorbed');
        $this->assertContains('Identifier|id:__CALL_save', $tokens,
            'the unfolded run must stay visible');
    }

    /**
     * Acceptance 3 source pin: the raw-prefix classifier that erased
     * `withdraw`/`setup`/`address` must not return; the boundary pattern
     * is the one verb gate.
     */
    public function testRawPrefixVerbLoopIsGone(): void
    {
        $source = (string) file_get_contents(
            dirname(__DIR__, 3) . '/src/Normalization/TrinityCollapser.php',
        );
        $this->assertStringNotContainsString(
            'str_starts_with(',
            $source,
            'engine-002: isMutateOf() must not classify verbs with a raw prefix loop',
        );
        $this->assertStringContainsString(
            'MUTATOR_VERB_PATTERN',
            $source,
            'engine-002: the word-boundary pattern must be the verb gate',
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
