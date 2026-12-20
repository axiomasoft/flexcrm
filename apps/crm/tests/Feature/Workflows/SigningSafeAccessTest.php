<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\Workflows;

use FlexCrm\Modules\Organization\Contracts\AccessProof;
use FlexCrm\Modules\Workflows\Application\Queries\CheckSigningSafeAccessQuery;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use PHPUnit\Framework\TestCase;

final class SigningSafeAccessTest extends TestCase
{
    public function test_query_denies_all_items_without_action_capability_without_touching_database(): void
    {
        $proof = $this->createMock(AccessProof::class);
        $proof->method('allows')->willReturn(false);
        $proof->method('companyId')->willReturn('00000000-0000-7000-8000-000000000020');
        $proof->method('actorId')->willReturn('00000000-0000-7000-8000-000000000030');

        $db = $this->createMock(ConnectionInterface::class);
        $db->expects(self::never())->method('table');

        $query = new CheckSigningSafeAccessQuery();
        $result = $query->evaluate($db, $proof, 'download', [
            [
                'checkRef' => 'item-1',
                'sourceRef' => [
                    'nodeId' => '00000000-0000-7000-8000-000000000013',
                    'revisionKind' => 'file',
                    'revisionId' => '00000000-0000-7000-8000-000000000024',
                ],
                'sourceDigest' => '1abf0a9d14366178df9d1837ce412e8ab8f63f3900ae9b665a8ebf7d51e562a3',
                'envelopeRef' => '00000000-0000-7000-8000-000000000020',
                'partyId' => '00000000-0000-7000-8000-000000000023',
            ],
        ]);

        self::assertSame([['checkRef' => 'item-1', 'allowed' => false]], $result);
    }

    public function test_query_returns_exact_boolean_decision_per_check_ref(): void
    {
        $proof = $this->createMock(AccessProof::class);
        $proof->method('allows')->willReturnCallback(static fn (string $perm): bool => $perm === 'files.signing.safe.view');
        $proof->method('companyId')->willReturn('00000000-0000-7000-8000-000000000020');
        $proof->method('actorId')->willReturn('00000000-0000-7000-8000-000000000030');

        $allowedBuilder = $this->createMock(Builder::class);
        $allowedBuilder->method('where')->willReturnSelf();
        $allowedBuilder->method('whereRaw')->willReturnSelf();
        $allowedBuilder->method('whereExists')->willReturnSelf();
        $allowedBuilder->method('exists')->willReturn(true);

        $deniedBuilder = $this->createMock(Builder::class);
        $deniedBuilder->method('where')->willReturnSelf();
        $deniedBuilder->method('whereRaw')->willReturnSelf();
        $deniedBuilder->method('whereExists')->willReturnSelf();
        $deniedBuilder->method('exists')->willReturn(false);

        $db = $this->createMock(ConnectionInterface::class);
        $db->expects(self::exactly(2))
            ->method('table')
            ->with('workflows.signing_envelopes as e')
            ->willReturnOnConsecutiveCalls($allowedBuilder, $deniedBuilder);

        $query = new CheckSigningSafeAccessQuery();
        $result = $query->evaluate($db, $proof, 'read', [
            [
                'checkRef' => 'visible-source',
                'sourceRef' => [
                    'nodeId' => '00000000-0000-7000-8000-000000000013',
                    'revisionKind' => 'file',
                    'revisionId' => '00000000-0000-7000-8000-000000000024',
                ],
                'sourceDigest' => '1abf0a9d14366178df9d1837ce412e8ab8f63f3900ae9b665a8ebf7d51e562a3',
                'envelopeRef' => '00000000-0000-7000-8000-000000000020',
                'partyId' => '00000000-0000-7000-8000-000000000023',
            ],
            [
                'checkRef' => 'closed-source',
                'sourceRef' => [
                    'nodeId' => '00000000-0000-7000-8000-000000000027',
                    'revisionKind' => 'document',
                    'revisionId' => '00000000-0000-7000-8000-000000000028',
                ],
                'sourceDigest' => 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb',
                'envelopeRef' => '00000000-0000-7000-8000-000000000026',
            ],
        ]);

        self::assertSame([
            ['checkRef' => 'visible-source', 'allowed' => true],
            ['checkRef' => 'closed-source', 'allowed' => false],
        ], $result);
    }
}
