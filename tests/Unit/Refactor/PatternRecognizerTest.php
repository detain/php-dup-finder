<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Refactor;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Function_;
use PHPUnit\Framework\TestCase;
use Phpdup\Architecture\Analyzers\SolidAnalyzer;
use Phpdup\Architecture\Finding;
use Phpdup\Clustering\Cluster;
use Phpdup\Extraction\Block;
use Phpdup\Extraction\BlockExtractor;
use Phpdup\Parsing\AstParser;
use Phpdup\Refactor\Hole;
use Phpdup\Refactor\PatternRecognizer;
use Phpdup\Util\LineRange;

final class PatternRecognizerTest extends TestCase
{
    public function testOptionalSegmentsTagAddedWhenAnyOptionalBlockHole(): void
    {
        $cluster = new Cluster('TEST', $this->dummyMembers(), 1.0, false);
        $cluster->holes = [
            new Hole('__O0', 'optional_block', ['some_call();', '<absent>']),
        ];

        (new PatternRecognizer())->tag($cluster);

        $this->assertContains('optional-segments', $cluster->patternTags);
    }

    public function testOptionalSegmentsTagAbsentWhenNoOptionalBlockHole(): void
    {
        $cluster = new Cluster('TEST', $this->dummyMembers(), 1.0, false);
        $cluster->holes = [
            new Hole('__P0', 'literal', ['10', '20']),
        ];

        (new PatternRecognizer())->tag($cluster);

        $this->assertNotContains('optional-segments', $cluster->patternTags);
    }

    public function testConfigDrivenTagWhenAllHolesAreLiterals(): void
    {
        $cluster = new Cluster('TEST', $this->dummyMembers(), 1.0, false);
        $cluster->holes = [
            new Hole('__P0', 'literal', ['10', '20']),
            new Hole('__P1', 'literal', ["'a'", "'b'"]),
        ];

        (new PatternRecognizer())->tag($cluster);

        $this->assertContains('config-driven', $cluster->patternTags);
    }

    public function testStrategyTagWhenSingleNameHole(): void
    {
        $cluster = new Cluster('TEST', $this->dummyMembers(), 1.0, false);
        $cluster->holes = [
            new Hole('__P0', 'name', ['validate', 'compile']),
        ];

        (new PatternRecognizer())->tag($cluster);

        $this->assertContains('strategy', $cluster->patternTags);
    }

    public function testCrudHandlerDetectedFromMemberName(): void
    {
        $cluster = new Cluster('TEST', $this->dummyMembers('findById'), 1.0, false);

        (new PatternRecognizer())->tag($cluster);

        $this->assertContains('crud-handler', $cluster->patternTags);
    }

    public function testControllerActionTagFromClassNameSuffix(): void
    {
        $blocks = $this->dummyMembers('show');
        foreach ($blocks as $b) {
            $b->class = 'PostController';
        }
        $cluster = new Cluster('TEST', $blocks, 1.0, false);
        (new PatternRecognizer())->tag($cluster);
        $this->assertContains('controller-action', $cluster->patternTags);
    }

    public function testControllerActionTagFromFilePath(): void
    {
        $blocks = $this->dummyMembers('show');
        foreach ($blocks as $b) {
            $b->file = '/var/www/app/Http/Controllers/PostsController.php';
        }
        $cluster = new Cluster('TEST', $blocks, 1.0, false);
        (new PatternRecognizer())->tag($cluster);
        $this->assertContains('controller-action', $cluster->patternTags);
    }

    public function testMigrationTagFromPathAndMemberName(): void
    {
        $blocks = $this->dummyMembers('up');
        foreach ($blocks as $b) {
            $b->file = '/app/database/migrations/2024_01_01_000000_create_users.php';
        }
        $cluster = new Cluster('TEST', $blocks, 1.0, false);
        (new PatternRecognizer())->tag($cluster);
        $this->assertContains('migration', $cluster->patternTags);
    }

    public function testRepositoryMethodTag(): void
    {
        $blocks = $this->dummyMembers('findById');
        foreach ($blocks as $b) {
            $b->class = 'UserRepository';
        }
        $cluster = new Cluster('TEST', $blocks, 1.0, false);
        (new PatternRecognizer())->tag($cluster);
        $this->assertContains('repository-method', $cluster->patternTags);
    }

    public function testEventListenerTag(): void
    {
        $blocks = $this->dummyMembers('handle');
        foreach ($blocks as $b) {
            $b->class = 'OrderShippedListener';
        }
        $cluster = new Cluster('TEST', $blocks, 1.0, false);
        (new PatternRecognizer())->tag($cluster);
        $this->assertContains('event-listener', $cluster->patternTags);
    }

    public function testServiceProviderTag(): void
    {
        $blocks = $this->dummyMembers('register');
        foreach ($blocks as $b) {
            $b->class = 'AppServiceProvider';
        }
        $cluster = new Cluster('TEST', $blocks, 1.0, false);
        (new PatternRecognizer())->tag($cluster);
        $this->assertContains('service-provider', $cluster->patternTags);
    }

