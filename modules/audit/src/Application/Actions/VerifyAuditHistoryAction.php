<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Application\Actions;

use DateTimeImmutable;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Audit\Application\Ports\AuditLogRepository;
use FlexCrm\Modules\Audit\Application\Ports\AuditSeals;
use FlexCrm\Modules\Audit\Application\Services\AuditMerkleVerifier;
use FlexCrm\Modules\Audit\Domain\AuditCursor;
use FlexCrm\Modules\Audit\Domain\AuditPartition;
use FlexCrm\Modules\Audit\Domain\AuditRedactor;
use RuntimeException;

final readonly class VerifyAuditHistoryAction
{
    public function __construct(
        private AuditLogRepository $log,
        private AuditSeals $seals,
        private AuditMerkleVerifier $verifier,
    ) {}

    /** @return array{verified: int, unsealed: int} */
    public function handle(ScopeContext $scope, ?string $eventId): array
    {
        if ($eventId !== null) {
            if (!AuditRedactor::uuid($eventId)) {
                throw new RuntimeException('Invalid audit event ID.');
            }
            $row = $this->log->event($scope, $eventId) ?? throw new RuntimeException('Audit event is unavailable.');
            if (!$this->verify($scope, $row)) {
                throw new RuntimeException('Audit event has no finalized seal.');
            }

            return ['verified' => 1, 'unsealed' => 0];
        }

        $verified = $unsealed = 0;
        $finalized = [];
        $cursor = new AuditCursor();
        $upper = null;
        do {
            $page = $this->log->export($scope, $cursor, 1000, $upper);
            $upper = $page['snapshot_xmin'];
            foreach ($page['events'] as $row) {
                $cursor = AuditCursor::after($row);
                $partition = AuditPartition::forDate(new DateTimeImmutable($row['created_at']));
                $through = $finalized[$partition->name] ??= $this->seals->cursor($scope, $partition);
                if ($this->verify($scope, $row)) {
                    $verified++;
                } elseif ($cursor->isAtOrBefore($through)) {
                    throw new RuntimeException('Missing Merkle membership within the finalized audit range for event '.$row['id'].'.');
                } else {
                    $unsealed++;
                }
            }
        } while (count($page['events']) === 1000);

        return ['verified' => $verified, 'unsealed' => $unsealed];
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
