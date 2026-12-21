<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Application\Queries;

use Closure;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\DocumentTemplates\Domain\Problems\DocumentTemplatesProblems;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Repositories\SigningEvidenceRepository;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Wire\WorkflowsSigningSafeAccessClient;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use FlexCrm\Sdk\Operations\OperationContext;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;

final readonly class ReadSigningEvidenceInput
{
    public function __construct(public string $id)
    {
        if (!Str::isUuid($id)) {
            throw DocumentTemplatesProblems::fromCode('invalid_signing_evidence_id', 422);
        }
    }
}

/**
 * Direct GET /api/v1/files/signing/evidence/{id} query.
 *
 * Intersects current Files ACL with live Workflows safe_access.check_batch(action=verify)
 * outside any DB transaction. Returns 404 without metadata on any denial, and 503 when
 * Workflows verification is unavailable.
 */
final readonly class ReadSigningEvidenceQuery
{
    /**
     * @param ?Closure(Connection, ScopeContext, string, string): bool $filesAclChecker
     */
    public function __construct(
        private DatabaseManager $database,
        private ?OfficeFilesTransactionContext $transactions,
        private SigningEvidenceRepository $repository,
        private WorkflowsSigningSafeAccessClient $safeAccess,
        private ?ScopeContext $scope = null,
        private ?Closure $filesAclChecker = null,
    ) {}

    public function handle(object $input, OperationContext $ctx): object
    {
        assert($input instanceof ReadSigningEvidenceInput);
        $scope = $this->scope;
        if ($scope === null || $scope->scopeId === null) {
            throw DocumentTemplatesProblems::fromCode('signing_evidence_not_found', 404);
        }

        $db = $this->database->connection('pgsql');

        // Step 1: Read evidence row and check current Files ACL in a short read-only transaction.
        $runTx = fn (Closure $fn) => $this->transactions !== null
            ? $this->transactions->run($db, $scope, $fn)
            : $db->transaction($fn);

        $row = $runTx(function (Connection $conn) use ($scope, $input): ?array {
            $evidence = $this->repository->findById($conn, (string) $scope->scopeId, $input->id);
            if ($evidence === null) {
                return null;
            }
            if (!$this->hasFilesAcl($conn, $scope, $evidence['source_node_id'], $evidence['artifact_node_id'])) {
                return null;
            }

            return $evidence;
        });

        if ($row === null) {
            throw DocumentTemplatesProblems::fromCode('signing_evidence_not_found', 404);
        }

        // Step 2: Outside any DB transaction (tx level 0), verify envelope & party access with Workflows.
        $decisions = $this->safeAccess->checkBatch($scope, 'verify', [[
            'checkRef' => 'evidence',
            'sourceRef' => [
                'nodeId' => $row['source_node_id'],
                'revisionKind' => $row['source_revision_kind'],
                'revisionId' => $row['source_revision_id'],
            ],
            'sourceDigest' => $row['source_digest'],
            'envelopeRef' => $row['envelope_id'],
            'partyId' => $row['party_id'],
        ]]);

        if (($decisions['evidence'] ?? false) !== true) {
            throw DocumentTemplatesProblems::fromCode('signing_evidence_not_found', 404);
        }

        // Step 3: Re-check Files ACL after Workflows response before returning metadata.
        $stillAllowed = $runTx(fn (Connection $conn): bool => $this->hasFilesAcl(
            $conn,
            $scope,
            $row['source_node_id'],
            $row['artifact_node_id'],
        ));

        if (!$stillAllowed) {
            throw DocumentTemplatesProblems::fromCode('signing_evidence_not_found', 404);
        }

        return (object) [
            'verdict' => $row['verdict'],
            'sourceRef' => [
                'nodeId' => $row['source_node_id'],
                'revisionKind' => $row['source_revision_kind'],
                'revisionId' => $row['source_revision_id'],
            ],
            'sourceDigest' => $row['source_digest'],
            'artifactRef' => [
                'nodeId' => $row['artifact_node_id'],
                'revisionId' => $row['artifact_revision_id'],
            ],
            'artifactDigest' => $row['artifact_digest'],
            'receiptRef' => $row['receipt_id'],
        ];
    }

    private function hasFilesAcl(Connection $conn, ScopeContext $scope, string $sourceNodeId, string $artifactNodeId): bool
    {
        if ($this->filesAclChecker !== null) {
            return ($this->filesAclChecker)($conn, $scope, $sourceNodeId, $artifactNodeId);
        }

        $companyId = (string) $scope->scopeId;
        $actorId = (string) $scope->actorId;

        foreach ([$sourceNodeId, $artifactNodeId] as $nodeId) {
            $granted = $conn->table('files.v_node_grants')
                ->where('tenant_id', $companyId)
                ->where('node_id', $nodeId)
                ->where('subject_type', 'org_user')
                ->where('subject_id', $actorId)
                ->whereIn('role_key', ['reader', 'commenter', 'writer', 'organizer', 'owner'])
                ->exists();
            if (!$granted) {
                return false;
            }
        }

        return true;
    }
}
