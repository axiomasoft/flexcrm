<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Infrastructure\Persistence\Repositories;

use Brick\Math\BigInteger;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\DocumentTemplates\Domain\Problems\DocumentTemplatesProblems;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Vaulter\RenderActor;
use FlexCrm\Modules\DocumentVault\Domain\Acl\SubjectDirectory;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Repositories\PgStorageGaugeRepository;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Connection;
use Vaulter\Drive\Access\OperationGuard;
use Vaulter\Drive\Enums\Access\Ability;
use Vaulter\Drive\Enums\NodeKind;
use Vaulter\Drive\Enums\Operations\OperationKind;
use Vaulter\Drive\Models\Drive;
use Vaulter\Drive\Models\Node;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\ValueObjects\Access\Actor;

final readonly class VaultRenderDestinationRepository
{
    public function __construct(
        private OperationGuard $access,
        private PgStorageGaugeRepository $storage,
        private SubjectDirectory $subjects,
    ) {}

    /** @return array{DriveContext,Node} */
    public function authorize(ScopeContext $scope, string $drive, string $folder, string $operation): array
    {
        $drives = Drive::query()->whereKey($drive)->where('tenant_id', $scope->scopeId)->where('disk', 'vaulter_s3');
        $drives->getQuery()->useWritePdo();
        $row = $drives->first();
        $nodes = Node::query()->whereKey($folder)->where('tenant_id', $scope->scopeId)
            ->where('drive_id', $drive);
        $nodes->getQuery()->whereNull('trashed_at')->useWritePdo();
        $target = $nodes->first();
        if (!$row instanceof Drive || !$target instanceof Node || $target->kind !== NodeKind::Folder) {
            throw DocumentTemplatesProblems::fromCode('render_destination_unavailable', 404);
        }
        $context = DriveContext::for($row, $this->actor($scope), $operation);
        try {
            // Vaulter exposes folder write access as authorizeCreate().
            $this->access->authorizeCreate($context, $target);
        } catch (AuthorizationException) {
            throw DocumentTemplatesProblems::fromCode('render_access_denied', 403);
        }

        return [$context, $target];
    }

    public function authorizeSource(ScopeContext $scope, string $source, string $operation): void
    {
        $nodes = Node::query()->whereKey($source)->where('tenant_id', $scope->scopeId);
        $nodes->getQuery()->whereNull('trashed_at')->useWritePdo();
        $node = $nodes->first();
        $drive = $node?->storage()->first();
        if (!$node instanceof Node || !$drive instanceof Drive) {
            throw DocumentTemplatesProblems::fromCode('template_source_unavailable', 404);
        }
        $context = DriveContext::for($drive, $this->actor($scope), $operation);
        try {
            $this->access->authorize($context, Ability::Download, $node, OperationKind::ContentEgress);
        } catch (AuthorizationException) {
            throw DocumentTemplatesProblems::fromCode('template_source_unavailable', 404);
        }
    }

    public function assertFits(Connection $db, string $company, ?string $limitBytes, int $incoming = 0): void
    {
        if ($limitBytes === null) {
            return;
        }
        if ($db->scalar('SELECT pg_catalog.pg_try_advisory_xact_lock(pg_catalog.hashtextextended(?, 0))',
            ['flexcrm:storage:'.$company], false) !== true) {
            throw DocumentTemplatesProblems::fromCode('render_storage_busy', 409);
        }
        $reservations = $db->selectOne(<<<'SQL'
            SELECT coalesce(sum(total_size_bytes), 0)::text AS bytes
            FROM files.v_upload_sessions
            WHERE tenant_id = ? AND status IN ('initiated', 'uploading', 'assembled') AND expires_at > statement_timestamp()
            SQL, [$company], false);
        if ($this->storage->sampleInTransaction($db, $company)->activeBytes
            ->plus($reservations->bytes)->plus($incoming)->isGreaterThan(BigInteger::of($limitBytes))) {
            throw DocumentTemplatesProblems::fromCode('quota_storage_exceeded', 402);
        }
    }

    private function actor(ScopeContext $scope): Actor
    {
        $actor = RenderActor::forScope($scope);
        if ($this->subjects->departments($scope->scopeId, $scope->actorId, $scope->activeRoleId) === null) {
            throw DocumentTemplatesProblems::fromCode('render_access_denied', 403);
        }

        return Actor::user($actor);
    }
}
