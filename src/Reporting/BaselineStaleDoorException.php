<?php
declare(strict_types=1);

namespace Phpdup\Reporting;

/**
 * The baseline stale-door: an empty, unreadable or non-decodable baseline
 * file is invalid INPUT with a named repair (delete it to take a first-run
 * baseline, or re-accept one with --baseline-out), not a runtime death —
 * the once-055 contract, shared by every door-level arm of
 * {@see BaselineStore::readBaseline()} and {@see BaselineStore::readDispositions()}.
 *
 * The exception code 2 is the console surface's exit-2 invalid-invocation
 * mapping and stays exactly as the CLI contract documents it.
 *
 * sh-19 (php-dup-finder-shell-019): the door used to ride a bare
 * \RuntimeException carrying that code, and the two mid-REPAIR callers
 * identified it with `getCode() === 2` — a test any unrelated code-2
 * RuntimeException passes, laundering a foreign failure through the
 * door's warn-and-heal arm. Callers catch THIS type now; the code stays 2
 * only because it is the user-visible exit contract, never as identity.
 */
final class BaselineStaleDoorException extends \RuntimeException
{
    /** The CLI's exit-2 invalid-invocation code the console surface maps. */
    public const EXIT_CODE = 2;

    public function __construct(string $message, int $code = self::EXIT_CODE)
    {
        parent::__construct($message, $code);
    }
}
