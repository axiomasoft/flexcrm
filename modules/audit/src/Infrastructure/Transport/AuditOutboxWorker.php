<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure\Transport;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Outbox\Consumer\FencedConsumer;
use FlexChassis\Outbox\Contracts\DirtySetSignalInterface;
use FlexChassis\Runtime\ConnectionHygiene;
use FlexCrm\Modules\Audit\Application\Ports\AuditOutboxCarrier;
use FlexCrm\Modules\Audit\Domain\AuditScope;
use Illuminate\Database\ConnectionInterface;
use RuntimeException;
use Throwable;

final readonly class AuditOutboxWorker
{
    public function __construct(
        private ConnectionInterface $db,
        private ConnectionHygiene $hygiene,
        private AuditOutboxCarrier $carrier,
        private DirtySetSignalInterface $signal,
        private FencedConsumer $consumer,
        private AuditIngestor $handler,
    ) {}

    public function handle(ScopeContext $scope, string $workerId, int $limit = 100): int
    {
        AuditScope::requireBound($scope);
        $this->hygiene->assertIdle();
        if (!$scope->scopeMode->isSystem() || $this->db->scalar('SELECT current_user') !== 'comms_social_worker') {
            throw new RuntimeException('Audit outbox consumption requires its worker role.');
        }
        $hint = $this->carrier->relay($scope, $limit);
        if ($hint !== null) {
            try {
                $this->signal->signal($scope->accountId, $hint);
            } catch (Throwable) {
                // Outbox reconciliation will recover a lost Dirty-Set wake-up.
            }
        }

        return $this->consumer->consumeBatch($this->db, $this->handler, $workerId, $limit)->ackedCount;
    }
}
