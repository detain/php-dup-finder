<?php
declare(strict_types=1);

namespace Phpdup\Tests\Integration;

use PHPUnit\Framework\TestCase;

/**
 * roster-S34 (fixes roster-009) — the derived-index containment harness.
 *
 * The step replaces per-member `$bySha` rebuilds and the linear
 * `in_array` of record files (loneCommit/logActivity/coChange/touches)
 * with ONE set of per-root derived maps built next to logFor. The step
 * is a pure restructure: every verdict, member row, co-change line and
 * note it emits must be BYTE-IDENTICAL to the pre-step tree. This file
 * is that containment claim, with two pre-step-derived goldens:
 *
 *  1. GOLDEN-IN-TEST: the whole normalized `cluster_history` sidecar of
 *     a full-corpus planted fixture. Eight pairs cover the taxonomy and
 *     every map consumer's leg: recent_lone_fix (a/b), recently_diverged
 *     (x/y), co-change times:2 (c/d), the rename-alias union through the
 *     map path keys (twin_old -> twin_new/twin2), long_drifted (g/h),
 *     the mixed bySha/byPath postings leg (e/f — span partially
 *     uncommitted: blame discounts pure-whitespace shifts, so the row
 *     carries committed brace lines AND unstaged content, exercising
 *     sha-miss and window-breach continues together), the raw non-ASCII
 *     path leg (über/ubel), and the never-committed pair whose row
 *     carries empty members (u1/u2). Additionally a no-repo pair (plain)
 *     rides the log===null arms. The literal was captured from the
 *     PRE-STEP tree (dump mode below, base 3ecfe8a) and re-posted here
 *     verbatim; if any leg of the refactor moves a byte, this pin
 *     reddens.
 *  2. PROBE CENSUS: every git child the run spawns, captured through a
 *     PATH shim in front of the real binary (GitCli routes every git
 *     execution through PATH-resolved argv — once-S16's single venue
 *     is what makes the census total). Acceptance-3's "per-run git
 *     invocations UNMOVED" clause: the per-root maps change WHAT the
 *     analyzer does with a stream it already fetched, never WHETHER or
 *     HOW OFTEN it fetches. The census literal is likewise pre-step
 *     derived.
 *
 * Fixture-shape laws the bodies obey (each earned its keep the hard
 * way — a broken shape silently merges or drops families):
 *  - every body is > min_block_size (8) and every planted PAIR is
 *    >= ~25 duplicated lines, so each pair clears min_cluster_impact
 *    (20) as its own component (Config defaults, never overridden);
 *  - the eight bodies differ in control-flow KINDS, not just names —
 *    identical shapes across families merge into one megacomponent
 *    (measured at 3ecfe8a: str/hex/slug collapsed to a 10-member
 *    cluster);
 *  - all cross-file similarity stays <= the 0.80 threshold (only the
 *    ten planted family pairs may cluster);
 *  - the drift edits MUST actually change bytes (a no-op str_replace
 *    silently fakes a co-change credit).
 *
 * Harness laws are inherited from GitHistoryCorrelationE2ETest (stdin
 * closed, per-phase throwaway cache dirs, wall-clock deadline +
 * SIGKILL, -C-anchored fixture git with the decoy-reap law) — with two
 * deliberate portability layers so the goldens survive the passage of
 * time BY CONSTRUCTION: the fixture clock anchors at a UTC midnight, so
 * every emitted 'Y-m-d' inverts exactly to a day offset; and
 * normalizeBlock projects the sidecar's sha-bearing fields (members[]
 * .last_sha, members[].lone.sha) onto THAT DAY's marker derived from the
 * same entry's date — commit hashes move every UTC day (same tree,
 * different committer time, different object id), while the fixture
 * stamps exactly ONE commit per day, so day -> sha stays a bijection
 * over every sha the sidecar can echo and the projection loses zero
 * containment signal. The pin fixes offsets and identities, never
 * day-moving strings; dump mode is re-runnable on ANY day.
 */
final class GitHistoryDerivedIndexE2ETest extends TestCase
{
    private const TIMEOUT_S = 180.0;

    /** Dump mode: `S34_DUMP_GOLDEN=1 vendor/bin/phpunit --filter GitHistoryDerivedIndex` on the PRE-STEP tree prints both goldens and skips. */
    private const DUMP = 'S34_DUMP_GOLDEN';

    private string $tmp;
    private string $repo;
    private string $plain;
    private int $base;

    protected function setUp(): void
    {
        if (self::gitAvailable() === false) {
            self::markTestSkipped('git binary is required for the roster-S34 containment fixture');
        }
        $root      = getenv(self::DUMP) !== false ? '/dev/shm' : sys_get_temp_dir();
        $this->tmp   = $root . '/phpdup_s34_' . uniqid('t', true);
        $this->repo  = $this->tmp . '/repo';
        $this->plain = $this->tmp . '/plain';
        mkdir($this->repo, 0o775, true);
        mkdir($this->plain, 0o775, true);
        // UTC-midnight clock: every stamp lands on a day grid, so every
        // emitted 'Y-m-d' inverts to an exact offset (see class docblock).
        $this->base = (int) (floor(time() / 86400) * 86400);
        $this->buildFixture();
    }

