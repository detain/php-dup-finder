<?php
declare(strict_types=1);

namespace Phpdup\Index;

use Phpdup\Extraction\Block;

/**
 * In-memory index of all blocks in the corpus.
 *
 * Provides three views:
 *   - flat list (iteration in insertion order)
 *   - by-id lookup
 *   - hash buckets (structuralHash → list of blocks) for the fast
 *     exact-clone clustering path
 *
 * The by-id lookup promises one block per id, so the three views share
 * an invariant: block ids are unique across the index. {@see self::add()}
 * enforces it.
 */
final class BlockIndex
{
    /** @var array<string,Block> */
    private array $byId = [];
    /** @var array<string,list<Block>> */
    private array $byHash = [];
    /** @var list<Block> */
    private array $all = [];

    /**
     * Construction census (shell-S27, pure-observability idiom per the
     * SerializedClassAllowList headerGate/graphWalk seams): a diff-base
     * run must construct exactly ONE block index — the cohort path builds
     * it over the pre-filter set and narrows it in place, instead of the
     * old throwaway full-corpus tmpIndex plus a second fresh build.
     * Tests reset-and-read around one run; production pays one int
     * increment per construction, which the add-walk it shadows costs
     * orders of magnitude more.
     *
     * @var array<string,int>
     */
    private static array $seamCounters = ['constructed' => 0];

    public static function resetSeamCounters(): void
    {
        self::$seamCounters = array_fill_keys(array_keys(self::$seamCounters), 0);
    }

    /** @return array<string,int> construction totals per key since the last reset */
    public static function seamCounters(): array
    {
        return self::$seamCounters;
    }

    public function __construct()
    {
        ++self::$seamCounters['constructed'];
    }

    public function add(Block $b): void
    {
        $existing = $this->byId[$b->id] ?? null;
        if ($existing === $b) {
            return; // idempotent re-add: the same object is already indexed.
        }
        if ($existing !== null) {
            $this->rejectIdCollision($existing, $b);
        }
        $this->byId[$b->id] = $b;
        $this->byHash[$b->structuralHash][] = $b;
        $this->all[] = $b;
    }

    /**
     * Fail loud on a colliding id: a silent byId overwrite would desync
     * get(id) from all()/byHash — the loser stays visible in the flat and
     * bucket views while lookup returns only the winner.
     */
    private function rejectIdCollision(Block $existing, Block $b): never
    {
        throw new \LogicException(sprintf(
            'BlockIndex: duplicate block id %s — the id is already registered to a different object (%s vs %s); ids must be unique per block.',
            $b->id,
            $existing->location(),
            $b->location(),
        ));
    }

    /**
     * Narrow the index in place to the blocks a predicate keeps (shell-S27,
     * php-dup-finder-shell-028: the --diff-base cohort path derives its
     * verdicts over the full corpus and then trims the SAME index to the
     * cohort instead of building a second one).
     *
     * All three views are filtered by interned keep-id set, preserving each
     * view's insertion order and dropping now-empty hash buckets — so the
     * result is indistinguishable from a fresh add-loop over the kept
     * blocks (the three-view parity promise in the class docblock holds by
     * construction). Purely subtractive: nothing is added, so the id-
     * collision guard cannot fire here. The predicate is evaluated exactly
     * once per block. Returns the number of blocks removed.
     *
     * @param callable(Block): bool $keep
     */
    public function retain(callable $keep): int
    {
        $keepIds = [];
        foreach ($this->all as $b) {
            if ($keep($b)) {
                $keepIds[$b->id] = true;
            }
        }

        $byId = [];
        foreach ($this->byId as $id => $b) {
            if (isset($keepIds[$id])) {
                $byId[$id] = $b;
            }
        }

        $byHash = [];
        foreach ($this->byHash as $hash => $list) {
            $bucket = [];
            foreach ($list as $b) {
                if (isset($keepIds[$b->id])) {
                    $bucket[] = $b;
                }
            }
            if ($bucket !== []) {
                $byHash[$hash] = $bucket;
            }
        }

        $all = [];
        foreach ($this->all as $b) {
            if (isset($keepIds[$b->id])) {
                $all[] = $b;
            }
        }

        $removed = count($this->all) - count($all);
        $this->byId = $byId;
        $this->byHash = $byHash;
        $this->all = $all;

        return $removed;
    }

    /** @return list<Block> */
    public function all(): array
    {
        return $this->all;
    }

    public function get(string $id): ?Block
    {
        return $this->byId[$id] ?? null;
    }

    /** @return array<string,list<Block>> */
    public function hashBuckets(): array
    {
        return $this->byHash;
    }

    public function size(): int
    {
        return count($this->all);
    }
}
