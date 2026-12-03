<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Tests\Unit;

use FlexCrm\Modules\Sales\Application\Wakeups\Actions\SweepRelationsAction;
use FlexCrm\Modules\Sales\Application\Wakeups\Ports\RelationsSweepPort;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\TestCase;

final class SweepRelationsActionTest extends TestCase
{
    public function testPagesOneThousandEdgesAndVerifiesReferencesInChunksOfFiveHundred(): void
    {
        $db = $this->createStub(ConnectionInterface::class);
        $repo = $this->createMock(RelationsSweepPort::class);
        $rows = [];
        for ($i = 1; $i <= 1000; $i++) {
            $rows[] = ['id' => (string) $i, 'source_type' => 'deal', 'source_id' => 's'.$i, 'target_type' => 'contact', 'target_id' => 't'.$i];
        }
        $repo->expects(self::once())->method('batch')->with($db, 'company', 'previous')->willReturn($rows);
        $repo->expects(self::exactly(4))->method('existsBatch')->willReturnCallback(static function ($db, $company, array $refs): array {
            self::assertCount(500, $refs);

            return ['deal:s1' => false, 'contact:t2' => true];
        });
        $repo->expects(self::once())->method('archive')->with($db, 'company', ['1']);
        $repo->expects(self::once())->method('saveCursor')->with($db, 'company', '1000');
        self::assertSame('1000', (new SweepRelationsAction($repo))->execute($db, 'company', 'previous'));
    }

    public function testMissingLookupResultDoesNotArchiveAnEdge(): void
    {
        $db = $this->createStub(ConnectionInterface::class);
        $repo = $this->createMock(RelationsSweepPort::class);
        $repo->method('batch')->willReturn([
            ['id' => 'edge', 'source_type' => 'deal', 'source_id' => 'existing', 'target_type' => 'remote', 'target_id' => 'unknown'],
        ]);
        $repo->method('existsBatch')->willReturn(['deal:existing' => true]);
        $repo->expects(self::never())->method('archive');

        self::assertNull((new SweepRelationsAction($repo))->execute($db, 'company', null));
    }
}
