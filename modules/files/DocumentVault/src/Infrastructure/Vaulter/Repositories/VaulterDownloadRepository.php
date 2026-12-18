<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\Repositories;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Files\FilesDrivePrincipal;
use FlexCrm\Modules\DocumentVault\Contracts\DownloadRepository;
use FlexCrm\Modules\DocumentVault\Contracts\VaultScope;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\FilesScope;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\VaulterBlob;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Vaulter\Drive\Access\OperationGuard;
use Vaulter\Drive\Content\ContentAvailabilityGuard;
use Vaulter\Drive\Content\DownloadGuards;
use Vaulter\Drive\Enums\Access\Ability;
use Vaulter\Drive\Enums\Operations\OperationKind;
use Vaulter\Drive\Models\FileRevision;
use Vaulter\Drive\Models\Node;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\ValueObjects\Access\Actor;

final readonly class VaulterDownloadRepository implements DownloadRepository
{
    public function __construct(
        private DatabaseManager $database,
        private OfficeFilesTransactionContext $transaction,
        private OperationGuard $access,
        private ContentAvailabilityGuard $availability,
        private DownloadGuards $guards,
    ) {}

    public function authorize(VaultScope $scope, object $actor, string $nodeId, ?string $revisionId): array
    {
        if (!$actor instanceof Authorizable) {
            throw new NotFoundHttpException();
        }
        $scopeContext = FilesScope::context($scope);

        return $this->transaction->run($this->database->connection('pgsql'), $scopeContext,
            fn (): array => $this->authorizeWithinFrame($scopeContext, $actor, $nodeId, $revisionId));
    }

    /** The signed owner route already holds the tenant and project read frame. */
    public function authorizeCurrent(FilesDrivePrincipal $actor, string $nodeId): array
    {
        if (!$actor->mayDownloadCurrentNode($nodeId)) {
            throw new NotFoundHttpException();
        }
        $actor->assertCurrent($this->database->connection('pgsql'));

        return $this->authorizeWithinFrame($actor->scope, $actor, $nodeId, null);
    }

    /** A pinned URL must authorize the requested revision of this file, never the head. */
    public function authorizeRevision(FilesDrivePrincipal $actor, string $nodeId, string $revisionId): array
    {
        if (!$actor->mayDownloadRevision($nodeId, $revisionId)) {
            throw new NotFoundHttpException();
        }
        $actor->assertCurrent($this->database->connection('pgsql'));

        return $this->authorizeWithinFrame($actor->scope, $actor, $nodeId, $revisionId);
    }

    private function authorizeWithinFrame(ScopeContext $scopeContext, Authorizable $actor, string $nodeId, ?string $revisionId): array
    {
        $actor = Actor::user($actor);
        if ($scopeContext->activeRoleId === null || $scopeContext->actorId === null || (string) $actor->ref()->id !== $scopeContext->actorId) {
            throw new NotFoundHttpException();
        }
        $node = Node::query()->whereKey($nodeId)->where('tenant_id', $scopeContext->scopeId)->whereNull('trashed_at')->first();
        $drive = $node?->storage()->first();
        $file = $node?->file()->first();
        if ($node === null || $drive === null || $file === null) {
            throw new NotFoundHttpException();
        }
        $context = DriveContext::for($drive, $actor, (string) Str::uuid7());
        $this->access->authorize($context, Ability::Download, $node, OperationKind::ContentEgress);
        $revision = $revisionId === null ? $file->currentRevision()->first() : $file->versions()->whereKey($revisionId)->first();
        if (!$revision instanceof FileRevision || $revision->scan_status !== 'clean') {
            throw new NotFoundHttpException();
        }
        $this->guards->check($context, $node, $revision);
        [, $selected, , $blob] = $this->availability->selection($node, $revision);
        if (!$selected instanceof FileRevision || (string) $selected->id !== (string) $revision->id
            || ($revisionId !== null && (string) $selected->id !== $revisionId)) {
            throw new NotFoundHttpException();
        }

        return ['revision' => (string) $selected->id, 'blob' => VaulterBlob::describe($blob)];
    }
}
