<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Actions;

use FlexCrm\Files\FilesDrivePrincipal;
use FlexCrm\Modules\DocumentVault\Application\Dtos\ReadDrivePageInput;
use FlexCrm\Modules\DocumentVault\Application\Dtos\RecordNodeViewInput;
use FlexCrm\Modules\DocumentVault\Infrastructure\Http\RequireFilesScope;
use FlexCrm\Modules\DocumentVault\Infrastructure\Repositories\ReadDrivePageRepository;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use FlexCrm\Modules\DocumentVault\Application\Dtos\RecordNodeViewOutput;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

#[Operation(id: 'files.nodes.record_view', mutation: true, idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    transactional: false, summary: 'Record a personal view of a currently readable node')]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/files/nodes/{node}/record-view', successStatus: 204)]
#[RequiresPermission('files.objects.read')]
#[RequiresEntitlement(featureKey: 'files.vault.enabled')]
final readonly class RecordNodeViewAction
{
    public function __construct(private ReadDrivePageRepository $pages, private Request $request) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] RecordNodeViewInput $input, OperationContext $context): RecordNodeViewOutput
    {
        $request = $this->request;
        $node = $input->node;
        [$scope, $actor] = RequireFilesScope::resolve($request);
        if (!$actor instanceof FilesDrivePrincipal || $actor->scope !== $scope || !$actor->can(FilesDrivePrincipal::PERSONAL)) {
            throw new AccessDeniedHttpException();
        }
        $key = $context->idempotencyKey;
        $revision = $input->revisionId;
        $markSeen = $input->markSeen;
        if (!ReadDrivePageInput::uuid($node) || !is_string($key) || strlen($key) < 1 || strlen($key) > 200
            || $request->query() !== [] || count($request->headers->all('Idempotency-Key')) !== 1
            || array_diff(array_keys($request->json()->all()), ['revisionId', 'markSeen'])
            || ($revision !== null && (!is_string($revision) || !ReadDrivePageInput::uuid($revision)))
            || ($markSeen && $revision === null)) {
            throw new UnprocessableEntityHttpException();
        }
        $drive = $this->pages->driveOf($actor, $node);
        $this->pages->runForDrive($actor, $drive, function (Connection $db) use ($scope, $actor, $node, $key, $revision, $markSeen, $request, $drive): void {
            $lock = 'files.recent:'.$scope->scopeId.':'.$scope->actorId;
            if ($db->scalar('SELECT pg_catalog.pg_try_advisory_xact_lock(pg_catalog.hashtextextended(?, 0))', [$lock], false) !== true) {
                throw new ConflictHttpException();
            }
            $candidates = $this->pages->candidates($db, $actor, $drive)->where('n.id', $node);
            $this->pages->published($candidates);
            if (!$candidates->exists() || $this->pages->resources($db, $actor, [$node], $request) === []) {
                throw new NotFoundHttpException();
            }
            $docRevNumber = null;
            if ($revision !== null) {
                $docRev = $db->table('files.v_document_revisions as r')->join('files.v_documents as d', static fn ($join) => $join
                    ->on('d.tenant_id', 'r.tenant_id')->on('d.id', 'r.document_id'))->where('d.tenant_id', $scope->scopeId)
                    ->where('d.node_id', $node)->where('r.id', $revision)->where('r.status', 'committed')->first(['r.number']);
                if ($docRev !== null) {
                    $docRevNumber = (int) $docRev->number;
                } elseif ($markSeen || !$db->table('files.v_file_revisions as r')->join('files.v_files as f', static fn ($join) => $join
                    ->on('f.tenant_id', 'r.tenant_id')->on('f.id', 'r.file_id'))->where('f.tenant_id', $scope->scopeId)
                    ->where('f.node_id', $node)->where('r.id', $revision)->exists()) {
                    throw new NotFoundHttpException();
                }
            }
            $digest = hash('sha256', json_encode(['files.nodes.record_view', $scope->scopeId, $scope->actorId, $scope->activeRoleId, base64_encode($key)], JSON_THROW_ON_ERROR));
            $fingerprint = hash('sha256', json_encode(['node' => $node, 'revisionId' => $revision, ...($markSeen ? ['markSeen' => true] : [])], JSON_THROW_ON_ERROR));
            $receipt = $db->table('files.v_idempotency_keys')->where('tenant_id', $scope->scopeId)->where('actor_id', $scope->actorId)
                ->where('operation', 'files.nodes.record_view')->where('scope_digest', $digest)->first();
            if ($receipt !== null) {
                if ($receipt->request_hash !== $fingerprint) {
                    throw new ConflictHttpException();
                }
                if ($receipt->status !== 'completed' || new \DateTimeImmutable($receipt->expires_at) <= new \DateTimeImmutable()) {
                    throw new UnprocessableEntityHttpException();
                }

                return;
            }
            $hasSeenCols = $markSeen && $docRevNumber !== null && (int) $db->scalar(<<<'SQL'
                SELECT count(*) FROM pg_catalog.pg_attribute
                WHERE attrelid = pg_catalog.to_regclass('files.recent_nodes')
                  AND attname IN ('last_seen_revision_id', 'last_seen_revision_number', 'last_seen_at') AND NOT attisdropped
                SQL) === 3;
            if ($markSeen && !$hasSeenCols) {
                throw new ConflictHttpException();
            }
            if ($hasSeenCols) {
                $db->statement(<<<'SQL'
                    INSERT INTO files.recent_nodes(company_id, actor_id, node_id, opened_at, last_seen_revision_id, last_seen_revision_number, last_seen_at)
                    VALUES (?, ?, ?, clock_timestamp(), ?, ?, clock_timestamp())
                    ON CONFLICT (company_id, actor_id, node_id) DO UPDATE
                    SET opened_at = GREATEST(files.recent_nodes.opened_at, excluded.opened_at),
                        last_seen_revision_id = CASE
                            WHEN COALESCE(files.recent_nodes.last_seen_revision_number, 0) < excluded.last_seen_revision_number
                            THEN excluded.last_seen_revision_id
                            ELSE files.recent_nodes.last_seen_revision_id END,
                        last_seen_revision_number = CASE
                            WHEN COALESCE(files.recent_nodes.last_seen_revision_number, 0) < excluded.last_seen_revision_number
                            THEN excluded.last_seen_revision_number
                            ELSE files.recent_nodes.last_seen_revision_number END,
                        last_seen_at = CASE
                            WHEN COALESCE(files.recent_nodes.last_seen_revision_number, 0) < excluded.last_seen_revision_number
                            THEN excluded.last_seen_at
                            ELSE files.recent_nodes.last_seen_at END
                    SQL, [$scope->scopeId, $scope->actorId, $node, $revision, $docRevNumber]);
            } else {
                $db->statement(<<<'SQL'
                    INSERT INTO files.recent_nodes(company_id, actor_id, node_id, opened_at)
                    VALUES (?, ?, ?, clock_timestamp())
                    ON CONFLICT (company_id, actor_id, node_id) DO UPDATE
                    SET opened_at = GREATEST(files.recent_nodes.opened_at, excluded.opened_at)
                    SQL, [$scope->scopeId, $scope->actorId, $node]);
            }
            $db->statement(<<<'SQL'
                DELETE FROM files.recent_nodes r USING (
                    SELECT id FROM files.recent_nodes WHERE company_id = ? AND actor_id = ?
                    ORDER BY opened_at DESC, id DESC OFFSET 100
                ) old WHERE r.company_id = ? AND r.actor_id = ? AND r.id = old.id
                SQL, [$scope->scopeId, $scope->actorId, $scope->scopeId, $scope->actorId]);
            $created = now();
            $db->table('files.v_idempotency_keys')->insert([
                'id' => (string) Str::uuid7(), 'scope_digest' => $digest, 'tenant_kind' => 'tenant', 'tenant_id' => $scope->scopeId,
                'scope_kind' => 'node', 'scope_id' => $node, 'actor_kind' => 'user', 'actor_id' => $scope->actorId,
                'operation' => 'files.nodes.record_view', 'idempotency_key' => base64_encode($key), 'request_hash' => $fingerprint,
                'status' => 'completed', 'receipt_kind' => 'files.nodes.record_view', 'codec_version' => 1, 'receipt_body' => '{}',
                'http_code' => 204, 'created_at' => $created, 'completed_at' => $created, 'expires_at' => $created->copy()->addHours(24),
            ]);
        });

        return new RecordNodeViewOutput();
    }
}