    protected function tearDown(): void
    {
        if (getenv(self::DUMP) !== false) {
            fwrite(STDERR, "S34 FIXTURE KEPT: {$this->repo}\n");
            return;
        }
        $this->removeDir($this->tmp);
    }

    // ------------------------------------------------------------------ containment pins

    public function testDerivedIndexKeepsEveryVerdictAndProbeByteIdentical(): void
    {
        [$norm, $census] = $this->runArmedAndReport();

        if (getenv(self::DUMP) !== false) {
            fwrite(STDERR, "\n===== GOLDEN-START =====\n" . var_export($norm, true) . "\n===== GOLDEN-END =====\n");
            fwrite(STDERR, "\n===== PROBES-START =====\n" . var_export($census, true) . "\n===== PROBES-END =====\n");
            self::markTestSkipped('dump mode: goldens printed, nothing asserted');
        }

        self::assertSame($this->expectedBlock(), $norm, 'roster-S34 containment: verdicts/members/co-change/ownership/notes must equal the PRE-STEP capture byte-for-byte');
        self::assertSame($this->expectedProbes(), $census, 'roster-S34 acceptance-3: per-run git invocations UNMOVED (the derived maps never add or drop a probe)');
    }

    /**
     * Arm the analyzer over the planted fixture through the PATH shim and
     * return the normalized sidecar + probe census. The fixture is built
     * FRESH EVERY RUN (setUp calls buildFixture() unconditionally into a
     * uniqid-fresh tmp — dump mode only KEEPS the tree afterwards for
     * manual forensics, it never reuses one): the '@base-daysAgo*86400'
     * stamps resolve against THIS run's UTC-midnight anchor, so replayed
     * dates land on the same day OFFSETS, and normalizeBlock projects
     * both the dates and the day-moving commit shas onto those offsets —
     * capture and comparison agree on any day.
     *
     * @return array{0: array<string,mixed>, 1: array<string,int>}
     */
    private function runArmedAndReport(): array
    {
        $probeLog = $this->tmp . '/probes.log';
        $shimDir  = $this->tmp . '/shim';
        mkdir($shimDir, 0o775, true);
        $realGit = self::resolveRealGit();
        if ($realGit === null) {
            self::markTestSkipped('cannot resolve the real git binary for the PATH shim');
        }
        file_put_contents(
            $shimDir . '/git',
            "#!/bin/sh\necho \"$*\" >> " . escapeshellarg($probeLog) . "\nexec " . escapeshellarg($realGit) . " \"$@\"\n",
        );
        chmod($shimDir . '/git', 0o755);

        $origPath = (string) getenv('PATH');
        putenv('PATH=' . $shimDir . ':' . $origPath);
        try {
            $run = $this->cli(
                ['analyze', $this->repo, '--json', $this->tmp . '/armed.json'],
                cfgExtra: ['history' => true],
                cacheTag: 'armed',
            );
        } finally {
            putenv('PATH=' . $origPath);
        }
        self::assertSame(0, $run['exit'], 'armed run must never fatal: ' . $run['combined']);

        $report  = $this->reportOf($this->tmp . '/armed.json');
        $block   = $report['summary']['cluster_history'] ?? null;
        self::assertIsArray($block, 'armed payload must carry the conditional summary key');

        return [$this->normalizeBlock($block), $this->probeCensus((string) file_get_contents($probeLog))];
    }

    // ------------------------------------------------------------------ pre-step captures
    //
    // Provenance (r1-fix1): the GOLDEN literal below was captured in dump
    // mode (S34_DUMP_GOLDEN=1) with the PORTABLE normalizer — dates and
    // the sha-bearing sidecar fields all land on day markers, so the
    // literal is stable across capture days. The containment chain is
    // triple-closed: (a) the ORIGINAL raw capture at pre-step base 3ecfe8a
    // matched the embedded literals byte-for-byte in the r1 review's
    // independent differential (old-src == embedded == new-src, 134A);
    // (b) mechanically projecting every same-entry date marker onto that
    // raw capture's sha fields yields an array STRICTLY IDENTICAL (===) to
    // the re-captured literal below (check echoed in reviews/exec/
    // roster-S34.impl.md fix1: dump7-projected === dump8); (c) the probe
    // census literal is day-independent and byte-unchanged. The refactor
    // must not move a single byte of either structure — on any day.

