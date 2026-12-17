<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Repositories;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Files\FilesDrivePrincipal;
use FlexCrm\Modules\DocumentVault\Domain\Acl\AccessibleNodeRepository;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Queries\AccessibleNodes;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Vaulter\Drive\Enums\Access\Effect;
use Vaulter\Drive\Access\PermissionDriverManager;
use Vaulter\Drive\Access\ValueObjects\AccessScope;
use Vaulter\Drive\Enums\Access\Ability;
use Vaulter\Drive\Models\Drive;

final readonly class PgAccessibleNodeRepository implements AccessibleNodeRepository
{
    public function __construct(
        private DatabaseManager $database,
        private OfficeFilesTransactionContext $transaction,
        private PermissionDriverManager $drivers,
        private AccessibleNodes $nodes,
    ) {}

    public function listIds(ScopeContext $scope, Authorizable $actor, string $drive, ?string $after, int $limit): array
    {
        if (!$actor instanceof FilesDrivePrincipal || $actor->scope !== $scope || !$actor->can(FilesDrivePrincipal::READ)) {
            return [];
        }
        try {
            return $this->transaction->run($this->database->connection('pgsql'), $scope, function (Connection $db) use ($scope, $actor, $drive, $after, $limit): array {
                $actor->assertCurrent($db);
                $storage = Drive::on($db->getName())->useWritePdo()->where('tenant_id', $scope->scopeId)->whereKey($drive)->first();
                if ($storage === null || !in_array($storage->profile, ['company', 'department', 'personal'], true)) {
                    return [];
                }
                $access = AccessScope::forDrive($storage);
                $driver = $this->drivers->forProfile($storage->profile);
                if ($driver->override($actor, $access) === Effect::Deny) {
                    return [];
                }
                $subjects = $this->drivers->subjectsFor($driver, $actor, $access);
                $driveWide = false;
                foreach ($subjects as $subject) {
                    $decision = $driver->resolve($subject, $actor, $access);
                    if ($decision !== null && !$decision->isExpired() && Ability::View->satisfiedBy($decision->effectiveBits())) {
                        $driveWide = true;
                        break;
                    }
                }

                $actor->assertCurrent($db);
                $ids = $this->nodes->listIds($db, $scope->scopeId, $drive, $subjects, $driveWide, $after, $limit);
                $actor->assertCurrent($db);

                return $ids;
            });
        } catch (AuthorizationException|AccessDeniedHttpException) {
            return [];
        }
    }
}
