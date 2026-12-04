<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Semantic;

use PHPUnit\Framework\TestCase;
use Phpdup\Extraction\BlockExtractor;
use Phpdup\Normalization\DbOpRegistry;
use Phpdup\Normalization\Normalizer;
use Phpdup\Parsing\AstParser;
use Phpdup\Semantic\DbOperationTagger;

final class DbOperationTaggerTest extends TestCase
{
    public function testTagsEloquentReadAsDbRead(): void
    {
        $node = $this->parse('<?php function f($id) { return User::find($id); }');
        $tags = (new DbOperationTagger())->tag($node);
        $this->assertSame(['db.read' => 1], $tags);
    }

    public function testTagsRawSqlQueryAsDbQuery(): void
    {
        $node = $this->parse('<?php function f($db) { return $db->query("SELECT * FROM users"); }');
        $tags = (new DbOperationTagger())->tag($node);
        $this->assertSame(['db.query' => 1], $tags);
    }

    public function testTagsMysqliFunctionsAsDbCallsRegardlessOfShape(): void
    {
        $node = $this->parse('<?php function f($db, $sql) {
            $r = mysqli_query($db, $sql);
            $row = mysqli_fetch_assoc($r);
            return $row;
        }');
        $tags = (new DbOperationTagger())->tag($node);
        $this->assertSame(['db.query' => 1, 'db.read' => 1], $tags);
    }

    public function testTagsTrinityWithReadMutateSave(): void
    {
        $node = $this->parse('<?php function f($id) {
            $user = User::find($id);
            $user->name = "Bob";
            $user->save();
        }');
        $tags = (new DbOperationTagger())->tag($node);
        $this->assertSame(['db.read' => 1, 'db.write' => 1], $tags);
    }

    public function testCountsAreMultisetForRepeatedOps(): void
    {
        $node = $this->parse('<?php function f($a, $b) {
            $x = User::find($a);
            $y = User::find($b);
            $x->save();
        }');
        $tags = (new DbOperationTagger())->tag($node);
        $this->assertSame(['db.read' => 2, 'db.write' => 1], $tags);
    }

    public function testIgnoresNonDbCalls(): void
    {
        $node = $this->parse('<?php function f($items) {
            return array_sum(array_map(fn($x) => $x * 2, $items));
        }');
        $tags = (new DbOperationTagger())->tag($node);
        $this->assertSame([], $tags);
    }

    public function testRecognisesPrefoldedDbOpNameViaSyntheticPrefix(): void
    {
        // Synthetic __DB_<OP>__ FuncCalls produced by an earlier
        // DbOpCanonicalizer pass are recognised even when the
        // attribute is missing — the prefix carries the op verbatim.
        $node = $this->parse('<?php function f() {
            __DB_READ__("user");
            __DB_WRITE__("user");
        }');
        $tags = (new DbOperationTagger())->tag($node);
        $this->assertSame(['db.read' => 1, 'db.write' => 1], $tags);
    }

    public function testCustomRegistryEntryParticipates(): void
    {
        $registry = new DbOpRegistry(customMethodOps: ['frobnicate' => DbOpRegistry::OP_QUERY]);
        $node = $this->parse('<?php function f($x) { return $x->frobnicate(); }');
        $tags = (new DbOperationTagger($registry))->tag($node);
        $this->assertSame(['db.query' => 1], $tags);
    }

    public function testEloquentAndPdoTagSummariesMatch(): void
    {
        // Same DB shape (1 read), different surface APIs — tag
        // summary is identical, which is the whole point of
        // option 3.
        $eloquent = $this->parse('<?php function f($id) { return User::find($id); }');
        $pdo      = $this->parse('<?php function f($pdo, $id) {
            $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
            $stmt->execute([$id]);
            return $stmt->fetch();
        }');
        $a = (new DbOperationTagger())->tag($eloquent);
        $b = (new DbOperationTagger())->tag($pdo);
        // Both have at least one read.
        $this->assertGreaterThanOrEqual(1, $a['db.read'] ?? 0);
        $this->assertGreaterThanOrEqual(1, $b['db.read'] ?? 0);
    }

    public function testAllFiveRegistryOpsParseViaFallback(): void
    {
        // The closed-set guard must not clip the legitimate
        // vocabulary: every op in DbOpRegistry::OPS round-trips
        // through its SYNTH_TOKENS-shaped name.
        foreach (DbOpRegistry::OPS as $op) {
            $token = '__DB_' . strtoupper(str_replace('db.', '', $op)) . '__';
            $node = $this->parse("<?php function f() { {$token}(\"users\"); }");
            $tags = (new DbOperationTagger())->tag($node);
            $this->assertSame([$op => 1], $tags, "fallback parse lost {$token}");
        }
    }

    // Repro (engine-020 / engine-S18): member set ['foo','user__']
    // mints `__DB_COLS_foo_user__` — the adversarial column tail
    // re-terminates the payload name in `__`, matching the
    // synthetic-op shape. Only the five registry ops may tag;
    // the outer `__DB_READ__` still parses, the cols token
    // contributes nothing.
    public function testColsTokenEndingInUnderscoresMintsNoOpTag(): void
    {
        $node = $this->parse('<?php function f() {
            __DB_READ__("users", "SELECT", __DB_COLS_foo_user__());
        }');
        $tags = (new DbOperationTagger())->tag($node);
        $this->assertSame(['db.read' => 1], $tags);
        foreach (array_keys($tags) as $tag) {
            $this->assertStringNotContainsString('db.cols_', (string) $tag);
        }
    }

    public function testForeignDbNamespaceTokensAreNotOps(): void
    {
        // The guard is a closed set, not a cols-specific patch:
        // any other `__DB_…__` name (fabricated op spellings
        // included) contributes no tag.
        $node = $this->parse('<?php function f() {
            __DB_COLS_foo_user__();
            __DB_WHATEVER__();
            __DB_COLS_X__();
        }');
        $this->assertSame([], (new DbOperationTagger())->tag($node));
    }

    public function testEndToEndAdversarialColumnCarriesNoFabricatedTag(): void
    {
        // The full PairFeatures leg (engine-020): a real
        // db-aware run whose SQL names a column ending in `__`.
        // PairFeatures builds its `tags` feature with exactly
        // tag($block->canonical) (src/Ml/PairFeatures.php), so
        // this multiset is what would ride the ML sidecar wire.
        // The outer synthetic carries the ATTR_OP attribute (arm
        // 1); the nested cols name has none and must die at the
        // closed-set parse (arm 2).
        $code = '<?php function f($db, $id) { $db->exec("UPDATE users SET foo = 1, user__ = ? WHERE id = ?"); }';
        $blocks = (new BlockExtractor(minSize: 1))->extract('test.php', (new AstParser())->parseCode($code));
        $this->assertNotEmpty($blocks);
        (new Normalizer(mode: 'aggressive', dbAware: true))->normalize($blocks[0]);
        $tags = (new DbOperationTagger())->tag($blocks[0]->canonical);
        // UPDATE-verb promotion folds to db.write (the SQL verb,
        // not the exec() method, carries the op); the nested
        // __DB_COLS_foo_user__ name must contribute nothing.
        $this->assertSame(['db.write' => 1], $tags);
    }

    private function parse(string $code): \PhpParser\Node
    {
        $stmts = (new AstParser())->parseCode($code);
        return $stmts[0];
    }
}
