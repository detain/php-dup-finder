<?php
declare(strict_types=1);

namespace Phpdup\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Phpdup\Scanning\FileScanner;

/**
 * once-S17 (php-dup-finder-once-039): fail-closed dialect parity corpus for
 * the segment-safe glob matcher FileScanner carries as a hand-ported copy of
 * sugar-ignore's fail-closed engine.
 *
 * The finding: the port's dialect table (FileScanner::globToRegex docblock)
 * is hand-synced from upstream sugar-ignore, which is NOT a composer
 * dependency — nothing in CI ever ran a corpus against the real library, so
 * drift in this security-critical deny-path (a lost rule = scanning what
 * should be excluded) went unprovable. Option (a) of the plan (depend on
 * sugar-ignore hash-pinned) is composer territory reserved for the owner;
 * this is option (b), which ships repo-clean:
 *
 *  1. FROZEN TIER (always runs, CI included): every expected verdict below
 *     was minted by running the pair through the UPSTREAM matcher
 *     (SugarCraft\Ignore\Pattern::parse + pcreMatch) at sugarcraft commit
 *     {@see self::UPSTREAM_SYNC_HASH}; the committed column is upstream's
 *     fingerprint, and the local ported matcher must reproduce it on every
 *     pair. A change to either engine's language lands as a red pin, never a
 *     silent drift.
 *  2. LIVE TIER (runs wherever the upstream source is reachable — developer
 *     checkouts via the default path or {@see self::UPSTREAM_SRC_ENV}, and
 *     automatically through vendor/ if the owner ever lands option (a)): the
 *     same corpus re-executes on BOTH engines side by side, so a change to
 *     upstream past the sync hash is caught by the ledger/frozen columns,
 *     and a change to phpdup is caught even against a moved upstream.
 *
 * The parity domain is deliberate: the exclude channel frames every pattern
 * on the scan-root-relative path (FileScanner class docblock), while
 * upstream Pattern carries the .gitignore rule frame (a slash-free pattern
 * implicitly matches at any depth via the DIRS prefix). The frames coincide
 * exactly on patterns containing an interior '/' — plus the bare `**` spellings
 * whose prefix is vacuous — so the shared tier holds only those. Where the
 * port INTENTIONALLY diverges (the documented dialect-table decisions), the
 * divergence ledger pins BOTH engines' verdicts side by side: those rows are
 * the port's answered "what did we change and why is the local answer the
 * one phpdup wants", and the live tier re-checks upstream's half of them too.
 *
 * Teeth: {@see reviews/exec/once-S17.impl.md} carries the mutation proof —
 * flipping any segment-safe emit in FileScanner::regexFor (TOKEN_STAR,
 * TOKEN_ONE, TOKEN_SEG) turns the frozen tier red. The naive `.*`-for-`*`
 * port (the item-5.2 over-match this dialect was born from) is exactly the
 * wrong answer the trap pairs pin.
 */
final class IgnoreDialectParityTest extends TestCase
{
    /** sugar-ignore source bytes the frozen expected columns were minted against. */
    private const UPSTREAM_SYNC_HASH = 'e5edb7c65af3013a6bae88e5ed172e1002cf075f';

    /** Optional override pointing at a sugar-ignore src/ directory. */
    private const UPSTREAM_SRC_ENV = 'PHPDUP_SUGAR_IGNORE_SRC';

    /** Candidate upstream source locations, tried in order. */
    private const UPSTREAM_SRC_CANDIDATES = [
        '/home/sites/sugarcraft/sugar-ignore/src',
        __DIR__ . '/../../vendor/sugarcraft/sugar-ignore/src',
    ];

