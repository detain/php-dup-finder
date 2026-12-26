<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Reporting;

use PhpParser\Node;
use Phpdup\Clustering\Cluster;
use Phpdup\Extraction\Block;
use Phpdup\Reporting\BaselineDisposition;
use Phpdup\Reporting\BaselineFilter;
use Phpdup\Reporting\BaselineStore;
use Phpdup\Util\LineRange;
use Phpdup\Util\PathCanonical;
use PHPUnit\Framework\TestCase;

/**
 * output-029 (O-25): both provenance builders (BaselineStore::
 * dispositionsFromClusters and the BaselineFilter accepted-row) dedupe
 * member files through an isset-identity map instead of a linear
 * in_array() scan. This suite pins the ORDER IDENTITY the replacement
 * must never break: on interleaved same-file members the map-deduped
 * first-sighting order equals what a literal in_array() reference
 * dedupe produces, the mtimes key order rides the same first-sighting
 * spine, the per-call mtime memo answers identically to a fresh stat
 * across clusters, the memo pays exactly one stat per distinct path
 * (rider-H O-25/L1 count pin), and the baseline JSON emission order
 * (dispositions map + nested provenance lists) is preserved end-to-end
 * through writeBaseline().
 */
final class BaselineProvenanceDedupeTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/phpdup_b29_' . uniqid('t', true);
        mkdir($this->tmpDir, 0o775, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tmpDir . '/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($this->tmpDir)) {
            rmdir($this->tmpDir);
        }
    }

    /**
     * The in_array() reference the finding names: a linear strict-scan
     * dedupe over the same canonical sequence the builders walk. The
     * map implementation MUST equal this, element-for-element.
     *
     * @param list<string> $canonicals
     * @return list<string>
     */
    private static function referenceDedupe(array $canonicals): array
    {
        $seen = [];
        foreach ($canonicals as $canonical) {
            if (!in_array($canonical, $seen, true)) {
                $seen[] = $canonical;
            }
        }
        return $seen;
    }

    /** @param list<string> $files raw member paths in member order */
    private function cluster(string $id, array $files): Cluster
    {
        $blocks = [];
        foreach ($files as $i => $file) {
            $block = new Block(
                file: $file,
                range: new LineRange(1, 5),
                kind: 'method',
                namespace: null,
                class: null,
                name: 'm' . $i,
                ast: new Node\Stmt\Nop(),
            );
            $block->structuralHash = "$id-h$i";
            $blocks[] = $block;
        }
        $cluster = new Cluster($id, $blocks, 1.0, false);
        $cluster->impact = 10;
        return $cluster;
    }

    /** @return array<string, int> fresh clearstatcache'd stats for the named files */
    private function freshMtimes(array $paths): array
    {
        $mtimes = [];
        foreach ($paths as $path) {
            clearstatcache(true, $path);
            $mtime = filemtime($path);
            $this->assertIsInt($mtime, "fixture file $path must be statable");
            $mtimes[PathCanonical::underRoots($path, [$this->tmpDir])] = $mtime;
        }
        return $mtimes;
    }

    /**
     * Interleaved same-file members (plus one empty-path member): the
     * store's map-deduped provenance equals the in_array reference in
     * order, records every first-sighting mtime once, and keeps every
     * member hash (the dedupe screens FILES, never members).
     */
    public function testStoreProvenanceOrderEqualsTheInArrayReference(): void
    {
        $fileA = $this->tmpDir . '/A.php';
        $fileB = $this->tmpDir . '/B.php';
        $fileC = $this->tmpDir . '/C.php';
        foreach ([$fileA, $fileB, $fileC] as $file) {
            file_put_contents($file, "<?php\n");
        }

        $members = [$fileA, $fileB, $fileA, $fileC, $fileB, $fileA, ''];
        $roots = [$this->tmpDir];
        $canonicals = array_map(
            static fn(string $f): string => PathCanonical::underRoots($f, $roots),
            $members,
        );

        $store = new BaselineStore([$this->tmpDir]);
        $records = $store->dispositionsFromClusters(
            [$this->cluster('Finter', $members)],
            'accepted',
            'interleaved kept',
        );

        $this->assertSame(
            self::referenceDedupe($canonicals),
            $records['Finter']->files,
            'map-dedup must preserve the first-sighting order the linear scan produced',
        );
        $this->assertSame(['A.php', 'B.php', 'C.php', ''], $records['Finter']->files);

        // mtimes ride the same spine, minus the empty path (never statable).
        $this->assertSame(
            ['A.php', 'B.php', 'C.php'],
            array_keys($records['Finter']->mtimes),
        );
        $this->assertSame(
            $this->freshMtimes([$fileA, $fileB, $fileC]),
            $records['Finter']->mtimes,
            'every first-sighting mtime must answer identically to a fresh stat',
        );

        // Every member keeps its hash — dedupe never swallows members.
        $this->assertCount(count($members), $records['Finter']->memberHashes);
    }

    /**
     * The filter's accepted-row builder dedupes to the same reference
     * order the store's builder produces for the very same cluster.
     */
    public function testFilterRowOrderEqualsTheInArrayReferenceAndTheStore(): void
    {
        $fileA = $this->tmpDir . '/A.php';
        $fileB = $this->tmpDir . '/B.php';
        foreach ([$fileA, $fileB] as $file) {
            file_put_contents($file, "<?php\n");
        }

        $members = [$fileB, $fileA, $fileB, $fileB, $fileA];
        $roots = [$this->tmpDir];
        $canonicals = array_map(
            static fn(string $f): string => PathCanonical::underRoots($f, $roots),
            $members,
        );

        $cluster = $this->cluster('Frow', $members);
        $registry = [
            'Frow' => new BaselineDisposition(
                findingId: 'Frow',
                status: BaselineDisposition::STATUS_ACCEPTED,
                note: 'registry kept',
                files: ['stale.php'],
            ),
        ];

        $split = (new BaselineFilter([$this->tmpDir]))->split([$cluster], $registry, [], []);
        $this->assertCount(0, $split['main'], 'the accepted finding moves to the appendix');
        $row = $split['appendix'][0];

        $this->assertSame(
            self::referenceDedupe($canonicals),
            $row['files'],
            'map-dedup must preserve the first-sighting order the linear scan produced',
        );
        $this->assertSame(['B.php', 'A.php'], $row['files']);
        $this->assertSame(['B.php', 'A.php'], array_keys($row['mtimes']));
        $this->assertSame(
            $this->freshMtimes([$fileB, $fileA]),
            $row['mtimes'],
        );
        $this->assertCount(count($members), $row['member_hashes']);
        $this->assertSame(5, $row['members'], 'member count stays RAW, only files dedupe');

        // One spine, both builders: the filter row and the store record
        // must agree on the same cluster.
        $store = new BaselineStore([$this->tmpDir]);
        $storeRecords = $store->dispositionsFromClusters([$cluster], 'accepted', null);
        $this->assertSame($storeRecords['Frow']->files, $row['files']);
        $this->assertSame($storeRecords['Frow']->mtimes, $row['mtimes']);
    }

    /**
     * The per-call mtime memo: a file recurring across accepted
     * clusters costs one stat, and every record answers with exactly
     * the fresh-stat value.
     */
    public function testMtimeMemoAgreesWithFreshStatsAcrossClusters(): void
    {
        $fileA = $this->tmpDir . '/A.php';
        $fileB = $this->tmpDir . '/B.php';
        foreach ([$fileA, $fileB] as $file) {
            file_put_contents($file, "<?php\n");
        }

        $store = new BaselineStore([$this->tmpDir]);
        $records = $store->dispositionsFromClusters(
            [
                $this->cluster('Fone', [$fileB, $fileA]),
                $this->cluster('Ftwo', [$fileA, $fileB]),
            ],
            'accepted',
            null,
        );

        $fresh = $this->freshMtimes([$fileA, $fileB]);
        $this->assertSame(['B.php', 'A.php'], $records['Fone']->files);
        $this->assertSame(['A.php', 'B.php'], $records['Ftwo']->files);
        $this->assertSame(
            ['B.php' => $fresh['B.php'], 'A.php' => $fresh['A.php']],
            $records['Fone']->mtimes,
        );
        $this->assertSame(
            ['A.php' => $fresh['A.php'], 'B.php' => $fresh['B.php']],
            $records['Ftwo']->mtimes,
            'the memoized answer must equal what a fresh stat records',
        );
    }

    /**
     * O-25/L1 (rider-H, syscall-COUNT pin): the value-agreement test above
     * cannot see a dropped memo (O-25-r1 L1), so this leg counts the stats
     * themselves. Every member path is spelled through a counting stream
     * wrapper whose url_stat is the ONLY venue the provenance loop touches
     * the file at, and the wrapper forwards each count to the real stat —
     * the counter is the syscall, not a proxy of it. Six member sightings
     * reach the stat guard (the in-cluster repeat is screened before it,
     * so it never pays); three distinct raw paths = exactly three stats.
     * The counter discriminates every plausible drift, each measured on a
     * /tmp copy (mutation roster in the impl report): a BARE memo-drop
     * fails pin 1 — PHP's URL-path stat cache absorbs only some repeats
     * (direct sequence probe: 5 of 6 sightings pay; a real-path stat does
     * not share the URL spelling's slot either), so the drop answers 5,
     * not 3; a FRESH-STAT posture (clearstatcache per sighting) fails
     * pin 1 at 6; a memo LEAKED across calls passes pin 1 and fails the
     * repeat's pin 2 at 3, not 6 — the disclosed per-call law: "between
     * calls the memo is fresh". Only the shipped per-call memo answers
     * 3 then 6. (Contrast the O-26 pin, which rides a src statCount()
     * seam; a tests-only rider cannot add seams, so the wrapper is the
     * counting venue instead.)
     */
    public function testMtimeMemoPaysOneStatPerDistinctPathWithinTheCall(): void
    {
        $scheme = 'phpdupb29' . getmypid();
        $this->assertTrue(stream_wrapper_register($scheme, Rh25CountedStatWrapper::class));
        Rh25CountedStatWrapper::$urlStats = 0;
        try {
            $fileA = $this->tmpDir . '/A.php';
            $fileB = $this->tmpDir . '/B.php';
            foreach ([$fileA, $fileB] as $file) {
                file_put_contents($file, "<?php\n");
            }
            $urlA = $scheme . '://' . $fileA;
            $urlB = $scheme . '://' . $fileB;
            $urlMiss = $scheme . '://' . $this->tmpDir . '/gone.php';

            $clusters = [
                $this->cluster('Rc1', [$urlB, $urlA, $urlA, $urlMiss]),
                $this->cluster('Rc2', [$urlA, $urlMiss, $urlB]),
            ];
            $store = new BaselineStore([$this->tmpDir]);
            $records = $store->dispositionsFromClusters($clusters, 'accepted', null);

            $this->assertSame(
                3,
                Rh25CountedStatWrapper::$urlStats,
                'one stat per distinct raw path per call: B, A, and the never-statable path (its false memoizes too)'
            );

            // The answers are real stats, not counter theatre: the two
            // statable paths carry their on-disk mtimes; the never-statable
            // one rides files but never mtimes (false is filtered); the
            // in-cluster repeat stayed deduped to its first sighting.
            clearstatcache(true, $fileA);
            clearstatcache(true, $fileB);
            $mtimeA = filemtime($fileA);
            $mtimeB = filemtime($fileB);
            $this->assertIsInt($mtimeA);
            $this->assertIsInt($mtimeB);
            $this->assertSame([$urlB, $urlA, $urlMiss], $records['Rc1']->files);
            $this->assertSame([$urlA, $urlMiss, $urlB], $records['Rc2']->files);
            $this->assertSame([$urlB => $mtimeB, $urlA => $mtimeA], $records['Rc1']->mtimes);
            $this->assertSame([$urlA => $mtimeA, $urlB => $mtimeB], $records['Rc2']->mtimes);
            $this->assertCount(4, $records['Rc1']->memberHashes, 'files dedupe, members never do');
            $this->assertCount(3, $records['Rc2']->memberHashes);

            // Second call, same store: the memo is PER CALL, so the repeat
            // re-prices exactly the three distinct paths (total 6). A
            // total still at 3 would mean the memo leaked across calls
            // — the disclosed per-call law; a total above 6 would mean
            // more than one stat per distinct path somewhere. The global
            // clearstatcache() here is what makes the pin bite at all:
            // with the PHP stat cache flushed, only a live per-call memo
            // answers Rc2's three sightings for free.
            clearstatcache();
            $repeat = $store->dispositionsFromClusters($clusters, 'accepted', null);
            $this->assertSame(
                6,
                Rh25CountedStatWrapper::$urlStats,
                'the per-call memo re-prices exactly one stat per distinct path on the repeat (fresh call), never per sighting'
            );
            $this->assertSame(
                $records['Rc1']->mtimes,
                $repeat['Rc1']->mtimes,
                'a second call records the same provenance'
            );
        } finally {
            stream_wrapper_unregister($scheme);
        }
    }

    /**
     * Emission order through the writer: the dispositions map key
     * order and the nested provenance lists must land in the baseline
     * JSON exactly as the builders produced them (gate consumers diff
     * these files, so no reordering may ride in on the dedupe change).
     */
    public function testBaselineJsonEmissionOrderIsPreservedThroughTheWriter(): void
    {
        $fileA = $this->tmpDir . '/A.php';
        $fileB = $this->tmpDir . '/B.php';
        foreach ([$fileA, $fileB] as $file) {
            file_put_contents($file, "<?php\n");
        }

        $store = new BaselineStore([$this->tmpDir]);
        $records = $store->dispositionsFromClusters(
            [
                $this->cluster('Fa1', [$fileB, $fileA, $fileB]),
                $this->cluster('Fa2', [$fileA, $fileA]),
            ],
            'accepted',
            'emit order kept',
        );

        $path = $this->tmpDir . '/gate.json';
        $store->writeBaseline([], $path, $records);

        $decoded = json_decode((string)file_get_contents($path), true);
        $this->assertIsArray($decoded);
        $this->assertSame(4, $decoded['version']);
        $this->assertSame(
            ['Fa1', 'Fa2'],
            array_keys($decoded['dispositions']),
            'the map must keep builder order (no silent ksort at emission)',
        );
        $this->assertSame(
            ['B.php', 'A.php'],
            $decoded['dispositions']['Fa1']['provenance']['files'],
        );
        $this->assertSame(
            ['B.php', 'A.php'],
            array_keys($decoded['dispositions']['Fa1']['provenance']['mtimes']),
        );
        $this->assertSame(['A.php'], $decoded['dispositions']['Fa2']['provenance']['files']);
    }
}

/**
 * Counting file://-forwarding wrapper for the O-25/L1 leg: url_stat is
 * the single venue dispositionsFromClusters() can reach a member path
 * through (@filemtime on the scheme URL), so every increment IS one
 * executed stat of the forwarded real path. Never opened: the provenance
 * loop never reads member bytes (computeBlockHash is pure-string); a
 * stream_open here would be dead weight, and its absence turns any
 * future read-through into a loud wrapper-level failure of the leg.
 */
final class Rh25CountedStatWrapper
{
    public static int $urlStats = 0;

    public function url_stat(string $path, int $flags): array|false
    {
        self::$urlStats++;
        $sep = strpos($path, '://');
        if ($sep === false) {
            return false;
        }
        return @stat(substr($path, $sep + 3));
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$opened_path): bool
    {
        return false;
    }
}