    public function testEloquentModelTagFromNamespace(): void
    {
        $blocks = $this->dummyMembers('scopeActive');
        foreach ($blocks as $b) {
            $b->namespace = 'App\\Models';
            $b->class     = 'User';
        }
        $cluster = new Cluster('TEST', $blocks, 1.0, false);
        (new PatternRecognizer())->tag($cluster);
        $this->assertContains('eloquent-model', $cluster->patternTags);
    }

    public function testLoopMapTag(): void
    {
        $blocks = $this->blocksFromCode('<?php function f($items) { $out = []; foreach ($items as $i) { $out[] = strtoupper($i); } return $out; }');
        $cluster = new Cluster('TEST', [$blocks[0], $blocks[0]], 1.0, false);
        (new PatternRecognizer())->tag($cluster);
        $this->assertContains('loop-map', $cluster->patternTags);
    }

    public function testLoopFilterTag(): void
    {
        $blocks = $this->blocksFromCode('<?php function f($items) { foreach ($items as $i) { if (!$i->valid()) continue; do_thing($i); } }');
        $cluster = new Cluster('TEST', [$blocks[0], $blocks[0]], 1.0, false);
        (new PatternRecognizer())->tag($cluster);
        $this->assertContains('loop-filter', $cluster->patternTags);
    }

    public function testSqlQueryTag(): void
    {
        $blocks = $this->blocksFromCode('<?php function f($db) { return $db->query("SELECT * FROM users WHERE id = 1"); }');
        $cluster = new Cluster('TEST', [$blocks[0], $blocks[0]], 1.0, false);
        (new PatternRecognizer())->tag($cluster);
        $this->assertContains('sql-query', $cluster->patternTags);
    }

    public function testHttpCallTag(): void
    {
        $blocks = $this->blocksFromCode('<?php function fetch($http) { return $http->get("https://api.example.com/users", []); }');
        $cluster = new Cluster('TEST', [$blocks[0], $blocks[0]], 1.0, false);
        (new PatternRecognizer())->tag($cluster);
        $this->assertContains('http-call', $cluster->patternTags);
    }

    public function testErrorHandlerTag(): void
    {
        $blocks = $this->blocksFromCode('<?php function f() { try { do_thing(); } catch (\\Throwable $e) { $logger->error($e); } }');
        $cluster = new Cluster('TEST', [$blocks[0], $blocks[0]], 1.0, false);
        (new PatternRecognizer())->tag($cluster);
        $this->assertContains('error-handler', $cluster->patternTags);
    }

    public function testBuilderChainTag(): void
    {
        $blocks = $this->blocksFromCode('<?php function build() { return $b->setA(1)->setB(2)->setC(3)->build(); }');
        $cluster = new Cluster('TEST', [$blocks[0], $blocks[0]], 1.0, false);
        (new PatternRecognizer())->tag($cluster);
        $this->assertContains('builder-chain', $cluster->patternTags);
    }

    public function testContainerRegistrationTag(): void
    {
        $blocks = $this->blocksFromCode('<?php function register() { $this->bind(Foo::class, FooImpl::class); $this->bind(Bar::class, BarImpl::class); }');
        $cluster = new Cluster('TEST', [$blocks[0], $blocks[0]], 1.0, false);
        (new PatternRecognizer())->tag($cluster);
        $this->assertContains('container-registration', $cluster->patternTags);
    }

    // ---------------------------------------------------------------
    // output-021: tag honesty — evidence required, fail closed
    // ---------------------------------------------------------------

    public function testNullAstMemberReceivesNoSemanticTags(): void
    {
        // The lazy-AST case used to auto-yes container-registration from
        // the method name alone (and that is the only detector family
        // with a null-AST return-true path). Any AST-based tag on an
        // unloaded member is a lie; name-based heuristics may still fire.
        $blocks = $this->dummyMembers('register');
        foreach ($blocks as $b) {
            $b->ast = null;
        }
        $cluster = new Cluster('TEST', $blocks, 1.0, false);
        (new PatternRecognizer())->tag($cluster);
        $this->assertSame([], $cluster->patternTags);
    }

    public function testCrudHandlerRejectsSubstringVerbNames(): void
    {
        // thread() ⊃ "read", preselect() ⊃ "select", prefetch() ⊃ "fetch"
        // — bare substring matching tagged all three as crud handlers.
        $thread  = $this->blocksFromCode('<?php function thread() { return 1; }');
        $pre     = $this->blocksFromCode('<?php function preselect() { return 2; }');
        $pref    = $this->blocksFromCode('<?php function prefetch() { return 3; }');
        $cluster = new Cluster('TEST', [$thread[0], $pre[0], $pref[0]], 1.0, false);
        (new PatternRecognizer())->tag($cluster);
        $this->assertNotContains('crud-handler', $cluster->patternTags);
    }

