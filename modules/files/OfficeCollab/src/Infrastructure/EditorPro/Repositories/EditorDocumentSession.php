<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro\Repositories;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Vaulter\Drive\Access\OperationGuard;
use Vaulter\Drive\DriveHandle;
use Vaulter\Drive\Enums\Access\Ability;
use Vaulter\Drive\Enums\Operations\OperationKind;
use Vaulter\Drive\Models\Node;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Drive\Vaulter;
use Vaulter\ValueObjects\Access\Actor;

final readonly class EditorDocumentSession
{
    public function __construct(
        private DatabaseManager $database,
        private OfficeFilesTransactionContext $transaction,
        private Vaulter $vaulter,
        private OperationGuard $access,
    ) {}

    /**
     * @template T
     * @param callable(Connection, DriveHandle, Node, DriveContext): T $work
     * @return T
     */
    public function run(ScopeContext $scope, Authorizable $actor, string $nodeId, Ability $ability, OperationKind $kind, callable $work): mixed
    {
        if (!$actor instanceof Authenticatable || $scope->scopeMode->isSystem()
            || $scope->actorId === null || $scope->activeRoleId === null || (string) $actor->getAuthIdentifier() !== $scope->actorId) {
            throw new AccessDeniedHttpException();
        }
        if (!Str::isUuid($nodeId)) {
            throw new NotFoundHttpException();
        }

        return $this->transaction->run($this->database->connection('pgsql'), $scope, function (Connection $db) use ($scope, $actor, $nodeId, $ability, $kind, $work): mixed {
            $node = Node::query()->useWritePdo()->where('tenant_id', $scope->scopeId)->whereKey($nodeId)
                ->where('kind', 'document')->whereNull('trashed_at')->first();
            $drive = $node?->storage()->first();
            $handle = $drive === null ? null : $this->vaulter->findDriveById($drive->id);
            if ($node === null || $drive === null || $handle === null) {
                throw new NotFoundHttpException();
            }
            $context = DriveContext::for($drive, Actor::user($actor), (string) Str::uuid7());
            $this->access->authorize($context, $ability, $node, $kind);

            return $work($db, $handle->actingAs($actor), $node, $context);
        });
    }
}