    /**
     * Shared-domain pairs: (pattern, subject, verdict) where upstream and the
     * ported matcher agree by design. Verdicts are the upstream-minted
     * column (probe at the sync hash); the local tier re-derives them here.
     *
     * @return array<string, list<array{string, bool}>> pattern => list<[subject, excluded]>
     */
    public static function parityCorpus(): array
    {
        return [
            // The shipped vendor prune: SEG + trailing ANY, every historically
            // pinned shape, incl. the PCRE trailing-"$"-before-final-\n quirk
            // both engines share.
            '**/vendor/**' => [
                ['vendor/x.php', true],
                ['a/b/vendor/c/d.php', true],
                ['vendor/', true],
                ['vendor', false],
                ['myvendor/x.php', false],
                ['notvendor/x.php', false],
                ['a/b/vendorlib/y.php', false],
                ["vendor/x.php\n", true],
            ],
            // Segment-safety trap family: `*` must never cross a '/'.
            'src/*.php' => [
                ['src/a.php', true],
                ['src/x.php', true],
                ['src/a/b.php', false],
                ['src/a.txt', false],
                ['a/src/x.php', false],
                ['src/', false],
                ['src/.php', true],
                ["src/a.php\n", true],
            ],
            // Mid-path `**/`: zero-or-more WHOLE segments, never a suffix jump.
            'docs/**/x.php' => [
                ['docs/x.php', true],
                ['docs/a/x.php', true],
                ['docs/a/b/x.php', true],
                ['a/docs/x.php', false],
                ['docs', false],
                ['docs/x/phpx', false],
                ['docs/a/b', false],
            ],
            // Intra-segment star shapes, incl. the subsumption fact: `*`
            // matching a run of segment bytes also matches a literal '*'.
            'a*b/c' => [
                ['ab/c', true],
                ['axxxb/c', true],
                ['axb/c', true],
                ['a/x/b', false],
                ['a*b/c', true],
            ],
            // `?` is exactly one non-separator byte.
            'a/b?c' => [
                ['a/bxc', true],
                ['a/bc', false],
                ['a/b/c', false],
            ],
            // '.' and '/' are literals; nothing implicit.
            'test.php/x' => [
                ['test.php/x', true],
                ['testxphp/x', false],
                ['test/php/x', false],
            ],
            // '#' is the regex delimiter: both compilers quote it.
            'src/#tag.php' => [
                ['src/#tag.php', true],
                ['src/#tagxphp', false],
            ],
            // Leading-slash spelling means the same path in both engines.
            '/vendor/**' => [
                ['vendor/x.php', true],
                ['myvendor/x.php', false],
                ['a/vendor/x.php', false],
            ],
            // Runs of leading slashes collapse identically.
            '//build' => [
                ['build', true],
                ['build/x', false],
                ['a/build', false],
            ],
            // Trailing `**` means "everything below", with the empty-tail
            // reading that puts the directory itself under the rule.
            'cache/**' => [
                ['cache/a', true],
                ['cache/a/b', true],
                ['cache/', true],
                ['cache', false],
                ['cachex/a', false],
            ],
            // Star-run folding: `***` behaves as trailing `**`.
            'src/***' => [
                ['src/a/b.php', true],
                ['src/', true],
                ['src', false],
                ['notsrc/a', false],
            ],
            // SEG followed by STAR: the group's name may be empty, the star
            // may be empty, the path below may be one segment deep.
            'src/**/*' => [
                ['src/', true],
                ['src/a', true],
                ['src/a/', true],
                ['src/a/b', true],
                ['src', false],
            ],
            // Leading `**/` is any-depth by segments; the tail stays a
            // single-segment pattern.
            '**/*.php' => [
                ['a.php', true],
                ['x/y.php', true],
                ['myvendor/x.php', true],
                ['vendor/y.txt', false],
                ['x/y.phpx', false],
                ['a.ph', false],
            ],
            'src/**' => [
                ['src/a.php', true],
                ['src/a/b/c.php', true],
                ['src', false],
                ['notsrc/a', false],
            ],
            // The degenerate universal pattern compiles to the full language
            // in both engines (phpdup: trailing ANY; upstream: DIRS+GLOBSTAR).
            '**' => [
                ['a', true],
                ['a/b', true],
                ['anything/here', true],
            ],
            // Two crossing wildcards: local routes this to the automaton
            // (backtracksSafely false), upstream's PCRE leg answers directly
            // — the corpus pins that the two languages are the same anyway.
            'a/**/b/**/c' => [
                ['a/b/c', true],
                ['a/x/b/y/c', true],
                ['a/x/b/c', true],
                ['ax/b/c', false],
                ['a/x/y/b', false],
            ],
        ];
    }

    /**
     * Documented divergences: [pattern, subject, localVerdict, upstreamVerdict].
     * The local half of every pair is pinned in CI; the upstream half is
     * re-checked by the live tier. Each row is a deliberate dialect-table
     * decision, cited to the FileScanner comment that states it.
     *
     * @return list<array{string, string, bool, bool}>
     */
    public static function divergenceLedger(): array
    {
        return [
            // D1 — a `**` not on a segment boundary degenerates to `*` in the
            // local dialect (globstar convention, FileScanner::globToRegex
            // table); upstream reads it as a crossing GLOBSTAR.
            ['src/**.php', 'src/a.php', true, true],
            ['src/**.php', 'src/a/b.php', false, true],
            // D2 — local SEG compiles `(?:[^/]*/)*` (empty segment names
            // allowed, the language-preservation clause of shell-030 cited at
            // FileScanner::automatonMatch); upstream DIRS is `(?:[^/]+/)*`.
            ['**/x', 'x', true, true],
            ['**/x', 'a/x', true, true],
            ['**/x', '/x', true, false],
            ['**/x', 'a//x', true, false],
            // D3 — frame, not language: the exclude channel is scan-root
            // relative (FileScanner class docblock), gitignore rules get the
            // implicit any-depth DIRS prefix. Basename-at-any-depth lives in
            // the local .gitignore channel instead (tokenizeGitignore).
            ['*.php', 'a.php', true, true],
            ['*.php', 'deep/a.php', false, true],
            // D4 — the exclude dialect consumes no backslash escapes; a
            // pattern `\` is first canonicalized to '/' (once-044), where
            // upstream's Pattern unescapes the escaped byte as a literal.
            ['a\*b/c', 'a*b/c', false, true],
            ['a\*b/c', 'a/b/c', true, false],
            // D5 — bracket classes exist in the local .gitignore channel
            // (TOKEN_CLASS), not in the exclude glob compiler, which treats
            // '[' as a literal byte (gitignore(5) fnmatch posture stays
            // frame-local).
            ['x/[ab]/y', 'x/a/y', false, true],
            ['x/[ab]/y', 'x/[ab]/y', true, false],
        ];
    }