    public function testCrudHandlerKeepsWholeSegmentVerbs(): void
    {
        foreach (['deleteUser', 'insert_row', 'Create', 'fetchMany'] as $name) {
            $blocks  = $this->blocksFromCode("<?php function {$name}() { return 1; }");
            $cluster = new Cluster('TEST', [$blocks[0], $blocks[0]], 1.0, false);
            (new PatternRecognizer())->tag($cluster);
            $this->assertContains('crud-handler', $cluster->patternTags,
                "segment-level CRUD verb '{$name}' must still tag");
        }
    }

    public function testEnglishProseNotTaggedSqlBuilder(): void
    {
        // "loaded from cache" carries the word FROM but no SQL statement
        // shape — the old anywhere-keyword arm tagged it sql-builder.
        $blocks  = $this->blocksFromCode('<?php function f($cache) { $m = "loaded from cache"; $cache->store($m); return $m; }');
        $cluster = new Cluster('TEST', [$blocks[0], $blocks[0]], 1.0, false);
        (new PatternRecognizer())->tag($cluster);
        $this->assertNotContains('sql-builder', $cluster->patternTags);
    }

    public function testSwitchWithNonUniformArmsNotTaggedStateMachine(): void
    {
        $blocks  = $this->blocksFromCode('<?php function h($s) { switch ($s) { case "a": doA(); doB(); break; case "b": exit(1); } }');
        $cluster = new Cluster('TEST', [$blocks[0], $blocks[0]], 1.0, false);
        (new PatternRecognizer())->tag($cluster);
        $this->assertNotContains('state-machine', $cluster->patternTags);
    }

    public function testSwitchWithDifferingCallArmsNotTaggedStateMachine(): void
    {
        // Uniform statement count, different methods → different shape.
        $blocks  = $this->blocksFromCode('<?php function h($s) { switch ($s) { case 1: sendA(); break; case 2: sendB(); break; } }');
        $cluster = new Cluster('TEST', [$blocks[0], $blocks[0]], 1.0, false);
        (new PatternRecognizer())->tag($cluster);
        $this->assertNotContains('state-machine', $cluster->patternTags);
    }

    public function testSwitchWithNonLiteralArmsNotTaggedStateMachine(): void
    {
        // Arms conditioned on call results, not state literals.
        $blocks  = $this->blocksFromCode('<?php function h($s) { switch ($s) { case checkA(): one(); break; case checkB(): one(); break; } }');
        $cluster = new Cluster('TEST', [$blocks[0], $blocks[0]], 1.0, false);
        (new PatternRecognizer())->tag($cluster);
        $this->assertNotContains('state-machine', $cluster->patternTags);
    }

    public function testUrlOnlyConfigBodyNotTaggedHttpCall(): void
    {
        // Example URL sitting in a config body while the only candidate
        // call (file_get_contents) reads a local path: the URL was never
        // an argument of the call, so this is not HTTP (output-021).
        $blocks  = $this->blocksFromCode('<?php function cfg() { $api = "https://api.example.com/v1"; return [$api, file_get_contents("/etc/defaults")]; }');
        $cluster = new Cluster('TEST', [$blocks[0], $blocks[0]], 1.0, false);
        (new PatternRecognizer())->tag($cluster);
        $this->assertNotContains('http-call', $cluster->patternTags);
    }

    public function testHttpCallRejectsVariableUrlArgument(): void
    {
        // $client->get($url) — verb call present, but the URL literal is
        // assigned elsewhere, not passed as the call's argument.
        $blocks  = $this->blocksFromCode('<?php function f($client) { $url = "https://example.com"; return $client->get($url); }');
        $cluster = new Cluster('TEST', [$blocks[0], $blocks[0]], 1.0, false);
        (new PatternRecognizer())->tag($cluster);
        $this->assertNotContains('http-call', $cluster->patternTags);
    }

    public function testHeaderDocblockMatchesTagEmissionInventory(): void
    {
        $ref  = new \ReflectionClass(PatternRecognizer::class);
        $doc  = (string)$ref->getDocComment();
        $tag  = $ref->getMethod('tag');
        $src  = implode('', array_slice(
            (array)file($ref->getFileName()),
            $tag->getStartLine() - 1,
            $tag->getEndLine() - $tag->getStartLine() + 1
        ));

        $this->assertNotFalse(preg_match_all("/tags\\[\\] = '([a-z][a-z-]*)'/", $src, $emitted));
        $this->assertNotEmpty($emitted[1]);
        // Inventory lines are " *   tag          — description"; fixed
        // 3-space indent keeps prose and continuation lines out.
        preg_match_all('/^ \*   ([a-z][a-z-]+) +—/m', $doc, $documented);

        $this->assertEqualsCanonicalizing(
            $emitted[1],
            $documented[1],
            'header docblock inventory must equal the tags tag() emits'
        );
    }

    // ---------------------------------------------------------------
    // output-064: per-tag detection scenarios (per CLAUDE.md mandate)
    // ---------------------------------------------------------------

