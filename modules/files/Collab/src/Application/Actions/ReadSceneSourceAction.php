<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Application\Actions;

use FlexCrm\Modules\Collab\Application\Dtos\ReadSceneSourceInput;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\CanvasDocumentType;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use Illuminate\Database\ConnectionInterface;

#[Operation(
    id: 'files.scenes.read_source',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    summary: 'Verify actor access to a canvas revision and shape UUID without returning shape text',
)]
#[RequiresPermission('files.document.read')]
final readonly class ReadSceneSourceAction
{
    /**
     * Confirm that the canvas document and shape UUID exist in the active tenant's revision.
     * Never returns the shape text or any other private payload fields.
     *
     * @return array{
     *   source: array{kind: string, nodeId: string, objectId: string, revisionId?: string},
     *   revisionId: string,
     *   accessEpoch: int,
     *   principalAccessEpoch: int,
     *   roleRevision: int,
     *   projectId: ?string
     * }|null
     */
    #[\NoDiscard]
    public function execute(
        ConnectionInterface $db,
        string $companyId,
        ReadSceneSourceInput $input,
        int $principalAccessEpoch,
        int $roleRevision,
    ): ?array {
        $row = $db->selectOne(<<<'SQL'
            SELECT
                d.id AS document_id,
                d.current_revision_id,
                r.id AS revision_id,
                rp.content::text AS content_json
            FROM files.v_documents d
            JOIN files.v_document_revisions r
                ON r.tenant_id = d.tenant_id
                AND r.document_id = d.id
                AND r.id = COALESCE(?::uuid, d.current_revision_id)
            JOIN files.v_document_revision_payloads rp
                ON rp.tenant_id = r.tenant_id
                AND rp.revision_id = r.id
            WHERE d.tenant_id = ?
              AND d.node_id = ?
              AND d.type = ?
            LIMIT 1
            SQL, [$input->revisionId, $companyId, $input->nodeId, CanvasDocumentType::KEY], false);

        if ($row === null || !is_string($row->content_json ?? null)) {
            return null;
        }

        $decoded = json_decode($row->content_json, true);
        if (!is_array($decoded) || !is_array($decoded['objects'] ?? null)) {
            return null;
        }

        $found = false;
        foreach ($decoded['objects'] as $obj) {
            if (is_array($obj) && isset($obj['id']) && is_string($obj['id']) && strtolower($obj['id']) === $input->objectId) {
                $found = true;
                break;
            }
        }

        if (!$found) {
            return null;
        }

        return [
            'source' => $input->toReference(),
            'revisionId' => (string) $row->revision_id,
            'accessEpoch' => 1,
            'principalAccessEpoch' => $principalAccessEpoch,
            'roleRevision' => $roleRevision,
            'projectId' => null,
        ];
    }
}
