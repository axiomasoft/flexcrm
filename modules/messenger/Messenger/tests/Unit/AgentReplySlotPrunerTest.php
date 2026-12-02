<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Tests\Unit;

use Carbon\CarbonImmutable;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Space;
use FlexCrm\Modules\Messenger\Application\Ports\AgentReplyRetention;
use FlexCrm\Modules\Messenger\Infrastructure\Chatom\AgentReplySlotPruner;
use PHPUnit\Framework\TestCase;

final class AgentReplySlotPrunerTest extends TestCase
{
    public function testDrainsCommittedChangesBeforeAttemptingSlots(): void
    {
        $retention = $this->createMock(AgentReplyRetention::class);
        $definitions = $this->createStub(SpaceDefinitions::class);
        $definitions->method('all')->willReturn([(new Space)->id('default')]);
        $cutoff = CarbonImmutable::parse('2026-10-01T00:00:00Z');
        $events = [];
        $retention->expects($this->exactly(2))->method('deleteChanges')->with('default', $cutoff, 1000)
            ->willReturnCallback(static function () use (&$events): int {
                $events[] = 'changes';

                return count($events) === 1 ? 1000 : 1;
            });
        $retention->expects($this->once())->method('deleteSlots')->with('default', $cutoff, 1000)
            ->willReturnCallback(static function () use (&$events): int {
                $events[] = 'slots';

                return 2;
            });

        self::assertSame('Pruned 1001 committed reply change(s) and 2 committed reply slot(s).', (new AgentReplySlotPruner($retention))->prune($definitions, $cutoff));
        self::assertSame(['changes', 'changes', 'slots'], $events);
    }
}