    public function testSqlBuilderTagFromConcatAndQueryChain(): void
    {
        // The archetype: concatenated SQL feeding prepare/execute/fetch.
        $blocks = $this->blocksFromCode(
            '<?php function byName($db, $n) { $sql = "SELECT id FROM users WHERE name = " . $n; $stmt = $db->prepare($sql); $stmt->execute(); return $stmt->fetch(); }'
        );
        $cluster = new Cluster('TEST', [$blocks[0], $blocks[0]], 1.0, false);
        (new PatternRecognizer())->tag($cluster);
        $this->assertContains('sql-builder', $cluster->patternTags);
    }

    public function testSqlBuilderTagFromUppercaseSqlLiteral(): void
    {
        // No concat here — the anchored literal arm must carry it.
        $blocks = $this->blocksFromCode(
            '<?php function all($conn) { return $conn->queryAll("SELECT * FROM reports WHERE enabled = 1"); }'
        );
        $cluster = new Cluster('TEST', [$blocks[0], $blocks[0]], 1.0, false);
        (new PatternRecognizer())->tag($cluster);
        $this->assertContains('sql-builder', $cluster->patternTags);
    }

    public function testStateMachineTagFromUniformStateSwitch(): void
    {
        // Switch on a state whose arms share one body shape, varying
        // only by the state literals (the documented promise).
        $blocks = $this->blocksFromCode(
            '<?php function step($state) { switch ($state) { case "idle": $this->go("running"); break; case "running": $this->go("idle"); break; } }'
        );
        $cluster = new Cluster('TEST', [$blocks[0], $blocks[0]], 1.0, false);
        (new PatternRecognizer())->tag($cluster);
        $this->assertContains('state-machine', $cluster->patternTags);
    }

    public function testStateMachineTagFromConstMapSwitch(): void
    {
        // Class-constant state map; the default arm may differ in shape
        // (a catch-all is not a state).
        $blocks = $this->blocksFromCode(
            '<?php function step($s) { switch ($s) { case self::IDLE: return "wait"; case self::RUNNING: return "go"; default: return "bad"; } }'
        );
        $cluster = new Cluster('TEST', [$blocks[0], $blocks[0]], 1.0, false);
        (new PatternRecognizer())->tag($cluster);
        $this->assertContains('state-machine', $cluster->patternTags);
    }

    public function testStateMachineTagFromUniformMatchArms(): void
    {
        $blocks = $this->blocksFromCode(
            '<?php function rank($s) { return match ($s) { "idle" => 1, "running" => 2, default => 0 }; }'
        );
        $cluster = new Cluster('TEST', [$blocks[0], $blocks[0]], 1.0, false);
        (new PatternRecognizer())->tag($cluster);
        $this->assertContains('state-machine', $cluster->patternTags);
    }

    public function testQueryBuilderChainTag(): void
    {
        // Per-tag scenario for the query-builder entrypoint detector.
        $blocks = $this->blocksFromCode(
            '<?php function listAll($em) { $qb = $em->createQueryBuilder(); return $qb->select("u")->from("User", "u")->getQuery(); }'
        );
        $cluster = new Cluster('TEST', [$blocks[0], $blocks[0]], 1.0, false);
        (new PatternRecognizer())->tag($cluster);
        $this->assertContains('query-builder-chain', $cluster->patternTags);
    }

    /** @return list<\Phpdup\Extraction\Block> */
    private function blocksFromCode(string $code): array
    {
        $parser    = new AstParser();
        $extractor = new BlockExtractor(minSize: 1);
        $stmts = $parser->parseCode($code);
        $blocks = $extractor->extract('virtual.php', $stmts);
        $this->assertNotEmpty($blocks);
        return $blocks;
    }

    public function testDbOpTagAddedWhenClusterContainsDbReadCall(): void
    {
        $block = $this->blockWithDbCall('__DB_READ__', 'users');
        $cluster = new Cluster('TEST', [$block, $block], 1.0, false);
        (new PatternRecognizer())->tag($cluster);
        $this->assertContains('db-op', $cluster->patternTags);
    }

    public function testDbOpTagAddedWhenClusterContainsDbWriteCall(): void
    {
        $block = $this->blockWithDbCall('__DB_WRITE__', 'users');
        $cluster = new Cluster('TEST', [$block, $block], 1.0, false);
        (new PatternRecognizer())->tag($cluster);
        $this->assertContains('db-op', $cluster->patternTags);
    }

    public function testDbOpTagAddedWhenClusterContainsDbUpsertCall(): void
    {
        $block = $this->blockWithDbCall('__DB_UPSERT__', 'users');
        $cluster = new Cluster('TEST', [$block, $block], 1.0, false);
        (new PatternRecognizer())->tag($cluster);
        $this->assertContains('db-op', $cluster->patternTags);
    }

    public function testDbOpTagAbsentWhenClusterHasNoDbCalls(): void
    {
        $cluster = new Cluster('TEST', $this->dummyMembers(), 1.0, false);
        (new PatternRecognizer())->tag($cluster);
        $this->assertNotContains('db-op', $cluster->patternTags);
    }

