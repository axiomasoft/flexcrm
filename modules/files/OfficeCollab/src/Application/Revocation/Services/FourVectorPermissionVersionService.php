<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Application\Revocation\Services;

use FlexCrm\Modules\OfficeCollab\Contracts\PermissionVersionBumpPort;
use FlexCrm\Modules\OfficeCollab\Domain\Revocation\ControlPublisher;
use FlexCrm\Modules\OfficeCollab\Domain\Revocation\FourVector;
use FlexCrm\Modules\OfficeCollab\Domain\Revocation\PermissionChanged;
use FlexCrm\Modules\OfficeCollab\Domain\Revocation\PermissionScope;
use FlexCrm\Modules\OfficeCollab\Domain\Revocation\PermissionVersionsRepository;
use FlexCrm\Modules\OfficeCollab\Domain\Revocation\StalePermissionVersion;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Log;
use LogicException;
use Throwable;

final readonly class FourVectorPermissionVersionService implements PermissionVersionBumpPort
{
    public function __construct(private PermissionVersionsRepository $versions, private ControlPublisher $control) {}

    public function bump(ConnectionInterface $db, string $company, PermissionScope $scope): PermissionChanged
    {
        if (!$db instanceof Connection || $db->transactionLevel() < 1) {
            throw new LogicException('Collaboration bumps require an active PostgreSQL transaction.');
        }
        $change = $this->versions->bump($db, $company, $scope);
        $db->afterCommit(fn () => $this->publish($change));

        return $change;
    }

    public function assertCurrent(
        ConnectionInterface $db,
        string $company,
        string $drive,
        string $node,
        string $subject,
        string $subjectType,
        FourVector $expected,
    ): void {
        $drive = PermissionScope::forVector('drive', $drive);
        $node = PermissionScope::forVector('node', $node);
        $subject = PermissionScope::forVector('subject', $subject, $subjectType);
        $this->versions->lockForWrite($db, $company, [PermissionScope::forVector('global'), $drive, $node, $subject]);
        $current = $this->versions->current($db, $company, $drive, $node, $subject);
        if ($expected->toArray() !== $current->toArray()) {
            throw new StalePermissionVersion('STALE_PERMISSION_VERSION');
        }
    }

    public function publishPendingAfterCommit(Connection $db, string $company): void
    {
        $changes = $this->versions->pending($db, $company);
        if ($changes === []) {
            return;
        }
        $db->afterCommit(function () use ($changes): void {
            foreach ($changes as $change) {
                if (!$this->publish($change)) {
                    break;
                }
            }
        });
    }

    public function reconcile(ConnectionInterface $db): int
    {
        if ($db->transactionLevel() !== 0) {
            throw new LogicException('Collaboration control delivery requires an idle connection.');
        }
        $sent = 0;
        foreach ($this->versions->pending($db) as $change) {
            if (!$this->publish($change)) {
                break;
            }
            $this->versions->acknowledge($db, $change);
            $sent++;
        }

        return $sent;
    }

    private function publish(PermissionChanged $change): bool
    {
        try {
            $this->control->publish($change);
            return true;
        } catch (Throwable $failure) {
            Log::warning('Collaboration permission control is pending delivery.', ['failure' => $failure::class]);
            return false;
        }
    }
}
