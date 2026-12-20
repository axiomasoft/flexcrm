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

    public function test_envelope_create_and_audit_view_do_not_bypass_party_restriction(): void
    {
        $capture = [];
        $makeBuilder = function () use (&$capture): Builder {
            $sub = $this->createMock(Builder::class);
            $sub->method('selectRaw')->willReturnSelf();
            $sub->method('from')->willReturnSelf();
            $sub->method('whereColumn')->willReturnSelf();
            $sub->method('where')->willReturnCallback(function (mixed $col, mixed $val = null) use (&$capture, $sub): Builder {
                $capture[] = [$col, $val];

                return $sub;
            });

            $builder = $this->createMock(Builder::class);
            $builder->method('where')->willReturnSelf();
            $builder->method('whereRaw')->willReturnSelf();
            $builder->method('whereExists')->willReturnCallback(static function (callable $cb) use ($sub, $builder): Builder {
                $cb($sub);

                return $builder;
            });
            $builder->method('exists')->willReturn(false);

            return $builder;
        };

        $creatorProof = $this->createMock(AccessProof::class);
        $creatorProof->method('allows')->willReturnCallback(
            static fn (string $perm): bool => in_array($perm, ['files.signing.safe.view', 'workflows.signing.envelope.create'], true),
        );
        $creatorProof->method('companyId')->willReturn('00000000-0000-7000-8000-000000000020');
        $creatorProof->method('actorId')->willReturn('00000000-0000-7000-8000-000000000030');

        $db = $this->createMock(ConnectionInterface::class);
        $db->method('table')->willReturnCallback(fn () => $makeBuilder());

        $query = new CheckSigningSafeAccessQuery();
        $_ = $query->evaluate($db, $creatorProof, 'read', [[
            'checkRef' => 'c1',
            'sourceRef' => [
                'nodeId' => '00000000-0000-7000-8000-000000000013',
                'revisionKind' => 'file',
                'revisionId' => '00000000-0000-7000-8000-000000000024',
            ],
            'sourceDigest' => '1abf0a9d14366178df9d1837ce412e8ab8f63f3900ae9b665a8ebf7d51e562a3',
        ]]);
        self::assertContains(['p.identity_ref', '00000000-0000-7000-8000-000000000030'], $capture);

        $capture = [];
        $auditorProof = $this->createMock(AccessProof::class);
        $auditorProof->method('allows')->willReturnCallback(
            static fn (string $perm): bool => in_array($perm, ['files.signing.safe.download', 'audit.log.view'], true),
        );
        $auditorProof->method('companyId')->willReturn('00000000-0000-7000-8000-000000000020');
        $auditorProof->method('actorId')->willReturn('00000000-0000-7000-8000-000000000030');

        $_ = $query->evaluate($db, $auditorProof, 'download', [[
            'checkRef' => 'c2',
            'sourceRef' => [
                'nodeId' => '00000000-0000-7000-8000-000000000013',
                'revisionKind' => 'file',
                'revisionId' => '00000000-0000-7000-8000-000000000024',
            ],
            'sourceDigest' => '1abf0a9d14366178df9d1837ce412e8ab8f63f3900ae9b665a8ebf7d51e562a3',
        ]]);
        self::assertContains(['p.identity_ref', '00000000-0000-7000-8000-000000000030'], $capture);
    }
}