    // ---------------------------------------------------------------
    // engine-057: trivial-accessor tag (DTO getter boilerplate)
    // ---------------------------------------------------------------

    public function testTrivialAccessorTagOnGetterCluster(): void
    {
        $blocks = $this->blocksFromCode('<?php function getName() { return $this->name; }');
        $cluster = new Cluster('TEST', [$blocks[0], $blocks[0]], 1.0, false);
        (new PatternRecognizer())->tag($cluster);
        $this->assertContains('trivial-accessor', $cluster->patternTags);
    }

    public function testTrivialAccessorTagOnArrowGetter(): void
    {
        // The arrow twin of the getter shape — the whole body IS the
        // property read, just expression-bodied.
        $blocks = $this->blocksFromCode(
            '<?php class Dto { public function mk() { return fn() => $this->name; } }'
        );
        $arrow = null;
        foreach ($blocks as $b) {
            if ($b->kind === 'arrow') {
                $arrow = $b;
                break;
            }
        }
        $this->assertNotNull($arrow, 'fixture must produce an arrow block');
        $cluster = new Cluster('TEST', [$arrow, $arrow], 1.0, false);
        (new PatternRecognizer())->tag($cluster);
        $this->assertContains('trivial-accessor', $cluster->patternTags);
    }

    public function testTrivialAccessorRejectsMethodCallBody(): void
    {
        // return $this->total() is a call, not a bare property read.
        $blocks = $this->blocksFromCode('<?php function compute() { return $this->total(); }');
        $cluster = new Cluster('TEST', [$blocks[0], $blocks[0]], 1.0, false);
        (new PatternRecognizer())->tag($cluster);
        $this->assertNotContains('trivial-accessor', $cluster->patternTags);
    }

    public function testTrivialAccessorRejectsMultiStatementBody(): void
    {
        // A read + a local + a return is not the one-statement boilerplate.
        $blocks = $this->blocksFromCode('<?php function getName() { $v = $this->name; return $v; }');
        $cluster = new Cluster('TEST', [$blocks[0], $blocks[0]], 1.0, false);
        (new PatternRecognizer())->tag($cluster);
        $this->assertNotContains('trivial-accessor', $cluster->patternTags);
    }

    public function testTrivialAccessorFailsClosedOnNullAst(): void
    {
        // output-021 law: an unloaded member AST is no evidence.
        $blocks = $this->blocksFromCode('<?php function getName() { return $this->name; }');
        foreach ($blocks as $b) {
            $b->ast = null;
        }
        $cluster = new Cluster('TEST', [$blocks[0], $blocks[0]], 1.0, false);
        (new PatternRecognizer())->tag($cluster);
        $this->assertNotContains('trivial-accessor', $cluster->patternTags);
    }

    // ---------------------------------------------------------------
    // output-017: short-circuit guard-sequence tag (AGENTS.md pattern-tag
    // law: every detector ships positive + negative behavior tests)
    // ---------------------------------------------------------------

    public function testValidationChainTagFromShortCircuitReturns(): void
    {
        // The return archetype: two guard ifs, each short-circuiting
        // the member with an early return.
        $blocks = $this->blocksFromCode(
            '<?php function check($u) { if ($u->name === "") return false; if ($u->age < 18) return false; return true; }'
        );
        $cluster = new Cluster('TEST', [$blocks[0], $blocks[0]], 1.0, false);
        (new PatternRecognizer())->tag($cluster);
        $this->assertContains('validation-chain', $cluster->patternTags);
    }

    public function testValidationChainTagFromShortCircuitThrows(): void
    {
        // The throw twin — PHP-Parser 5 has no Stmt\Throw_: each guard
        // body is a Stmt\Expression wrapping an Expr\Throw_ (AGENTS.md
        // gotcha), and the detector must accept that shape.
        $blocks = $this->blocksFromCode(
            '<?php function check($u) { if (!$u) throw new \DomainException("empty"); if ($u->blocked) throw new \RuntimeException("nope"); return true; }'
        );
        $cluster = new Cluster('TEST', [$blocks[0], $blocks[0]], 1.0, false);
        (new PatternRecognizer())->tag($cluster);
        $this->assertContains('validation-chain', $cluster->patternTags);
    }

    public function testValidationChainRejectsCallEndingUniformIfs(): void
    {
        // Uniform-length guard bodies that end in a call, not a
        // short-circuit: equal shape counts must not carry the tag —
        // only the last-statement arm separates the two.
        $blocks = $this->blocksFromCode(
            '<?php function audit($x) { if ($x > 1) { note($x); logA($x); } if ($x > 2) { note2($x); logB($x); } return 0; }'
        );
        $cluster = new Cluster('TEST', [$blocks[0], $blocks[0]], 1.0, false);
        (new PatternRecognizer())->tag($cluster);
        $this->assertNotContains('validation-chain', $cluster->patternTags);
    }