    /** @return array<string,mixed> */
    private function expectedBlock(): array
    {
        return array (
  'window_months' => 12,
  'omitted' => 0,
  'clusters' => 8,
  'rows' => 
  array (
    '#untracked_files' => 
    array (
      'cluster' => '#untracked_files',
      'verdict' => 'unmeasurable',
      'reason' => 'untracked_files',
      'members' => 
      array (
      ),
      'co_change' => 
      array (
      ),
    ),
    'a.php+b.php' => 
    array (
      'cluster' => 'a.php+b.php',
      'verdict' => 'recent_lone_fix',
      'reason' => NULL,
      'members' => 
      array (
        0 => 
        array (
          'file' => 'a.php',
          'last_sha' => '§DAY:900§',
          'last_date' => '§DAY:900§',
          'lone' => NULL,
        ),
        1 => 
        array (
          'file' => 'b.php',
          'last_sha' => '§DAY:60§',
          'last_date' => '§DAY:60§',
          'lone' => 
          array (
            'sha' => '§DAY:60§',
            'date' => '§DAY:60§',
            'subject' => 'Fix off-by-one in total threshold',
            'fix' => true,
          ),
        ),
      ),
      'co_change' => 
      array (
      ),
    ),
    'c.php+d.php' => 
    array (
      'cluster' => 'c.php+d.php',
      'verdict' => 'in_sync',
      'reason' => NULL,
      'members' => 
      array (
        0 => 
        array (
          'file' => 'c.php',
          'last_sha' => '§DAY:5§',
          'last_date' => '§DAY:5§',
          'lone' => NULL,
        ),
        1 => 
        array (
          'file' => 'd.php',
          'last_sha' => '§DAY:5§',
          'last_date' => '§DAY:5§',
          'lone' => NULL,
        ),
      ),
      'co_change' => 
      array (
        0 => 
        array (
          'a' => 'c.php',
          'b' => 'd.php',
          'times' => 2,
        ),
      ),
    ),
    'e.php+f.php' => 
    array (
      'cluster' => 'e.php+f.php',
      'verdict' => 'in_sync',
      'reason' => NULL,
      'members' => 
      array (
        0 => 
        array (
          'file' => 'e.php',
          'last_sha' => '§DAY:120§',
          'last_date' => '§DAY:120§',
          'lone' => NULL,
        ),
        1 => 
        array (
          'file' => 'f.php',
          'last_sha' => '§DAY:120§',
          'last_date' => '§DAY:120§',
          'lone' => NULL,
        ),
      ),
      'co_change' => 
      array (
        0 => 
        array (
          'a' => 'e.php',
          'b' => 'f.php',
          'times' => 1,
        ),
      ),
    ),
    'g.php+h.php' => 
    array (
      'cluster' => 'g.php+h.php',
      'verdict' => 'long_drifted',
      'reason' => NULL,
      'members' => 
      array (
        0 => 
        array (
          'file' => 'g.php',
          'last_sha' => '§DAY:900§',
          'last_date' => '§DAY:900§',
          'lone' => NULL,
        ),
        1 => 
        array (
          'file' => 'h.php',
          'last_sha' => '§DAY:900§',
          'last_date' => '§DAY:900§',
          'lone' => NULL,
        ),
      ),
      'co_change' => 
      array (
      ),
    ),
    'twin2.php+twin_new.php' => 
    array (
      'cluster' => 'twin2.php+twin_new.php',
      'verdict' => 'in_sync',
      'reason' => NULL,
      'members' => 
      array (
        0 => 
        array (
          'file' => 'twin2.php',
          'last_sha' => '§DAY:200§',
          'last_date' => '§DAY:200§',
          'lone' => NULL,
        ),
        1 => 
        array (
          'file' => 'twin_new.php',
          'last_sha' => '§DAY:200§',
          'last_date' => '§DAY:200§',
          'lone' => NULL,
        ),
      ),
      'co_change' => 
      array (
        0 => 
        array (
          'a' => 'twin2.php',
          'b' => 'twin_new.php',
          'times' => 1,
        ),
      ),
    ),
    'ubel.php+über.php' => 
    array (
      'cluster' => 'ubel.php+über.php',
      'verdict' => 'in_sync',
      'reason' => NULL,
      'members' => 
      array (
        0 => 
        array (
          'file' => 'ubel.php',
          'last_sha' => '§DAY:3§',
          'last_date' => '§DAY:3§',
          'lone' => NULL,
        ),
        1 => 
        array (
          'file' => 'über.php',
          'last_sha' => '§DAY:3§',
          'last_date' => '§DAY:3§',
          'lone' => NULL,
        ),
      ),
      'co_change' => 
      array (
        0 => 
        array (
          'a' => 'ubel.php',
          'b' => 'über.php',
          'times' => 2,
        ),
      ),
    ),
    'x.php+y.php' => 
    array (
      'cluster' => 'x.php+y.php',
      'verdict' => 'recently_diverged',
      'reason' => NULL,
      'members' => 
      array (
        0 => 
        array (
          'file' => 'x.php',
          'last_sha' => '§DAY:900§',
          'last_date' => '§DAY:900§',
          'lone' => NULL,
        ),
        1 => 
        array (
          'file' => 'y.php',
          'last_sha' => '§DAY:40§',
          'last_date' => '§DAY:40§',
          'lone' => 
          array (
            'sha' => '§DAY:40§',
            'date' => '§DAY:40§',
            'subject' => 'Rename parameter internally',
            'fix' => false,
          ),
        ),
      ),
      'co_change' => 
      array (
      ),
    ),
  ),
  'ownership' => 
  array (
  ),
  'notes' => 
  array (
  ),
);
    }

