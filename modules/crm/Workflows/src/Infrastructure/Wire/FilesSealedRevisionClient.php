<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Infrastructure\Wire;

use CurlHandle;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Wire\Client\CurlWireTransport;
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexChassis\Wire\Client\WireTransportInterface;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireOutcome;
use FlexChassis\Wire\WireProtocol;
use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;
use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;
use Illuminate\Database\DatabaseManager;
use Throwable;

/**
 * Verifies sealed signing revision identity, SHA-256 digest, and legal hold with Files
 * before Workflows opens its local transaction to record the envelope.
 */
final readonly class FilesSealedRevisionClient
{
    public const string PATH = '/internal/v1/files/signing/sealed-revisions/read';
    public const string OPERATION = 'files.signing.sealed_revision.read';

    public function __construct(
        private WireProtocol $protocol,
        private DatabaseManager $database,
        private ScopedDatabasePort $scoped,
        private ?WireTransportInterface $transport = null,
    ) {}

    /**
     * @return array{nodeId: string, revisionKind: 'file'|'document', revisionRef: string, digest: string, holdState: 'held'}
     */
    #[\NoDiscard]
    public function verifySealedRevision(
        PreparedAuthorization $grant,
        string $nodeId,
        string $revisionKind,
        string $revisionRef,
        string $digest,
        ?string $roleSlug = null,
    ): array {
        foreach ($this->database->getConnections() as $connection) {
            if ($connection->transactionLevel() !== 0) {
                throw WorkflowsProblems::fromCode('files_verification_unavailable', 503, 'Sealed revision verification must execute outside transactions.');
            }
        }

        $nodeId = strtolower($nodeId);
        $revisionRef = strtolower($revisionRef);
        $resolvedRoleSlug = $grant->activeRoleSlug;
        $orgEpoch = max($grant->orgScopeEpoch, $grant->hierarchyEpoch);
        if ($resolvedRoleSlug === ''
            || ($roleSlug !== null && $roleSlug !== $resolvedRoleSlug)
            || $grant->roleRevision < 1
            || $grant->policyEpoch < 1
            || $grant->accessEpoch < 1
            || $orgEpoch < 1) {
            throw WorkflowsProblems::fromCode('files_verification_unavailable', 503, 'Verified role and epoch claims are required.');
        }

        try {
            $scope = $this->scoped->scope();
            $budget = WireDeadlineBudget::start(min(3000, $scope->statementTimeoutMs ?? 3000));
            $client = new WireClient($this->protocol, $this->transport ?? $this->transport(), fn () => $this->database->getConnections());
            $context = WireContext::fromClaims([
                'issuer_cell' => 'crm',
                'audience_cell' => 'files',
                'account_id' => $grant->accountId,
                'incarnation' => $scope->incarnation,
                'company_id' => $grant->companyId,
                'company_mode' => 'scoped',
                'actor_id' => $grant->actorId,
                'active_role_id' => $grant->activeRoleId,
                'active_role_slug' => $resolvedRoleSlug,
                'role_revision' => $grant->roleRevision,
                'policy_epoch' => $grant->policyEpoch,
                'access_epoch' => $grant->accessEpoch,
                'org_epoch' => $orgEpoch,
                'hop_count' => 0,
                'nonce' => bin2hex(random_bytes(16)),
                'issued_at_unix_ms' => (int) (microtime(true) * 1000),
            ], $this->protocol->headers);

            $receipt = $client->call(
                new WireOperation(self::OPERATION, 'POST', self::PATH, mutation: false),
                $context,
                UuidV7::generate(),
                null,
                json_encode([
                    'nodeId' => $nodeId,
                    'revisionKind' => $revisionKind,
                    'revisionRef' => $revisionRef,
                    'digest' => $digest,
                ], JSON_THROW_ON_ERROR),
                budget: $budget,
            );
        } catch (Throwable) {
            throw WorkflowsProblems::fromCode('files_verification_unavailable', 503, 'Files sealed revision verification is unavailable.');
        }

        if ($receipt->result->status === 404) {
            throw WorkflowsProblems::fromCode('sealed_revision_not_found', 404, 'Sealed revision was not found.');
        }
        if ($receipt->result->status === 409) {
            throw WorkflowsProblems::fromCode('sealed_source_binding_mismatch', 409, 'Sealed revision binding mismatch.');
        }
        $data = $receipt->result->data;
        if ($receipt->result->outcome !== WireOutcome::Applied
            || $receipt->result->status !== 200
            || $receipt->replayed
            || $data === null) {
            throw WorkflowsProblems::fromCode('files_verification_unavailable', 503, 'Files sealed revision verification failed.');
        }

        if (strtolower((string) ($data->nodeId ?? '')) !== $nodeId
            || ($data->revisionKind ?? null) !== $revisionKind
            || strtolower((string) ($data->revisionRef ?? '')) !== $revisionRef
            || !is_string($data->digest ?? null)
            || !hash_equals($digest, strtolower($data->digest))
            || ($data->holdState ?? null) !== 'held') {
            throw WorkflowsProblems::fromCode('sealed_source_binding_mismatch', 409, 'Sealed revision binding mismatch.');
        }

        return [
            'nodeId' => $nodeId,
            'revisionKind' => $revisionKind,
            'revisionRef' => $revisionRef,
            'digest' => $digest,
            'holdState' => 'held',
        ];
    }

    private function transport(): CurlWireTransport
    {
        $origin = getenv('FLEXCRM_FILES_WIRE_ORIGIN');
        $ca = getenv('FLEXCRM_FILES_WIRE_CA');
        if (!is_string($origin) || !preg_match('#\Ahttps://[a-zA-Z0-9.-]+(?::[0-9]{1,5})?\z#D', $origin)
            || !is_string($ca) || !str_starts_with($ca, '/') || !is_file($ca)) {
            throw WorkflowsProblems::fromCode('files_verification_unavailable', 503, 'Files wire transport is not configured.');
        }

        return new CurlWireTransport(['files' => $origin], static function (string $url) use ($ca): CurlHandle {
            $handle = curl_init($url);
            if (!$handle || !curl_setopt_array($handle, [CURLOPT_CAINFO => $ca, CURLOPT_MAXFILESIZE => 8192])) {
                throw WorkflowsProblems::fromCode('files_verification_unavailable', 503, 'Files wire transport initialization failed.');
            }

            return $handle;
        });
    }
}