    // ---------------------------------------------------------------
    // output-S13: run-scoped facts memo (php-dup-finder-output-014) —
    // one collectFacts walk per member AST across tag() and
    // SolidAnalyzer, keyed by AST identity, reset per run.
    // ---------------------------------------------------------------

    public function testTagThenSolidAnalyzerWalksEachMemberAstOnce(): void
    {
        // Body mixes a persistence verb (query) and a side-effect verb
        // (notify) so violatesSrp actually reaches collectFacts; the
        // same member is listed twice so tag() itself would double-walk
        // without the memo.  Both arms are non-vacuous only because
        // the pre-memo walk counts are the documented 2 and 3.
        $blocks  = $this->blocksFromCode(
            '<?php function both($db, $bus) { $db->query("SELECT id FROM t"); $bus->notify($x); return 1; }'
        );
        $m       = $blocks[0];
        $this->assertNotNull($m->ast);
        $cluster = new Cluster('TEST', [$m, $m], 1.0, false);

        $recognizer = new PatternRecognizer(); // constructing opens a fresh window
        $this->assertSame(0, PatternRecognizer::factWalks(), 'constructor opens a zeroed window');

        $recognizer->tag($cluster);
        $this->assertSame(1, PatternRecognizer::factWalks(),
            'tag() walks the one distinct member AST once even though the member repeats (pre-memo: 2)');

        $findings = (new SolidAnalyzer())->analyze($cluster);
        $this->assertSame(1, PatternRecognizer::factWalks(),
            'SolidAnalyzer rides the memo: zero extra walks for ASTs tag() already collected (pre-memo: 2)');
        $codes = array_map(static fn (Finding $f): string => $f->code, $findings);
        $this->assertContains('srp-mixed-concerns', $codes,
            'guard: SRP really fired, so violatesSrp demonstrably reached collectFacts');
    }

    public function testDistinctMemberAstsNeverAlias(): void
    {
        // Identity keys: two DIFFERENT trees must stay two walks — the
        // memo may dedupe readers, never collide members.
        $a = $this->blocksFromCode('<?php function one($x) { return "one"; }');
        $b = $this->blocksFromCode('<?php function two($y) { $h->post("https://x.example/u"); return $y; }');
        $this->assertNotNull($a[0]->ast);
        $this->assertNotNull($b[0]->ast);
        $cluster = new Cluster('TEST', [$a[0], $b[0]], 1.0, false);

        $recognizer = new PatternRecognizer();
        $recognizer->tag($cluster);
        $this->assertSame(2, PatternRecognizer::factWalks(),
            'distinct member ASTs are distinct memo keys');
    }

    public function testOpenWindowServesTheIdenticalFactsInstance(): void
    {
        $blocks = $this->blocksFromCode('<?php function f($d) { $d->exec("DELETE FROM t"); return 1; }');
        $ast    = $blocks[0]->ast;
        $this->assertNotNull($ast);

        PatternRecognizer::beginRun();
        $first = PatternRecognizer::collectFacts($ast);
        $again = PatternRecognizer::collectFacts($ast);

        $this->assertSame($first, $again, 'same AST in-window serves the very same struct');
        $this->assertSame(1, PatternRecognizer::factWalks(), 'the second read never walked');
    }

    public function testBeginRunInvalidatesEveryStaleEntry(): void
    {
        // The watch-cycle law: a new run must NOT serve the previous
        // run's memo — and the recomputed facts must equal it value-
        // for-value (the memo is a cache, not a transform).
        $blocks = $this->blocksFromCode('<?php function f($d) { $d->exec("DELETE FROM t"); return 1; }');
        $ast    = $blocks[0]->ast;
        $this->assertNotNull($ast);

        PatternRecognizer::beginRun();
        $runOne = PatternRecognizer::collectFacts($ast);
        $this->assertSame(1, PatternRecognizer::factWalks());

        PatternRecognizer::beginRun();
        $this->assertSame(0, PatternRecognizer::factWalks(), 'beginRun zeroes the seam counter');
        $runTwo = PatternRecognizer::collectFacts($ast);
        $this->assertSame(1, PatternRecognizer::factWalks(),
            'the fresh window recomputes instead of leaking the old entry');
        $this->assertNotSame($runOne, $runTwo, 'no object survives the window swap');
        $this->assertSame($runOne->strings, $runTwo->strings, 'recomputed value-identical (strings)');
        $this->assertSame($runOne->methodNames(), $runTwo->methodNames(), 'recomputed value-identical (method names)');
        $this->assertSame($runOne->hasConcat, $runTwo->hasConcat, 'recomputed value-identical (concat flag)');
    }

