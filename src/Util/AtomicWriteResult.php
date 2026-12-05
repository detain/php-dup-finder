<?php
declare(strict_types=1);

namespace Phpdup\Util;

/**
 * The outcome of one {@see AtomicFileWriter::writeTempAtomic()} publish.
 *
 * An immutable record, never an exception: the store family answers a
 * refused write by COUNTING it and carrying on ("a cache must never
 * abort a run"), while the report/apply/baseline writers answer the
 * SAME geometry by THROWING with a writer-specific sentence. One
 * discipline, two grammars — the venue decides WHAT happened, each
 * caller renders its own contract from these facts.
 *
 * Which leg failed is the caller's whole translation surface:
 *  - {@see LEG_CREATE}  the exclusive temp name could not be opened;
 *  - {@see LEG_LOCK}    the temp could not be flock()'d;
 *  - {@see LEG_STREAM}  the bytes did not all land (short write, failed
 *    flush, or — when {@see $fsyncFailed} names it — a failed fsync);
 *  - {@see LEG_LANDED}  the closed file disagrees with the write count
 *    (the write return is not truth until the landed size agrees);
 *  - {@see LEG_PUBLISH} rename() refused the handover — the trusted name
 *    keeps its previous bytes.
 *
 * A refused MODE leg is not a failure of the publish: the bytes landed
 * (contentOk stays true) and {@see $modeRefused} records that the
 * privacy lockdown did not — exactly the once-S89 posture, counted by
 * whoever owns the family tally, never decided here.
 */
final class AtomicWriteResult
{
    public const LEG_CREATE  = 'create';
    public const LEG_LOCK    = 'lock';
    public const LEG_STREAM  = 'stream';
    public const LEG_LANDED  = 'landed';
    public const LEG_PUBLISH = 'publish';

    /**
     * @param bool   $contentOk       whether the bytes stand complete under the final name
     * @param bool   $modeRefused     the privacy leg ran and failed (only meaningful when $contentOk)
     * @param string $failedLeg       one of the LEG_* constants, '' when the publish succeeded
     * @param string $temp            the temp path this publish minted (failure sentences name it)
     * @param int    $expected        bytes the payload promised
     * @param int    $written         bytes the stream reports taking
     * @param int    $landed          bytes the closed temp actually holds ({@see LEG_LANDED})
     * @param bool   $fsyncFailed     the durability leg refused (folds into the stream sentence)
     * @param string $diagnostic      the captured stream diagnostic for the failing leg ('' when none)
     * @param bool   $tempLittered    a failed publish could not remove its own temp
     * @param string $litterDiagnostic the unlink's captured diagnostic ({@see $tempLittered})
     */
    public function __construct(
        public readonly bool $contentOk,
        public readonly bool $modeRefused = false,
        public readonly string $failedLeg = '',
        public readonly string $temp = '',
        public readonly int $expected = 0,
        public readonly int $written = 0,
        public readonly int $landed = 0,
        public readonly bool $fsyncFailed = false,
        public readonly string $diagnostic = '',
        public readonly bool $tempLittered = false,
        public readonly string $litterDiagnostic = '',
    ) {
    }
}
