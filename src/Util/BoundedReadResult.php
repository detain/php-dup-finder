<?php
declare(strict_types=1);

namespace Phpdup\Util;

/**
 * The outcome of one {@see BoundedFileRead::readManifest()} leg — an
 * immutable record, never an exception (the AtomicWriteResult house
 * idiom: the venue decides WHAT happened, each caller renders its own
 * honest-degrade sentence from these facts).
 *
 * Which leg refused is the caller's whole translation surface:
 *  - {@see LEG_STAT}    the size stat itself refused (the file vanished
 *    between the door's is_file() gate and this read — the historical
 *    "unreadable" arm, byte-identical wording);
 *  - {@see LEG_BUDGET}  the file is larger than
 *    {@see BoundedFileRead::MAX_MANIFEST_BYTES} and was refused BEFORE
 *    its bytes were absorbed (the new budget arm; the door's note names
 *    the budget);
 *  - {@see LEG_READ}    the stream refused a file whose size was
 *    admissible (permissions, device trouble — also the historical
 *    "unreadable" arm).
 *
 * `$failedLeg` is '' exactly when `$contents` holds the admitted bytes;
 * a refused read carries '' contents and NEVER half-read bytes — an
 * over-budget file is not present at all to the caller.
 */
final class BoundedReadResult
{
    public const LEG_STAT   = 'stat';
    public const LEG_BUDGET = 'budget';
    public const LEG_READ   = 'read';

    public function __construct(
        /** one of the LEG_* constants, '' when the bytes were admitted */
        public readonly string $failedLeg = '',
        /** the whole-file bytes ({@see $failedLeg} === '') */
        public readonly string $contents = '',
    ) {
    }

    /** Whether the bytes stand admitted — the door's single branch. */
    public function ok(): bool
    {
        return $this->failedLeg === '';
    }
}