    public function testReloadedAstObjectIsANewKeyNotTheOldFacts(): void
    {
        // Block::$ast is public-mutable; a lazy reload re-attaches a
        // DIFFERENT tree object (BlockAstLoader::resolve parses fresh).
        // The entry for the retired tree must never answer for its
        // replacement — even while both are alive in the same window.
        $old = $this->blocksFromCode('<?php function f() { return "one"; }')[0]->ast;
        $new = $this->blocksFromCode('<?php function f() { return "two"; }')[0]->ast;
        $this->assertNotNull($old);
        $this->assertNotNull($new);

        PatternRecognizer::beginRun();
        $factsOld = PatternRecognizer::collectFacts($old);
        $block    = $this->blocksFromCode('<?php function f() { return "one"; }')[0];
        $block->ast = $new; // the reload ride: same Block, different AST object

        $factsNew = PatternRecognizer::collectFacts($block->ast);
        $this->assertNotSame($factsOld, $factsNew, 'a replaced AST object is a new key');
        $this->assertSame(['one'], $factsOld->strings, 'retired tree keeps its own facts');
        $this->assertSame(['two'], $factsNew->strings, 'the live reload walks its own bytes');
    }

    // ---------------------------------------------------------------
    // output-S18: fixed vocabularies as str_contains/str_starts_with +
    // length-skip on the literal SQL scans (php-dup-finder-output-027)
    // ---------------------------------------------------------------

    public function testSqlBuilderTagsViaLowercasedSubstringRosters(): void
    {
        // The acceptance provider set for the substring arms: executeQuery
        // (Identifier name, verb at the tail), executed (verb INSIDE the
        // name — the substring-not-word-boundary law stays), and a
        // qualified \DBAL\Prepare function call (verb behind a namespace
        // separator). All must still tag sql-builder after the regex died.
        foreach ([
            'executeQuery' => '<?php function f($db, $p) { return $db->executeQuery("id = " . $p); }',
            'executed'     => '<?php function f($db, $p) { return $db->executed("id = " . $p); }',
            'DBAL\Prepare' => '<?php function g($p) { return \DBAL\Prepare("id = " . $p); }',
        ] as $label => $code) {
            $blocks  = $this->blocksFromCode($code);
            $cluster = new Cluster('TEST', [$blocks[0], $blocks[0]], 1.0, false);
            (new PatternRecognizer())->tag($cluster);
            $this->assertContains('sql-builder', $cluster->patternTags,
                "substring-arm name '{$label}' must still tag without the per-name regex");
        }
    }

    public function testSqlBuilderRejectsNamesCarryingNoVerbKeyword(): void
    {
        // Provider mirror: concat present, every call name verb-free, the
        // only literal shorter than the length guard — both arms silent.
        $blocks  = $this->blocksFromCode('<?php function f($db, $p) { return $db->retrieveAll("id = " . $p)->run(); }');
        $cluster = new Cluster('TEST', [$blocks[0], $blocks[0]], 1.0, false);
        (new PatternRecognizer())->tag($cluster);
        $this->assertNotContains('sql-builder', $cluster->patternTags);
    }

    public function testSqlBuilderLiteralArmTagsPureUppercaseStatementWithoutVerbCall(): void
    {
        // Pure second-arm pin: the call names carry NO keyword and there
        // is NO concat, so only the (still-regexed) literal scan can tag —
        // proving the length guard did not disable the character-class
        // arms for 6-byte-plus candidates.
        $blocks  = $this->blocksFromCode('<?php function all($conn) { return $conn->retrieve("SELECT id FROM users"); }');
        $cluster = new Cluster('TEST', [$blocks[0], $blocks[0]], 1.0, false);
        (new PatternRecognizer())->tag($cluster);
        $this->assertContains('sql-builder', $cluster->patternTags);
    }

    public function testSqlBuilderLengthGuardKeepsEveryVerdictAtTheBoundary(): void
    {
        // The guard must be a no-op on verdicts: "SELECT" is EXACTLY at
        // the 6-byte floor (regexes run, FROM/INTO table absent → no
        // sql-builder; but the anchored query scan matches it — old
        // behaviour at end-of-string). The rest are below the floor and
        // were never matchable by either regex anyway.
        $blocks  = $this->blocksFromCode('<?php function v() { return ["SELECT", "INTO a", "from", "selec"]; }');
        $cluster = new Cluster('TEST', [$blocks[0], $blocks[0]], 1.0, false);
        (new PatternRecognizer())->tag($cluster);
        $this->assertNotContains('sql-builder', $cluster->patternTags);
        $this->assertContains('sql-query', $cluster->patternTags,
            '"SELECT" at the length floor still tags the anchored scan (guard must not eat verdicts)');
    }

    public function testSqlQueryTagsAnchoredVerbAcrossCaseAndWhitespaceClass(): void
    {
        // Faithful replacement of /^\s*(...)\b/i: PCRE's ASCII \s byte
        // class (space, \t, \n, \r, \v, \f) and case-insensitive leading
        // verb, with end-of-string acting as the word boundary.
        foreach ([
            'full \\s class + lowercase' => '<?php function f() { return " \t\n\r\x0B select id"; }',
            'form feed is \\s'           => '<?php function f() { return "\x0C SELECT 1"; }',
            'verb at end-of-string'     => '<?php function f() { return "REPLACE"; }',
        ] as $label => $code) {
            $blocks  = $this->blocksFromCode($code);
            $cluster = new Cluster('TEST', [$blocks[0], $blocks[0]], 1.0, false);
            (new PatternRecognizer())->tag($cluster);
            $this->assertContains('sql-query', $cluster->patternTags,
                "anchored verb must still tag via the str idiom ({$label})");
        }
    }

