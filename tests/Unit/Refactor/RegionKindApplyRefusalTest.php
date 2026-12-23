<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Refactor;

use PhpParser\Node;
use PHPUnit\Framework\TestCase;
use Phpdup\Clustering\Cluster;
use Phpdup\Extraction\Block;
use Phpdup\Refactor\ApplyRefusal;
use Phpdup\Refactor\RegionKindApplyRefusal;
use Phpdup\Util\LineRange;

/**
 * output-S04 (php-dup-finder-output-004, -007) — byte-pins for the
 * statement-region door floor. The ruling implemented the region apply
 * pipeline; this refusal class stays as the floor's vocabulary, so its
 * sentences are pinned exactly the way {@see ApplyRefusalFamilyBeltTest}
 * pins the six kind doors and the transactional siblings: these literals
 * ARE the operator-facing text the apply-summary `Skipped:` spine prints,
 * and an edit here must be a disclosed re-pin, never a silent reshape.
 */
final class RegionKindApplyRefusalTest extends TestCase
{
    public function testTheReturnVerdictIsBytePinnedInTheFamilyVoice(): void
    {
        $refusal = RegionKindApplyRefusal::forHazard($this->cluster(), $this->block('if'), 'return');

        $this->assertSame(
            'statement-region members hoist through a wrapped delegating call, but a region whose body returns '
            . 'to the enclosing scope or binds a caller variable by reference cannot be answered through that '
            . 'call, so the affected region clusters are refused while clean regions apply: refusing cluster '
            . 'R-f1 — the if block at lines 3-9 in x.php (<if>) cannot hoist: a `return` inside the region hands '
            . 'control and a value back to the enclosing function, and the call statement at its site would '
            . 'swallow both — the applied tree would keep running as if the early exit never happened. '
            . 'The tree is unchanged; no files were written.',
            $refusal->getMessage(),
        );
    }

    public function testTheByRefVerdictIsBytePinnedInTheFamilyVoice(): void
    {
        $refusal = RegionKindApplyRefusal::forHazard($this->cluster(), $this->block('foreach'), 'byref');

        $this->assertSame(
            'statement-region members hoist through a wrapped delegating call, but a region whose body returns '
            . 'to the enclosing scope or binds a caller variable by reference cannot be answered through that '
            . 'call, so the affected region clusters are refused while clean regions apply: refusing cluster '
            . 'R-f1 — the foreach block at lines 3-9 in x.php (<foreach>) cannot hoist: a by-ref binding inside '
            . 'the region would rebind through the artifact parameter copy, so reference writes that reached '
            . 'caller variables at the original site would die silently at landing. '
            . 'The tree is unchanged; no files were written.',
            $refusal->getMessage(),
        );
    }

    public function testTheDoctrineLeadMirrorsTheClassKindVoice(): void
    {
        // Acceptance 2 (php-dup-finder-output-007): the residue speaks the
        // kind-door doctrine-led lead + the transactional 'refusing cluster'
        // skeleton + the tree clause — the same shape ClassKindApplyRefusal
        // and the once-S03 door print. Pin the three structural seats.
        $message = RegionKindApplyRefusal::forHazard($this->cluster(), $this->block('if'), 'return')->getMessage();
        $this->assertStringStartsWith('statement-region members hoist through', $message, 'doctrine-led CORE lead');
        $this->assertStringContainsString(': refusing cluster R-f1 — ', $message, 'the shared transactional skeleton');
        $this->assertStringEndsWith('The tree is unchanged; no files were written.', $message, 'the closing state clause');
    }

    public function testTheFamilyCatchSurfacesHold(): void
    {
        $refusal = RegionKindApplyRefusal::forHazard($this->cluster(), $this->block('if'), 'return');
        $this->assertInstanceOf(RegionKindApplyRefusal::class, $refusal, 'callers receive the named type');
        $this->assertInstanceOf(ApplyRefusal::class, $refusal, 'the family is catchable as one root');
        $this->assertInstanceOf(\RuntimeException::class, $refusal, 'every pre-existing catch surface stays valid');
    }

    public function testAnUnknownHazardFailsFast(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('RegionKindApplyRefusal: unknown region hazard goto');
        RegionKindApplyRefusal::forHazard($this->cluster(), $this->block('if'), 'goto');
    }

    public function testTheWriteBackLegDoesNotExtendTheFamilyRoster(): void
    {
        // O-03 (php-dup-finder-output-003): the write-back refusals speak
        // in the extractor's OWN inline voice (the O-02 constant-row
        // precedent), not through this family — forHazard's roster stays
        // 'return'/'byref', and any caller that tried to route the new
        // class here fails fast exactly like an invented hazard. The two
        // byte-pinned sentences above are the family's whole statement-
        // region vocabulary and an arm added here would silently re-home
        // the door's text, which is a disclosed re-pin decision, never a
        // side effect.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('RegionKindApplyRefusal: unknown region hazard writeback');
        RegionKindApplyRefusal::forHazard($this->cluster(), $this->block('if'), 'writeback');
    }

    public function testTheWriteBackGateSentenceIsTheReportersRosterEntry(): void
    {
        // The owner-visible CLI text for the cold face is the reporter's
        // UNSAFE_REASONS row (the '# Skipped:' spine prints it verbatim);
        // pin the seat the integration legs assert against, so a wording
        // drift here fails the belt before the CLI test silently re-hunts
        // for a moved substring.
        $reflection = new \ReflectionClass(\Phpdup\Reporting\RefactorPatchReporter::class);
        $reasons = $reflection->getConstant('UNSAFE_REASONS');
        $this->assertIsArray($reasons);
        $this->assertSame(
            'member region reassigns a caller variable the hoist strands in its local copy',
            $reasons['writeback'] ?? null,
        );
        $this->assertSame('writeback', array_key_last($reasons),
            'the new reason sits LAST in the roster: first-match order keeps every existing verdict byte-identical');
    }

    private function cluster(): Cluster
    {
        return new Cluster('R-f1', [$this->block('if')], 1.0, false);
    }

    private function block(string $kind): Block
    {
        return new Block('x.php', new LineRange(3, 9), $kind, null, null, null, new Node\Stmt\Nop());
    }
}
