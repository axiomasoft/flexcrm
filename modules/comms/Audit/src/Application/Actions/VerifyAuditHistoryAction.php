<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Application\Actions;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Audit\Application\Ports\AuditLogRepository;
use FlexCrm\Modules\Audit\Application\Ports\AuditSeals;
use FlexCrm\Modules\Audit\Application\Services\AuditMerkleVerifier;
use FlexCrm\Modules\Audit\Domain\AuditCursor;
use FlexCrm\Modules\Audit\Domain\AuditRedactor;
use RuntimeException;

final readonly class VerifyAuditHistoryAction
{
    public function __construct(
        private AuditLogRepository $log,
        private AuditSeals $seals,
        private AuditMerkleVerifier $verifier,
    ) {}

    public function handle(ScopeContext $scope, ?string $eventId): int
    {
        if ($eventId !== null) {
            if (!AuditRedactor::uuid($eventId)) {
                throw new RuntimeException('Invalid audit event ID.');
            }
            $row = $this->log->event($scope, $eventId) ?? throw new RuntimeException('Audit event is unavailable.');
            if (!$this->verify($scope, $row)) {
                throw new RuntimeException('Audit event has no finalized seal.');
            }

            return 1;
        }

        $count = 0;
        $cursor = new AuditCursor();
        $upper = null;
        do {
            $page = $this->log->export($scope, $cursor, 1000, $upper);
            $upper = $page['snapshot_xmin'];
            foreach ($page['events'] as $row) {
                if ($this->verify($scope, $row)) {
                    $count++;
                }
                $cursor = AuditCursor::after($row);
            }
        } while (count($page['events']) === 1000);
        if ($count === 0) {
            throw new RuntimeException('No audit records were verified.');
        }

        return $count;
    }

    private function verify(ScopeContext $scope, array $row): bool
    {
        $proof = $this->seals->proof($scope, $row['id'], $row['created_at']);
        if ($proof === null) {
            return false;
        }
        $this->verifier->verify($row, $proof);

        return true;
    }
}
