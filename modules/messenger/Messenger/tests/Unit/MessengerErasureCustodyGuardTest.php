<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Tests\Unit;

use Chatom\Messages\Contracts\Messages;
use FlexChassis\Kernel\Scope\{SchemaSearchPath, ScopeContext, ScopeMode};
use FlexCrm\Modules\Messenger\Infrastructure\Erasure\MessengerSubjectErasureHandler;
use FlexCrm\Modules\Notifications\Contracts\RealtimeBroker;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class MessengerErasureCustodyGuardTest extends TestCase
{
    public function testHeldAttachmentPreservesChatomAttachmentCustodyRowWhileUnheldIsDeleted(): void
    {
        $heldIntentId = '01950000-0000-7000-8000-000000000101';
        $heldNodeId = '01950000-0000-7000-8000-000000000102';
        $freeIntentId = '01950000-0000-7000-8000-000000000201';
        $freeNodeId = '01950000-0000-7000-8000-000000000202';
        $subjectId = '01950000-0000-7000-8000-000000000301';

        $deletedChatomIds = [];
        $updatedIntentIds = [];
        $deletedIntentIds = [];

        $intents = new Collection([
            (object) [
                'id' => $heldIntentId,
                'pointer' => 'vaulter:'.$heldNodeId.':01950000-0000-7000-8000-000000000103:'.str_repeat('a', 64),
                'state' => 'bound',
            ],
            (object) [
                'id' => $freeIntentId,
                'pointer' => 'vaulter:'.$freeNodeId.':01950000-0000-7000-8000-000000000203:'.str_repeat('b', 64),
                'state' => 'bound',
            ],
        ]);

        $db = $this->createStub(ConnectionInterface::class);
        $db->method('table')->willReturnCallback(function (string $table) use (
            $intents,
            &$deletedChatomIds,
            &$updatedIntentIds,
            &$deletedIntentIds,
        ): Builder {
            $builder = $this->createStub(Builder::class);
            $idFilter = null;

            $builder->method('where')->willReturnCallback(static function (string $col, mixed $val) use ($builder, &$idFilter): Builder {
                if ($col === 'id') {
                    $idFilter = (string) $val;
                }

                return $builder;
            });
            $builder->method('orderBy')->willReturn($builder);
            $builder->method('limit')->willReturn($builder);
            $builder->method('lock')->willReturn($builder);
            $builder->method('get')->willReturn($intents);
            $builder->method('delete')->willReturnCallback(static function () use ($table, &$idFilter, &$deletedChatomIds, &$deletedIntentIds): int {
                if ($table === 'messenger.chatom_msg_attachments') {
                    $deletedChatomIds[] = $idFilter;
                } elseif ($table === 'messenger.msg_attachment_intents') {
                    $deletedIntentIds[] = $idFilter;
                }

                return 1;
            });
            $builder->method('update')->willReturnCallback(static function (array $values) use ($table, &$idFilter, &$updatedIntentIds): int {
                if ($table === 'messenger.msg_attachment_intents') {
                    $updatedIntentIds[$idFilter] = $values;
                }

                return 1;
            });

            return $builder;
        });

        $handler = new MessengerSubjectErasureHandler(
            $db,
            $this->createStub(Messages::class),
            $this->createStub(RealtimeBroker::class),
            static fn (): array => [],
        );
        $scope = new ScopeContext(
            'flexcrm',
            '01950000-0000-7000-8000-000000000001',
            'inc-1',
            '01950000-0000-7000-8000-000000000002',
            ScopeMode::System,
            ['01950000-0000-7000-8000-000000000002'],
            null,
            null,
            SchemaSearchPath::from(['messenger', 'notifications', 'integration', 'ext', 'pg_temp']),
            scopeGucNoun: 'company',
        );

        $method = new ReflectionMethod($handler, 'purgeAttachments');
        $count = $method->invoke($handler, $scope, $subjectId, [$heldNodeId => true]);

        self::assertSame(2, $count);
        self::assertSame([$freeIntentId], $deletedChatomIds, 'Held attachment must NOT be deleted from chatom_msg_attachments.');
        self::assertSame([$freeIntentId], $deletedIntentIds);
        self::assertSame([
            $heldIntentId => ['actor_id' => MessengerSubjectErasureHandler::DELETED_USER, 'waveform' => null],
        ], $updatedIntentIds);
    }
}
