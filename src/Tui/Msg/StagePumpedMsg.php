<?php
declare(strict_types=1);

namespace Phpdup\Tui\Msg;

use SugarCraft\Core\Msg;

/**
 * Fired by the SugarCraft runtime once per scheduled tick to pump the
 * cooperative {@see \Phpdup\Pipeline\Pipeline::iter()} generator one step.
 *
 * Each handler call advances the pipeline to its next yield point — one
 * pre/post-stage frame, or one mid-stage progress checkpoint. The model
 * then schedules another StagePumpedMsg unless the generator is exhausted.
 *
 * Since once-S72 (php-dup-finder-once-087) the Reporting stage joins the
 * cooperative set: its cost-bounded checkpoints arrive as these messages
 * too, so the report tail streams between repaints instead of freezing the
 * dashboard in one post-cluster pump.
 *
 * Since shell-S14 (php-dup-finder-shell-013) the message carries the
 * repaint-floor verdict made when it was scheduled: $coalesced marks an
 * arrival that landed inside the frame floor and may therefore advance
 * several yields in one dispatch (catch-up, so analysis never serializes
 * on the paint cadence). The marking lives ON THE MESSAGE, not on model
 * state — a scheduled-but-never-dispatched produce closure (tests fish
 * cmds out of returned batches) must not pre-consume a catch-up budget.
 */
final class StagePumpedMsg implements Msg
{
    public function __construct(public readonly bool $coalesced = false) {}
}