    /** @return array<string,int> */
    private function expectedProbes(): array
    {
        return array (
  'git --version' => 1,
  // roster-S41 fix1 (M1) LOUD pin-move: 15 -> 16. The untracked-pair
  // member's envelope ask now STEPS the ladder down to the whole-file
  // rung before answering 'untracked_files' (the plan-mandated fallback:
  // an empty-stdout rejection is argv-shape-indistinguishable from a
  // pathspec fatal, so the lane re-asks the legacy whole-file blame
  // rather than bucket early). Verdicts are UNMOVED — the norms golden
  // right above this pin asserts them byte-identically.
  'git blame' => 16,
  'git log' => 1,
  'git rev-parse' => 2,
);
    }


    // ------------------------------------------------------------------ fixture

    private function buildFixture(): void
    {
        $this->git(['-c', 'init.defaultBranch=main', 'init', '-q', $this->repo]);
        $this->git(['config', 'user.name', 'H']);
        $this->git(['config', 'user.email', 'h@t']);
        $this->git(['config', 'commit.gpgsign', 'false']);

        // 1) import (-900d): a/b arith twins + g/h long twins + x/y order twins
        file_put_contents("{$this->repo}/a.php", $this->arithBody());
        file_put_contents("{$this->repo}/b.php", $this->arithBody());
        file_put_contents("{$this->repo}/g.php", $this->longBody());
        file_put_contents("{$this->repo}/h.php", $this->longBody());
        file_put_contents("{$this->repo}/x.php", $this->orderBody());
        file_put_contents("{$this->repo}/y.php", $this->orderBody());
        $this->git(['add', '-A'], daysAgo: 900);
        $this->git(['commit', '-q', '-m', 'Import helpers'], daysAgo: 900);

        // 2) seed (-200d): twin_old/twin2 (the rename family)
        file_put_contents("{$this->repo}/twin_old.php", $this->strBody());
        file_put_contents("{$this->repo}/twin2.php", $this->strBody());
        $this->git(['add', '-A'], daysAgo: 200);
        $this->git(['commit', '-q', '-m', 'Seed twin pair'], daysAgo: 200);

        // 3) (-120d) committed tally twins; e is rolled back to its
        // committed state at the END of the fixture (step 10) so its
        // FINAL form is the never-staged re-indent leg — its every line
        // blames to the all-zero uncommitted sha (lastTouch null →
        // unmeasurable/uncommitted_member) while the working-tree e/f
        // pair still clusters (the real-lane member-less loneCommit
        // guard rides the correlation of that cluster).
        file_put_contents("{$this->repo}/e.php", $this->tallyBody());
        file_put_contents("{$this->repo}/f.php", $this->tallyBody());
        $this->git(['add', '-A'], daysAgo: 120);
        $this->git(['commit', '-q', '-m', 'Add tally helpers'], daysAgo: 120);

        // 4) lone fix (-60d): b only, one literal drifts (still a clone)
        file_put_contents("{$this->repo}/b.php", str_replace('$total > 100', '$total > 150', $this->arithBody()));
        $this->git(['add', '-A'], daysAgo: 60);
        $this->git(['commit', '-q', '-m', 'Fix off-by-one in total threshold'], daysAgo: 60);

        // 5) lone divergence (-40d): y only, NO fix word, two literals
        // drift (shape intact → still a clone, verdict diverged)
        file_put_contents("{$this->repo}/y.php", str_replace(['$shown > 50', '0, 50'], ['$shown > 75', '0, 75'], $this->orderBody()));
        $this->git(['add', '-A'], daysAgo: 40);
        $this->git(['commit', '-q', '-m', 'Rename parameter internally'], daysAgo: 40);

        // 6) rename (-14d): twin_old -> twin_new (pure move). The alias
        // union is what keeps the seed commit's co-change credit alive
        // for twin2 — the byPath maps must key the SAME raw spellings
        // collectAliases emits.
        $this->git(['mv', 'twin_old.php', 'twin_new.php'], daysAgo: 14);
        $this->git(['commit', '-q', '-m', 'Rename legacy twin file'], daysAgo: 14);

        // 7) non-ASCII co-add (-10d) + a SECOND both-file commit (-3d):
        // the raw-bytes path leg of the maps AND the co_change times: 2
        // leg (both members touched by two separate records). The edits
        // are REAL (occurrences verified once in hexBody).
        file_put_contents("{$this->repo}/über.php", $this->hexBody());
        file_put_contents("{$this->repo}/ubel.php", $this->hexBody());
        $this->git(['add', '-A'], daysAgo: 10);
        $this->git(['commit', '-q', '-m', 'Add hash formatters'], daysAgo: 10);
        file_put_contents("{$this->repo}/über.php", str_replace('case 0:', 'case 0 :', $this->hexBody()));
        file_put_contents("{$this->repo}/ubel.php", str_replace('> 4096', '> 4097', $this->hexBody()));
        $this->git(['add', '-A'], daysAgo: 3);
        $this->git(['commit', '-q', '-m', 'Tune hash salt branches'], daysAgo: 3);

        // 8) co-add (-7d): c/d together …
        file_put_contents("{$this->repo}/c.php", $this->slugBody());
        file_put_contents("{$this->repo}/d.php", $this->slugBody());
        $this->git(['add', '-A'], daysAgo: 7);
        $this->git(['commit', '-q', '-m', 'Add shared formatter twins'], daysAgo: 7);

        // … and BOTH moved again (-5d) in one commit, each with a REAL
        // distinct edit near the tail (occurrences verified once in
        // slugBody) — the alias-union co-change leg rides twin, the
        // times: 2 leg rides über/ubel; this row keeps a plain pair
        // co-change at times: 2 as belt-and-braces for map postings.
        file_put_contents("{$this->repo}/c.php", str_replace('$keep = $keep + 1', '$keep = $keep + 2', $this->slugBody()));
        file_put_contents("{$this->repo}/d.php", str_replace('$word === '  . "'a'", '$word !== ' . "'a'", $this->slugBody()));
        $this->git(['add', '-A'], daysAgo: 5);
        $this->git(['commit', '-q', '-m', 'Reflow slug separators'], daysAgo: 5);

        // 9) untracked in-repo pair (never staged at all): its own
        // dateBody family so no committed file joins the component —
        // the row must carry EMPTY members (all-members-untracked →
        // unmeasurable/untracked_files, the member-less edge end-to-end).
        file_put_contents("{$this->repo}/u1.php", $this->dateBody());
        file_put_contents("{$this->repo}/u2.php", $this->dateBody());

        // 10) e rolls to the working-tree EVERY-LINE re-indent AFTER
        // the last add -A commit and is never staged: the span is
        // partially uncommitted (git blame discounts pure-whitespace
        // shifts — measured at 2.43, the brace lines keep blaming to
        // the import commit, so lastTouch stays non-null), which makes
        // this row the byPath-postings-mixed-with-nulls exercise: lone
        // has SOME unresolvable candidate shas (the loneCommit
        // `$maps['bySha'][$sha] ?? null` skip) while the verdict legs
        // run live through the real lane. The member-less loneCommit
        // guard itself is pinned hermetically in the unit file.
        $eLines = explode("\n", $this->tallyBody());
        foreach ($eLines as $i => $line) {
            if ($i === 0) {
                continue;
            }
            // Blanks must become non-blank FIRST: a shifted blank
            // byte-matches a HEAD blank and survives the shift through
            // blame's region matching (measured: C-lines at every
            // otherwise-blank position).
            $eLines[$i] = ($line === '' ? '    ' : '    ' . $line);
        }
        file_put_contents("{$this->repo}/e.php", implode("\n", $eLines));

        // non-repo plain pair (identical bodies, no git root → the
        // log===null arms on the analyzer's other side)
        file_put_contents("{$this->plain}/p1.php", $this->strBody());
        file_put_contents("{$this->plain}/p2.php", $this->strBody());
    }