    /**
     * The trap pairs a naive `.*`-for-every-star port would answer TRUE for.
     * They must appear in the frozen corpus with their false verdicts — the
     * item-5.2 over-match may never silently come back.
     *
     * @return list<array{string, string}>
     */
    public static function segmentSafetyTrapPairs(): array
    {
        return [
            ['src/*.php', 'src/a/b.php'],
            ['**/vendor/**', 'myvendor/x.php'],
            ['a*b/c', 'a/x/b'],
            ['a/b?c', 'a/b/c'],
        ];
    }

    /**
     * Frozen tier: every shared-domain verdict, as upstream answered it at
     * the sync hash, must come out of the local ported matcher — through the
     * production entry point (constructor compile + isExcluded), with the
     * fail-closed note channel provably empty (an undecidable pattern would
     * "pass" a true-expectation row silently; that is not allowed here).
     */
    public function testFrozenParityCorpusPassesThePortedMatcher(): void
    {
        $drift = [];
        foreach (self::parityCorpus() as $glob => $cases) {
            $scanner = new FileScanner([$glob], warnOnSkip: false);
            foreach ($cases as [$subject, $expected]) {
                $actual = $scanner->isExcluded($subject);
                if ($actual !== $expected) {
                    $drift[] = sprintf(
                        '%s vs %s: local %s, corpus (upstream@%s) %s',
                        $glob,
                        str_replace("\n", '\n', $subject),
                        var_export($actual, true),
                        substr(self::UPSTREAM_SYNC_HASH, 0, 7),
                        var_export($expected, true)
                    );
                }
            }
            $this->assertSame([], $scanner->skipNotes(), "no pattern in the parity corpus may resolve fail-closed: {$glob}");
        }
        $this->assertSame([], $drift, "dialect drift against the minted upstream corpus:\n" . implode("\n", $drift));
    }

    /**
     * Divergence ledger, local half: every deliberate deviation is pinned as
     * the answer phpdup WANTS (not merely the answer it gives), so an
     * accidental re-sync toward upstream semantics is as loudly red as an
     * accidental drift away from it.
     */
    public function testDivergenceLedgerPinsLocalSemantics(): void
    {
        foreach (self::divergenceLedger() as [$glob, $subject, $local, $upstream]) {
            $scanner = new FileScanner([$glob], warnOnSkip: false);
            $this->assertSame(
                $local,
                $scanner->isExcluded($subject),
                sprintf('ledger row %s vs %s (upstream answers %s)', $glob, str_replace("\n", '\n', $subject), var_export($upstream, true))
            );
            $this->assertSame([], $scanner->skipNotes(), "ledger pattern must stay decidable: {$glob}");
        }
    }

