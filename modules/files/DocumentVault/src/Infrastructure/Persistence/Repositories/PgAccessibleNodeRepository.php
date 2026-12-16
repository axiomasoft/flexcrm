<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Repositories;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\DocumentVault\Domain\Acl\AccessibleNodeRepository;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Queries\AccessibleNodes;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Database\Connection;
use Vaulter\Drive\Access\PermissionDriverManager;
use Vaulter\Drive\Access\ValueObjects\AccessScope;
use Vaulter\Drive\Enums\Access\Ability;
use Vaulter\Drive\Models\Drive;

final readonly class PgAccessibleNodeRepository implements AccessibleNodeRepository
{
    public function __construct(
        private AclReadConnection $connections,
        private OfficeFilesTransactionContext $transaction,
        private PermissionDriverManager $drivers,
        private AccessibleNodes $nodes,
    ) {}

    public function listIds(ScopeContext $scope, Authorizable $actor, string $drive, ?string $after, int $limit): array
    {
        try {
            return $this->transaction->run($this->connections->forActor($scope->scopeId, $scope->actorId), $scope, function (Connection $db) use ($scope, $actor, $drive, $after, $limit): array {
                $storage = Drive::on($db->getName())->useWritePdo()->where('tenant_id', $scope->scopeId)->whereKey($drive)->first();
                if ($storage === null) {
                    return [];
                }
                $access = AccessScope::forDrive($storage);
                $driver = $this->drivers->forProfile($storage->profile);
                $subjects = $this->drivers->subjectsFor($driver, $actor, $access);
                $driveWide = false;
                foreach ($subjects as $subject) {
                    $decision = $driver->resolve($subject, $actor, $access);
                    if ($decision !== null && !$decision->isExpired() && Ability::View->satisfiedBy($decision->effectiveBits())) {
                        $driveWide = true;
                        break;
                    }
                }

                return $this->nodes->listIds($db, $scope->scopeId, $drive, $subjects, $driveWide, $after, $limit);
            });
        } catch (AuthorizationException) {
            return [];
        }
    }
}
