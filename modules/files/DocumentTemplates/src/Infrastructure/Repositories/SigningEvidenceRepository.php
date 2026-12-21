<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Infrastructure\Repositories;

use FlexChassis\Kernel\Identifiers\UuidV7;
use Illuminate\Database\Connection;

final readonly class SigningEvidenceRepository
{
    /**
     * @return ?array{
     *   id: string,
     *   company_id: string,
     *   envelope_id: string,
     *   attempt_id: string,
     *   party_id: string,
     *   profile_id: string,
     *   source_node_id: string,
     *   source_revision_kind: 'file'|'document',
     *   source_revision_id: string,
     *   source_digest: string,
     *   artifact_node_id: string,
     *   artifact_revision_id: string,
     *   artifact_digest: string,
     *   received_at: string,
     *   verdict: 'valid'|'invalid',
     *   receipt_id: string,
     *   operation_id?: string,
     *   input_digest?: string
     * }
     */
    public function findById(Connection $db, string $companyId, string $evidenceId): ?array
    {
        $row = $db->selectOne(
            <<<'SQL'
            SELECT
                id::text AS id,
                company_id::text AS company_id,
                envelope_id::text AS envelope_id,
                attempt_id::text AS attempt_id,
                party_id::text AS party_id,
                profile_id::text AS profile_id,
                source_node_id::text AS source_node_id,
                source_revision_kind,
                source_revision_id::text AS source_revision_id,
                encode(source_digest, 'hex') AS source_digest,
                artifact_node_id::text AS artifact_node_id,
                artifact_revision_id::text AS artifact_revision_id,
                encode(artifact_digest, 'hex') AS artifact_digest,
                received_at::text AS received_at,
                verdict,
                receipt_id::text AS receipt_id
            FROM files.signing_evidence
            WHERE company_id = ?::uuid AND id = ?::uuid
            SQL,
            [$companyId, $evidenceId],
        );

        return $row === null ? null : (array) $row;
    }

    /**
     * @return ?array{id: string, envelope_id: string, attempt_id: string, receipt_id: string, verdict: string, input_digest: string, source_digest: string, artifact_digest: string}
     */
    public function findByOperationId(Connection $db, string $companyId, string $operationId): ?array
    {
        $row = $db->selectOne(
            <<<'SQL'
            SELECT
                id::text AS id,
                envelope_id::text AS envelope_id,
                attempt_id::text AS attempt_id,
                receipt_id::text AS receipt_id,
                verdict,
                encode(input_digest, 'hex') AS input_digest,
                encode(source_digest, 'hex') AS source_digest,
                encode(artifact_digest, 'hex') AS artifact_digest
            FROM files.signing_evidence
            WHERE company_id = ?::uuid AND operation_id = ?::uuid
            SQL,
            [$companyId, $operationId],
        );

        return $row === null ? null : (array) $row;
    }

    /**
     * @return ?array{id: string, operation_id: string, verdict: string, input_digest: string}
     */
    public function findByAttemptAndReceipt(Connection $db, string $companyId, string $attemptId, string $receiptId): ?array
    {
        $row = $db->selectOne(
            <<<'SQL'
            SELECT
                id::text AS id,
                operation_id::text AS operation_id,
                verdict,
                encode(input_digest, 'hex') AS input_digest
            FROM files.signing_evidence
            WHERE company_id = ?::uuid AND attempt_id = ?::uuid AND receipt_id = ?::uuid
            SQL,
            [$companyId, $attemptId, $receiptId],
        );

        return $row === null ? null : (array) $row;
    }

    /**
     * @param array{
     *   company_id: string,
     *   id?: string,
     *   envelope_id: string,
     *   attempt_id: string,
     *   party_id: string,
     *   profile_id: string,
     *   source_node_id: string,
     *   source_revision_kind: 'file'|'document',
     *   source_revision_id: string,
     *   source_digest: string,
     *   artifact_node_id: string,
     *   artifact_revision_id: string,
     *   artifact_digest: string,
     *   received_at: string,
     *   verdict: 'valid'|'invalid',
     *   verification_policy: string,
     *   receipt_id: string,
     *   operation_id: string,
     *   input_digest: string
     * } $data
     */
    public function insert(Connection $db, array $data): string
    {
        $id = $data['id'] ?? UuidV7::generate();

        $db->insert(
            <<<'SQL'
            INSERT INTO files.signing_evidence (
                company_id,
                id,
                envelope_id,
                attempt_id,
                party_id,
                profile_id,
                source_node_id,
                source_revision_kind,
                source_revision_id,
                source_digest,
                artifact_node_id,
                artifact_revision_id,
                artifact_digest,
                received_at,
                verdict,
                verification_policy,
                receipt_id,
                operation_id,
                input_digest
            ) VALUES (
                ?::uuid,
                ?::uuid,
                ?::uuid,
                ?::uuid,
                ?::uuid,
                ?::uuid,
                ?::uuid,
                ?,
                ?::uuid,
                decode(?, 'hex'),
                ?::uuid,
                ?::uuid,
                decode(?, 'hex'),
                ?::timestamptz,
                ?,
                ?,
                ?::uuid,
                ?::uuid,
                decode(?, 'hex')
            )
            SQL,
            [
                $data['company_id'],
                $id,
                $data['envelope_id'],
                $data['attempt_id'],
                $data['party_id'],
                $data['profile_id'],
                $data['source_node_id'],
                $data['source_revision_kind'],
                $data['source_revision_id'],
                $data['source_digest'],
                $data['artifact_node_id'],
                $data['artifact_revision_id'],
                $data['artifact_digest'],
                $data['received_at'],
                $data['verdict'],
                $data['verification_policy'],
                $data['receipt_id'],
                $data['operation_id'],
                $data['input_digest'],
            ],
        );

        return $id;
    }
}
