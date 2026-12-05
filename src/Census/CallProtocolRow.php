<?php
declare(strict_types=1);

namespace Phpdup\Census;

/**
 * One reported shared call-protocol row (item 3.5): the ordered callee
 * names of the maximal window, its corpus support, canonical location
 * samples, and the per-slot table of differing constant arguments
 * ("Report each protocol with its sites and a table of constant
 * arguments that differ").
 *
 * argDiff rows are slot-major and value-ordered deterministically:
 * {slot, call, values: list<{token, sites}>, none} where `values`
 * counts the constant-argument witnesses seen at that slot ACROSS THE
 * FULL CORPUS (the miner's per-token caps bound one occurrence, the
 * census counters themselves are corpus-complete — a 79/80 split like
 * the doc's cURL story surfaces in full) and `none` counts the
 * occurrences of the window that carried no token there (holes). The
 * table lists at most ARG_VALUES_PER_SLOT tokens per slot, count desc
 * then token asc — "a table of constant arguments that differ" is the
 * letter this row serves.
 */
final class CallProtocolRow
{
    /** Distinct argument tokens listed per slot (counts, disclosed). */
    public const ARG_VALUES_PER_SLOT = 8;

    /**
     * @param list<string> $names
     * @param list<string> $locations
     * @param list<array{slot:int,call:string,values:list<array{token:string,sites:int}>,none:int}> $argDiff
     */
    public function __construct(
        public readonly array $names,
        public readonly int $length,
        public readonly int $sites,
        public readonly int $files,
        public readonly array $locations,
        public readonly array $argDiff,
    ) {
        // roster-S08 fence (fixes roster-042): `length` is derived redundancy
        // beside `$names`, so the door cross-checks it — the CLAUDE.md promoted-
        // validation rule, in the sibling tree's refusal idiom (HelperCopy's ctor
        // guards) with the roster-S47 static message grammar (Invalid <Class>
        // <field> (expected …), no interpoland: the sentence states the law).
        // ONLY length is name-parallel: `locations` is the capped sample (a
        // shorter list is the norm, never equal by law) and `argDiff` the sparse
        // slot-major table; the names/lines/args index-parallel law is the
        // INGEST door's (CallSequenceCensus::recordList, roster-S06), not this
        // row's — guarding those counts would refuse rows the producer mints.
        if ($length !== count($names)) {
            throw new \InvalidArgumentException('Invalid CallProtocolRow length (expected count of names)');
        }
    }
}