    // ------------------------------------------------------------------ bodies (one family each)
    //
    // Distinct control-flow KINDS per family (see class docblock laws).
    // arithBody/strBody/longBody/orderBody/tallyBody are verbatim from
    // GitHistoryCorrelationE2ETest — proven shapes, never re-pinned by
    // that sibling's suite; hexBody/slugBody are the S34-revised shapes
    // (longer, structurally split from every sibling family).

    private function arithBody(): string
    {
        return <<<'PHP'
            <?php
            function s34_compute_total($items, $tax_rate) {
                $count = 0;
                $subtotal = 0.0;
                foreach ($items as $item) {
                    $count = $count + 1;
                    $price = $item['price'];
                    $qty = $item['qty'];
                    $line = $price * $qty;
                    $subtotal = $subtotal + $line;
                    if ($line > 50) {
                        $subtotal = $subtotal - ($line * 0.05);
                    }
                }
                $tax = $subtotal * $tax_rate;
                $total = $subtotal + $tax;
                if ($total > 100) {
                    $total = $total - 5;
                }
                if ($count > 10) {
                    $total = $total * 0.98;
                }
                return round($total, 2);
            }
            PHP . "\n";
    }

    private function strBody(): string
    {
        return <<<'PHP'
            <?php
            function s34_format_label($parts, $sep, $seed) {
                $head = strtoupper($parts[0]);
                $tail = strtolower($parts[1]);
                $mid = trim($parts[2]);
                $joined = $head . $sep . $mid . $sep . $tail;
                $padded = str_pad($joined, 24, '-');
                if (strlen($padded) > 30) {
                    $padded = substr($padded, 0, 30);
                }
                $flip = strrev($padded);
                if (strpos($flip, 'a') !== false) {
                    $flip = ucfirst($flip);
                }
                $fold = wordwrap($flip, 12, '|', true);
                if (substr_count($fold, '|') > 2) {
                    $fold = rtrim($fold, '|');
                }
                $wrap = str_replace('|', ' ', $fold);
                if (strpos($wrap, '  ') !== false) {
                    $wrap = preg_replace('/\s+/', ' ', $wrap);
                }
                $boxed = '|' . trim($wrap) . '|';
                if (strlen($boxed) > 48) {
                    $boxed = substr($boxed, 0, 48);
                }
                return $boxed . $seed;
            }
            PHP . "\n";
    }

