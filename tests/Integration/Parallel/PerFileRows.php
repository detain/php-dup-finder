<?php
declare(strict_types=1);

namespace Phpdup\Tests\Integration\Parallel;

use Phpdup\Extraction\Block;
use Phpdup\Persistence\IndexStore;
use Phpdup\Util\Framing;

/**
 * sh-27 (php-dup-finder-shell-029) row-reading aid, shared by every worker
 * seam pin in this directory.
 *
 * The cold path now ships ONE frame per file: a `blockfile` row carries the
 * file's whole block list as a scalar envelope payload (the historic
 * per-block `block` rows survive only on the monster-file fallback). Tests
 * that census blocks therefore flatten through the ONE store-side screen —
 * the same validation the persistence tier runs — so a pin that forgets to
 * decode can never accidentally pass on the new shape.
 */
trait PerFileRows
{
    /**
     * @param list<array<string, mixed>> $rows
     * @return list<Block>
     */
    protected function blocksFromRows(array $rows): array
    {
        $blocks = [];
        foreach ($rows as $row) {
            if ($row['type'] === 'block' && isset($row['block'])) {
                /** @var Block $block */
                $block = $row['block'];
                $blocks[] = $block;
            } elseif ($row['type'] === Framing::ROW_BLOCK_FILE) {
                foreach (IndexStore::decodeBlockFileBlob($row['payload'] ?? null, (string) $row['file']) as $block) {
                    $blocks[] = $block;
                }
            }
        }
        return $blocks;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<string, list<Block>>
     */
    protected function blocksByFileFromRows(array $rows): array
    {
        $byFile = [];
        foreach ($this->blocksFromRows($rows) as $block) {
            $byFile[$block->file][] = $block;
        }
        return $byFile;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<string>
     */
    protected function blockNamesFromRows(array $rows): array
    {
        return array_map(static fn (Block $b): string => (string) $b->name, $this->blocksFromRows($rows));
    }

    /**
     * Count of per-file envelope rows — the sh-27 census that pins the
     * cold path's one-frame-per-file law (rows count FILES, never blocks).
     *
     * @param list<array<string, mixed>> $rows
     */
    protected function envelopeRowCount(array $rows): int
    {
        return count(array_filter($rows, static fn (array $r): bool => $r['type'] === Framing::ROW_BLOCK_FILE));
    }
}
