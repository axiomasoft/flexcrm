<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Infrastructure\EditorPro\Repositories;

use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Files\FilesDrivePrincipal;
use FlexCrm\Modules\DocumentVault\Infrastructure\Wire\ReadProjectWriteScopeClient;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Vaulter\Drive\Access\OperationGuard;
use Vaulter\Drive\DriveHandle;
use Vaulter\Drive\Enums\Access\Ability;
use Vaulter\Drive\Enums\Operations\OperationKind;
use Vaulter\Drive\Exceptions\Nodes\NodeNotFoundException;
use Vaulter\Drive\Exceptions\PermissionDeniedException;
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
        private ?ReadProjectWriteScopeClient $projects = null,
        private ?StateMachineSqlGuard $sqlGuard = null,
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

        $db = $this->database->connection('pgsql');
        $operation = function (Connection $db) use ($scope, $actor, $nodeId, $ability, $kind, $work): mixed {
            if ($actor instanceof FilesDrivePrincipal) {
                $actor->assertCurrent($db);
            }
            $node = Node::query()->useWritePdo()->where('tenant_id', $scope->scopeId)->whereKey($nodeId)
                ->where('kind', 'document')->whereNull('trashed_at')->first();
            $drive = $node?->storage()->first();
            $handle = $drive === null ? null : $this->vaulter->findDriveById($drive->id);
            if ($node === null || $drive === null || $handle === null) {
                throw new NotFoundHttpException();
            }
            $context = DriveContext::for($drive, Actor::user($actor), (string) Str::uuid7());
            try {
                $this->access->authorize($context, $ability, $node, $kind);
            } catch (NodeNotFoundException) {
                throw new NotFoundHttpException();
            } catch (PermissionDeniedException) {
                throw new AccessDeniedHttpException();
            }

            $result = ($kind === OperationKind::Mutation && $this->sqlGuard !== null)
                ? $this->sqlGuard->runGuarded(
                    'vaulter.document.editor',
                    [
                        'files.v_idempotency_keys',
                        'files.v_document_exchange_jobs',
                        'files.v_document_suggestions',
                        'files.v_document_revisions',
                    ],
                    static fn (): mixed => $work($db, $handle->actingAs($actor), $node, $context),
                    $db,
                )
                : $work($db, $handle->actingAs($actor), $node, $context);
            if ($actor instanceof FilesDrivePrincipal) {
                $actor->assertCurrent($db);
            }

            return $result;
        };
        if (!$actor instanceof FilesDrivePrincipal) {
            return $this->transaction->run($db, $scope, $operation);
        }
        $project = $this->projects ?? throw new AccessDeniedHttpException();
        $drive = $this->transaction->run($db, $scope, static fn (Connection $db) => $db->table('files.v_nodes')
            ->where('tenant_id', $scope->scopeId)->where('id', $nodeId)->where('kind', 'document')
            ->whereNull('trashed_at')->value('drive_id'));
        if (!is_string($drive)) {
            throw new NotFoundHttpException();
        }
        $needsWrite = $kind === OperationKind::Mutation || !in_array($ability, [Ability::View, Ability::Download], true);
        if ($needsWrite) {
            if (!$actor->can(FilesDrivePrincipal::WRITE) || $actor->seatPoolEpoch === null) {
                throw new AccessDeniedHttpException();
            }

            return $this->retryLockNotAvailable(
                static fn (): mixed => $project->room($scope, $drive, $nodeId, $operation),
            );
        }
        if (!$actor->can(FilesDrivePrincipal::READ) && !$actor->can(FilesDrivePrincipal::WRITE)) {
            throw new AccessDeniedHttpException();
        }

        return $this->retryLockNotAvailable(
            static fn (): mixed => $project->read($scope, $drive, $operation),
        );
    }

    /**
     * @template T
     * @param callable(): T $call
     * @return T
     */
    private function retryLockNotAvailable(callable $call): mixed
    {
        for ($attempt = 1; ; ++$attempt) {
            try {
                return $call();
            } catch (QueryException $e) {
                $sqlState = $e->errorInfo[0] ?? $e->getCode();
                if ($sqlState !== '55P03' || $attempt >= 25) {
                    throw $e;
                }
                usleep(random_int(50_000, 120_000));
            }
        }
    }
}