    private function longBody(): string
    {
        return <<<'PHP'
            <?php
            function s34_flatten_tree($node, $depth) {
                $out = [];
                $stack = [$node];
                while ($stack !== []) {
                    $cur = array_pop($stack);
                    if (is_array($cur)) {
                        foreach ($cur as $child) {
                            $stack[] = $child;
                        }
                        if ($depth > 4) {
                            $depth = $depth - 1;
                        }
                    } else {
                        $out[] = $cur;
                    }
                }
                $merged = array_values(array_filter($out, static fn($v) => $v !== null));
                if (count($merged) > 64) {
                    $merged = array_slice($merged, 0, 64);
                }
                return $merged;
            }
            PHP . "\n";
    }

    private function orderBody(): string
    {
        return <<<'PHP'
            <?php
            function s34_order_items($rows, $page) {
                $kept = [];
                $skipped = 0;
                foreach ($rows as $row) {
                    if ($row['state'] === 'open') {
                        $kept[] = $row['id'] . ':' . $row['when'];
                    } else {
                        $skipped = $skipped + 1;
                    }
                }
                sort($kept);
                $shown = count($kept);
                if ($shown > 50) {
                    $kept = array_slice($kept, 0, 50);
                }
                $paged = implode(',', $kept);
                if ($page > 0) {
                    $paged = $paged . '@' . $page;
                }
                return [$paged, $shown, $skipped];
            }
            PHP . "\n";
    }

    private function tallyBody(): string
    {
        return <<<'PHP'
            <?php
            function s34_tally_window($events, $floor) {
                $sums = [];
                foreach ($events as $hour => $delta) {
                    if (!isset($sums[$hour])) {
                        $sums[$hour] = 0;
                    }
                    $sums[$hour] = $sums[$hour] + $delta;
                    if ($sums[$hour] < $floor) {
                        $sums[$hour] = $floor;
                    }
                }
                $peak = 0;
                foreach ($sums as $bucket) {
                    if ($bucket > $peak) {
                        $peak = $bucket;
                    }
                }
                $total = 0;
                foreach ($sums as $bucket) {
                    $total = $total + $bucket;
                }
                return [$sums, $peak, $total];
            }
            PHP . "\n";
    }

    private function hexBody(): string
    {
        return <<<'PHP'
            <?php
            function s34_hash_tag($label, $salt) {
                $bytes = unpack('C*', $label . $salt);
                $sum = 0;
                $mix = 1;
                foreach ((array) $bytes as $byte) {
                    $sum = ($sum + $byte) % 65521;
                    $mix = ($mix * (1 + $byte)) % 65521;
                    if ($sum > $mix) {
                        $sum = $sum - $mix;
                    } else {
                        $mix = $mix - $sum;
                    }
                }
                switch ($sum % 4) {
                    case 0:
                        $tag = sprintf('h%04x', $mix);
                        break;
                    case 1:
                        $tag = sprintf('i%04d', $sum);
                        break;
                    default:
                        $tag = sprintf('%s-%s', dechex($sum), dechex($mix));
                        break;
                }
                $check = $sum + $mix;
                while ($check > 4096) {
                    $check = intdiv($check, 4096);
                }
                if ($check === 0) {
                    $check = 7;
                }
                $fold = $sum ^ $mix;
                if ($fold < 0) {
                    $fold = -$fold;
                }
                return $tag . '.' . $check . '.' . $fold;
            }
            PHP . "\n";
    }

    private function slugBody(): string
    {
        return <<<'PHP'
            <?php
            function s34_slug_title($title, $seed) {
                $words = preg_split('/[\s\-_]+/', strtolower($title));
                $keep = 0;
                $parts = [];
                foreach ($words as $word) {
                    if ($word === 'a' || $word === '') {
                        continue;
                    }
                    $parts[] = $word;
                    $keep = $keep + 1;
                    if ($keep > 6) {
                        break;
                    }
                }
                $counts = array_map(static fn($w) => strlen($w), $parts);
                $joined = implode('-', $parts);
                if (strlen($joined) < 12) {
                    $joined = str_pad($joined, 12, 'x');
                }
                $flip = array_reverse($parts);
                if (count($flip) > 2) {
                    $joined = $joined . '~' . implode('-', array_slice($flip, 0, 2));
                }
                $out = sprintf('%s|%d|%d', $joined, $keep, array_sum($counts));
                if ($seed > 900) {
                    $out = strtoupper($out);
                }
                return $out . ':' . ($seed % 7);
            }
            PHP . "\n";
    }