    public function testSqlQueryKeepsTheWordBoundaryGuard(): void
    {
        // Anti-vacuity for the \b replacement: a naive str_starts_with
        // without the identifier-byte guard would over-tag all three.
        // "DELETES FROM t" is the hardest case — prose verb + a real
        // FROM clause, yet the anchored scan only ever saw DELETE\b.
        foreach ([
            'SELECTED_BY'   => '<?php function f() { return "SELECTED_BY"; }',
            'DELETES FROM t'=> '<?php function f() { return "DELETES FROM t"; }',
            'deleteX'       => '<?php function f() { return "deleteX"; }',
        ] as $label => $code) {
            $blocks  = $this->blocksFromCode($code);
            $cluster = new Cluster('TEST', [$blocks[0], $blocks[0]], 1.0, false);
            (new PatternRecognizer())->tag($cluster);
            $this->assertNotContains('sql-query', $cluster->patternTags,
                "verb glued to an identifier byte must NOT tag ({$label})");
        }
    }

    public function testSqlQueryRejectsNulLeadOutsideTheWhitespaceClass(): void
    {
        // NUL is NOT in PCRE's \s, so the old ^\s* could never skip it —
        // and an implementation using plain ltrim (whose default class
        // DOES include NUL) would over-tag here. The strspn set matches
        // the regex byte for byte.
        $blocks  = $this->blocksFromCode('<?php function f() { return "\0 SELECT x"; }');
        $cluster = new Cluster('TEST', [$blocks[0], $blocks[0]], 1.0, false);
        (new PatternRecognizer())->tag($cluster);
        $this->assertNotContains('sql-query', $cluster->patternTags);
    }

    public function testFactsCarryPrecomputedLowercasedNameRostersInsideTheMemo(): void
    {
        // The output-S18 location law: lowercasing lives in the facts
        // pipeline (computeFacts, one pass per AST) — not per detector
        // call. Rosters mirror the detectors' filters exactly: dynamic
        // ($dyn) call names never enter them, qualified function names
        // keep their separators, document order is preserved.
        $code  = '<?php function f($db, $o, $dyn) { $db->ExecuteQuery("x"); \DBAL\Prepare("y"); $o->$dyn->Chained(); }';
        $stmts = (new AstParser())->parseCode($code);

        PatternRecognizer::beginRun();
        $facts = PatternRecognizer::collectFacts($stmts[0]);
        $this->assertSame(1, PatternRecognizer::factWalks(),
            'one walk computed every roster the detectors will read');
        $this->assertSame(['executequery', 'chained'], $facts->lowerMethodNames);
        $this->assertSame(['dbal\prepare'], $facts->lowerFuncNames);
        // methodNames() is now the accessor over the stored roster —
        // value-identical to the old per-call hand-rolled computation.
        $this->assertSame($facts->lowerMethodNames, $facts->methodNames());
    }

    public function testHttpCallIdiomStillDrivesTheVocabularyPrefixScan(): void
    {
        // The model idiom this step copies stays green on both arms
        // (verb MethodCall and curl_ FuncCall prefixes).
        $blocks  = $this->blocksFromCode('<?php function f($c) { return $c->post("https://api.example/v1"); }');
        $cluster = new Cluster('TEST', [$blocks[0], $blocks[0]], 1.0, false);
        (new PatternRecognizer())->tag($cluster);
        $this->assertContains('http-call', $cluster->patternTags);
    }

    private function blockWithDbCall(string $funcName, string $table): Block
    {
        $syntheticCall = new FuncCall(
            new Name($funcName),
            [new Arg(new String_($table))]
        );
        $syntheticCall->setAttribute('phpdup.dbOp', 'db.' . strtolower(substr($funcName, 5, -2)));

        $function = new Node\Stmt\Function_('testFunc', [
            'stmts' => [new Node\Stmt\Return_($syntheticCall)],
        ]);

        $block = new Block(
            file: 'test.php',
            range: new LineRange(1, 3),
            kind: 'function',
            namespace: null,
            class: null,
            name: 'testFunc',
            ast: $function,
        );
        $block->canonical = $function;

        return $block;
    }

    /** @return list<Block> */
    private function dummyMembers(string $name = 'someMethod'): array
    {
        // Build two real Block instances with parsed ASTs so PatternRecognizer's
        // NodeFinder-based AST detectors can run safely without nulling out.
        $parser    = new AstParser();
        $extractor = new BlockExtractor(minSize: 1);
        $stmts     = $parser->parseCode("<?php function {$name}() { return 1; }");
        $blocks    = $extractor->extract('virtual.php', $stmts);
        $this->assertNotEmpty($blocks);
        return [$blocks[0], $blocks[0]];
    }
}