    /**
     * Fail-closed hygiene of the corpus itself: sizes, verdict balance, and
     * the mandatory trap pairs. An emptied or inverted table must never ride
     * green — including a provider that loads but hands back [].
     */
    public function testCorpusIsNonVacuous(): void
    {
        $shared = self::parityCorpus();
        $this->assertNotEmpty($shared, 'parity corpus provider came back empty');

        $pairs = 0;
        $trueVerdicts = 0;
        $index = [];
        foreach ($shared as $glob => $cases) {
            foreach ($cases as $case) {
                $pairs++;
                if ($case[1]) {
                    $trueVerdicts++;
                }
                $index[$glob . "\0" . $case[0]] = $case[1];
            }
        }
        $falseVerdicts = $pairs - $trueVerdicts;
        $this->assertGreaterThanOrEqual(70, $pairs, 'parity corpus must keep every hand-synced edge case');
        $this->assertGreaterThanOrEqual(40, $trueVerdicts, 'a column drained of hits proves nothing');
        $this->assertGreaterThanOrEqual(25, $falseVerdicts, 'a column drained of misses hides over-match');

        $ledger = self::divergenceLedger();
        $this->assertGreaterThanOrEqual(10, $ledger, 'every documented deviation stays on the ledger');

        foreach (self::segmentSafetyTrapPairs() as [$glob, $subject]) {
            $key = $glob . "\0" . $subject;
            $this->assertArrayHasKey($key, $index, "segment-safety trap {$glob} vs {$subject} left the corpus");
            $this->assertFalse($index[$key], "trap {$glob} vs {$subject} must stay a NON-match verdict");
        }

        // A wrong-answer mutation story (acceptance 2, mutation evidence in
        // once-S17.impl.md): every corpus pattern must be exercised by at
        // least one row, so flipping any rule in regexFor lands on a pair.
        $this->assertSame(count($shared), count(array_filter($shared, static fn (array $cases): bool => $cases !== [])));
    }

    /**
     * Live tier: wherever sugar-ignore's source is reachable, run the SAME
     * corpus through the real library and compare against both committed
     * columns — upstream-vs-corpus keeps the sync honest (moved upstream =
     * red ledger), upstream-vs-local keeps the port honest (drifted port =
     * red even if a re-sync tried to bless it).
     */
    public function testCrossExecutesAgainstUpstreamMatcherWhenReachable(): void
    {
        $patternClass = self::loadUpstreamMatcher();
        if ($patternClass === null) {
            $this->markTestSkipped(
                'sugar-ignore source not reachable (set ' . self::UPSTREAM_SRC_ENV .
                ' or land the pinned dependency — option (a)); the frozen tiers still guard the port.'
            );
        }

        /** @var class-string<\SugarCraft\Ignore\Pattern> $patternClass */
        $upstreamOf = static function (string $glob, string $subject) use ($patternClass): bool {
            $rule = $patternClass::parse($glob);
            self::assertNotNull($rule, "upstream rejected corpus pattern {$glob}");
            $verdict = $rule->pcreMatch($subject);
            self::assertNotNull($verdict, "upstream PCRE could not decide {$glob} vs {$subject}");
            return $verdict;
        };

        $drift = [];
        foreach (self::parityCorpus() as $glob => $cases) {
            $scanner = new FileScanner([$glob], warnOnSkip: false);
            foreach ($cases as [$subject, $expected]) {
                $upstream = $upstreamOf($glob, $subject);
                if ($upstream !== $expected) {
                    $drift[] = sprintf('corpus vs upstream: %s vs %s = %s, synced %s', $glob, $subject, var_export($upstream, true), var_export($expected, true));
                }
                $local = $scanner->isExcluded($subject);
                if ($local !== $upstream) {
                    $drift[] = sprintf('local vs upstream: %s vs %s = %s / %s', $glob, $subject, var_export($local, true), var_export($upstream, true));
                }
            }
        }
        foreach (self::divergenceLedger() as [$glob, $subject, $localWant, $upstreamWant]) {
            $upstream = $upstreamOf($glob, $subject);
            if ($upstream !== $upstreamWant) {
                $drift[] = sprintf('upstream moved a ledger row: %s vs %s = %s, synced %s', $glob, $subject, var_export($upstream, true), var_export($upstreamWant, true));
            }
            $local = (new FileScanner([$glob], warnOnSkip: false))->isExcluded($subject);
            if ($local !== $localWant) {
                $drift[] = sprintf('local moved a ledger row: %s vs %s = %s, want %s', $glob, $subject, var_export($local, true), var_export($localWant, true));
            }
        }
        $this->assertSame([], $drift, "parity tier drift:\n" . implode("\n", $drift));
    }

    /**
     * Load the upstream matcher class when its source is on disk; null when
     * it is not (plain CI). Requires exactly the two self-contained files
     * (Token is a dep-free enum holder; Pattern depends on nothing else).
     *
     * @return ?class-string<\SugarCraft\Ignore\Pattern>
     */
    private static function loadUpstreamMatcher(): ?string
    {
        $candidates = self::UPSTREAM_SRC_CANDIDATES;
        $env = getenv(self::UPSTREAM_SRC_ENV);
        if (is_string($env) && $env !== '') {
            array_unshift($candidates, rtrim($env, '/'));
        }
        foreach ($candidates as $dir) {
            $token = $dir . '/Token.php';
            $pattern = $dir . '/Pattern.php';
            if (is_file($token) && is_file($pattern) && is_readable($token) && is_readable($pattern)) {
                require_once $token;
                require_once $pattern;
                return \SugarCraft\Ignore\Pattern::class;
            }
        }
        return null;
    }
}