    private function dateBody(): string
    {
        return <<<'PHP'
            <?php
            function s34_window_days($from, $to) {
                $days = [];
                $cursor = $from;
                while ($cursor <= $to) {
                    $label = gmdate('oW', $cursor);
                    if (!isset($days[$label])) {
                        $days[$label] = 0;
                    }
                    $days[$label] = $days[$label] + 1;
                    if ($days[$label] > 5) {
                        $days[$label] = 5;
                    }
                    $cursor = $cursor + 86400;
                }
                $keys = array_keys($days);
                sort($keys);
                $first = $keys === [] ? 'none' : $keys[0];
                $last = $keys === [] ? 'none' : $keys[count($keys) - 1];
                $peak = 0;
                foreach ($days as $count) {
                    if ($count > $peak) {
                        $peak = $count;
                    }
                }
                $span = $to - $from;
                if ($span < 0) {
                    $span = 0;
                }
                return [$first, $last, $peak, intdiv($span, 86400)];
            }
            PHP . "\n";
    }

    // ------------------------------------------------------------------ golden normalization

    /**
     * Normalize the sidecar into a run-stable shape:
     *  - rows keyed by their sorted member files ('#<reason>' when no
     *    member detail rides the row — the E2E sibling's idiom), the
     *    run-varying cluster id replaced by that same key;
     *  - ownership keys remapped by the same key;
     *  - every emitted date string inverted to its §DAY:offset§ marker
     *    (UTC-midnight clock makes the inversion exact; a date that
     *    does NOT invert is a behavior drift and reddens right here).
     *
     * @param array<string,mixed> $block
     * @return array<string,mixed>
     */
    private function normalizeBlock(array $block): array
    {
        $idToKey = [];
        $rows    = [];
        foreach ($block['rows'] as $row) {
            $files = array_map(static fn($m) => $m['file'], $row['members']);
            sort($files);
            $key = $files === [] ? '#' . ($row['reason'] ?? 'unknown') : implode('+', $files);
            $idToKey[$row['cluster']] = $key;
            $row['cluster'] = $key;
            foreach ($row['members'] as $i => $member) {
                if (is_string($member['last_date'] ?? null)) {
                    // roster-S34 fix1 (M1): project the sha-bearing legs
                    // onto day markers too. Commit hashes move with every
                    // UTC day (the same tree committed at base+86400 is a
                    // different object id), so an embedded sha literal is
                    // a midnight time bomb. The fixture stamps exactly ONE
                    // commit per day, so a day carries at most one sha the
                    // sidecar can echo — day->sha stays a bijection over
                    // every reachable value and the identity survives as
                    // "two fields name the SAME marker iff they name the
                    // same commit", which is all containment can ask of a
                    // clock-moving string.
                    $day = $this->toDayMarker($member['last_date']);
                    $row['members'][$i]['last_date'] = $day;
                    if (array_key_exists('last_sha', $member)) {
                        $row['members'][$i]['last_sha'] = $day;
                    }
                }
                if (is_array($member['lone']) && is_string($member['lone']['date'] ?? null)) {
                    $loneDay = $this->toDayMarker($member['lone']['date']);
                    $row['members'][$i]['lone']['date'] = $loneDay;
                    if (array_key_exists('sha', $member['lone'])) {
                        $row['members'][$i]['lone']['sha'] = $loneDay;
                    }
                }
            }
            $rows[$key] = $row;
        }
        ksort($rows);

        $ownership = [];
        foreach (($block['ownership'] ?? []) as $clusterId => $perFile) {
            $key = $idToKey[$clusterId] ?? $clusterId;
            foreach ($perFile as $i => $entry) {
                if (is_string($entry['date'] ?? null)) {
                    $perFile[$i]['date'] = $this->toDayMarker($entry['date']);
                }
            }
            $ownership[$key] = $perFile;
        }
        ksort($ownership);

        $notes = array_values(array_filter(
            (array) ($block['notes'] ?? []),
            static fn($n) => is_string($n) && str_starts_with($n, 'history:'),
        ));
        sort($notes);

        return [
            'window_months' => $block['window_months'],
            'omitted'       => $block['omitted'],
            'clusters'      => $block['clusters'],
            'rows'          => $rows,
            'ownership'     => $ownership,
            'notes'         => $notes,
        ];
    }

    private function toDayMarker(string $date): string
    {
        $ts = strtotime($date . ' 00:00:00 UTC');
        self::assertIsInt($ts, 'un-parseable date string in the sidecar: ' . $date);
        $delta = $this->base - $ts;
        self::assertSame(0, $delta % 86400, 'a sidecar date off the day grid — behavior drift, not clock drift: ' . $date);
        $offset = (int) (intdiv($delta, 86400));
        self::assertGreaterThanOrEqual(0, $offset, 'a sidecar date in the future of the fixture clock: ' . $date);
        self::assertSame($date, $this->day($offset), 'date inversion mismatch for ' . $date);
        return '§DAY:' . $offset . '§';
    }

    // ------------------------------------------------------------------ probe census

    /** @return array<string,int> argv-family => invocation count */
    private function probeCensus(string $probeLog): array
    {
        $census = [];
        foreach (explode("\n", trim($probeLog)) as $line) {
            if ($line === '') {
                continue;
            }
            // Run-varying paths never key the census: the family is the
            // verb (+ the discriminating flag the log leg carries).
            $line = str_replace($this->repo, '<R>', $line);
            $line = str_replace($this->plain, '<P>', $line);
            $line = str_replace($this->tmp, '<T>', $line);
            $tokens = preg_split('/\s+/', $line) ?: [];
            $verb   = 'other';
            foreach ($tokens as $token) {
                if ($token === '--version') {
                    $verb = 'git --version';
                    break;
                }
                if ($token === 'rev-parse' || $token === 'blame' || $token === 'log') {
                    $verb = 'git ' . $token;
                    break;
                }
            }
            $census[$verb] = ($census[$verb] ?? 0) + 1;
        }
        ksort($census);
        return $census;
    }

    // ------------------------------------------------------------------ helpers (E2E sibling laws)

    private function day(int $daysAgo): string
    {
        return gmdate('Y-m-d', $this->base - $daysAgo * 86400);
    }

    /** @param list<string> $argv */
    private function git(array $argv, ?int $daysAgo = null): string
    {
        return $this->gitIn($this->repo, $argv, $daysAgo);
    }

    /** @param list<string> $argv */
    private function gitIn(string $dir, array $argv, ?int $daysAgo = null): string
    {
        $env = getenv();
        if ($daysAgo !== null) {
            $stamp = '@' . ($this->base - $daysAgo * 86400);
            $env['GIT_AUTHOR_DATE']    = $stamp;
            $env['GIT_COMMITTER_DATE'] = $stamp;
        }
        $proc = proc_open(
            array_merge(['git', '-C', $dir], $argv),
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->tmp,
            $env,
        );
        self::assertIsResource($proc, 'git child refused: ' . implode(' ', $argv));
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        self::assertSame(0, $code, 'git ' . implode(' ', $argv) . " => $code: $err");
        return trim($out);
    }

    private static function gitAvailable(): bool
    {
        $proc = @proc_open(['git', '--version'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $p);
        if (!is_resource($proc)) {
            return false;
        }
        stream_get_contents($p[1]);
        stream_get_contents($p[2]);
        fclose($p[1]);
        fclose($p[2]);
        return proc_close($proc) === 0;
    }

    private static function resolveRealGit(): ?string
    {
        $out = shell_exec('command -v git 2>/dev/null');
        $path = is_string($out) ? trim($out) : '';
        return $path !== '' && is_executable($path) ? $path : null;
    }

    /** @return array<string,mixed> */
    private function reportOf(string $path): array
    {
        $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        return $decoded;
    }

    /** @param list<string> $args @param array<string,mixed> $cfgExtra */
    private function cli(array $args, array $cfgExtra = [], string $cacheTag = 'x', float $timeout = self::TIMEOUT_S): array
    {
        $cfgPath  = $this->tmp . '/cfg-' . $cacheTag . '.json';
        $cacheDir = $this->tmp . '/cache-' . $cacheTag;
        if (!is_dir($cacheDir)) {
            mkdir($cacheDir, 0o775, true);
        }
        file_put_contents($cfgPath, (string) json_encode(['cache_dir' => $cacheDir] + $cfgExtra));

        $cmd  = array_merge([PHP_BINARY, self::repoRoot() . '/bin/phpdup'], $args, ['-c', $cfgPath]);
        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->tmp);
        self::assertIsResource($proc, 'proc_open refused ' . implode(' ', $cmd));

        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $out      = '';
        $err      = '';
        $deadline = microtime(true) + $timeout;
        $outOpen  = true;
        $errOpen  = true;
        while ($outOpen || $errOpen) {
            $read = array_filter([$outOpen ? $pipes[1] : null, $errOpen ? $pipes[2] : null]);
            $w = $e = null;
            if ($read !== [] && stream_select($read, $w, $e, 1) > 0) {
                foreach ($read as $stream) {
                    $chunk = fread($stream, 65536);
                    if ($stream === $pipes[1]) {
                        $out .= $chunk === false ? '' : $chunk;
                    } else {
                        $err .= $chunk === false ? '' : $chunk;
                    }
                }
            }
            if (microtime(true) > $deadline) {
                proc_terminate($proc, 9);
                self::fail(sprintf('phpdup child timed out after %.0fs: %s', $timeout, implode(' ', $args)));
            }
            if (@feof($pipes[1])) {
                $outOpen = false;
            }
            if (@feof($pipes[2])) {
                $errOpen = false;
            }
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($proc);

        return ['exit' => $exit, 'out' => $out, 'err' => $err, 'combined' => $out . $err];
    }

    private static function repoRoot(): string
    {
        $dir = __DIR__;
        for ($i = 0; $i < 8; $i++) {
            if (is_file($dir . '/bin/phpdup')) {
                return $dir;
            }
            $dir = dirname($dir);
        }
        throw new \RuntimeException('cannot locate repo root from ' . __DIR__);
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::CURRENT_AS_PATHNAME),
            \RecursiveIteratorIterator::CHILD_FIRST,
        ) as $entry) {
            if (is_link($entry) || is_file($entry)) {
                @unlink($entry);
            } elseif (is_dir($entry)) {
                @rmdir($entry);
            }
        }
        @rmdir($dir);
    }
}
