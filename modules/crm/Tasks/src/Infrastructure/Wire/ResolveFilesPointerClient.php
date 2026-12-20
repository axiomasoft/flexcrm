<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure\Wire;

use CurlHandle;
use FlexChassis\Kernel\Database\TransactionState;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Wire\Client\{CurlWireTransport, WireDeadlineBudget, WireDeadlineClass};
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Signing\{WireContext, WireSigner};
use FlexChassis\Wire\{WireError, WireOperation, WireOutcome, WireProtocol, WireRequest};
use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;
use FlexCrm\Modules\Organization\Infrastructure\Identity\MountedProfileWireKeys;
use FlexCrm\Modules\Tasks\Domain\Task\TaskRuleViolation;
use FlexCrm\Sdk\Operations\OperationContext;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Request;

final readonly class ResolveFilesPointerClient
{
    public const string PATH = '/internal/v1/files/nodes/resolve-pointer';

    public function __construct(
        private WireProtocol $wire,
        private DatabaseManager $database,
        private Application $app,
        private Request $request,
    ) {}

    public function resolve(ScopeContext $scope, PreparedAuthorization $grant, OperationContext $ctx, array $reference, WireDeadlineBudget $budget): array
    {
        $data = $this->call(new WireOperation('files.nodes.resolve_pointer_wire', 'POST', self::PATH, mutation: false),
            $scope, $grant, $ctx, UuidV7::generate(), null, $reference + ['purpose' => 'task_result', 'mode' => 'pin'], $budget);
        if (($data['revisionId'] ?? null) !== $reference['revisionId']
            || !in_array($data['revisionKind'] ?? null, ['file', 'document'], true)
            || ($data['scan'] ?? null) !== 'clean' || !is_string($data['pointerRef'] ?? null)
            || !is_string($data['expiresAt'] ?? null) || strtotime($data['expiresAt']) <= time()) {
            throw TaskRuleViolation::conflict('file_unavailable', 'The selected revision is unavailable.');
        }

        return ['nodeId' => $reference['nodeId'], 'revisionId' => $reference['revisionId'], 'revisionKind' => $data['revisionKind']];
    }

    /** The caller supplies authority from a completed CRM transaction, not request-provided role fields. */
    public function call(WireOperation $operation, ScopeContext $scope, PreparedAuthorization $grant, OperationContext $ctx,
        string $operationId, ?string $key, array $payload, WireDeadlineBudget $budget): array
    {
        foreach ($this->database->getConnections() as $connection) {
            if (TransactionState::isOpen($connection)) {
                throw new WireError('files_unavailable', 503, 'Files authority must run outside a transaction.', true);
            }
        }
        if ($scope->actorId !== $grant->actorId || $scope->scopeId !== $grant->companyId
            || $scope->accountId !== $grant->accountId || $scope->activeRoleId !== $grant->activeRoleId
            || !$scope->binding || $scope->scopeMode->value !== 'scoped') {
            throw TaskRuleViolation::denied('authorization_denied', 'Task authorization changed.');
        }
        $credential = $this->request->header('Authorization');
        if (count($this->request->headers->all('Authorization')) !== 1 || !is_string($credential)
            || !preg_match('/\ABearer ([A-Za-z0-9._-]{1,16384})\z/', $credential, $token)) {
            throw TaskRuleViolation::denied('authorization_denied', 'Files authorization is unavailable.');
        }
        $context = WireContext::fromClaims([
            'issuer_cell' => 'crm', 'audience_cell' => 'files', 'account_id' => $scope->accountId,
            'incarnation' => $scope->incarnation, 'company_id' => $scope->scopeId, 'company_mode' => $scope->scopeMode->value,
            'actor_id' => $grant->actorId, 'active_role_id' => $grant->activeRoleId, 'active_role_slug' => $grant->activeRoleSlug,
            'role_revision' => $grant->roleRevision, 'policy_epoch' => $grant->policyEpoch, 'access_epoch' => $grant->accessEpoch,
            'org_epoch' => max($grant->orgScopeEpoch, $grant->hierarchyEpoch), 'issued_at_unix_ms' => (int) (microtime(true) * 1000),
            'nonce' => bin2hex(random_bytes(16)), 'hop_count' => 0,
        ], $this->wire->headers);
        $timeout = fn (): int => $budget->outboundMs(WireDeadlineClass::Standard);
        $wireRequest = $this->wire->request($operation, $context, $operationId, $key,
            json_encode($payload, JSON_THROW_ON_ERROR), $timeout, $ctx->traceparent);
        $jcs = new JcsCanonicalizer();
        $proofRequest = $jcs->canonicalizeValue([
            'issuer' => 'crm', 'audience' => 'crm', 'path' => $operation->path,
            'context' => $wireRequest->header($this->wire->headers->context()),
            'signature' => $wireRequest->header($this->wire->headers->signature()),
            'operation_id' => $operationId, 'credential_sha256' => hash('sha256', $token[1]),
        ], zeroFloat: true);
        $keys = new MountedProfileWireKeys(new FileSecrets($this->app['config']->string('org_structure.wire_key_directory', '/run/secrets/crm/wire')));
        $transport = $this->transport();
        try {
            $preflight = $transport->send(new WireRequest('POST', '/internal/v1/access/files-drive-admission', [
                'Authorization' => $credential, 'Content-Type' => 'application/json',
                'FlexCrm-Admission-Sig' => (new WireSigner($keys))->sign('crm', "flexcrm:files-drive:wire:v1\n".$proofRequest),
            ], $proofRequest), 'crm', $timeout());
            $signatures = $preflight->headers['flexcrm-admission-sig'] ?? [];
            if ($preflight->status !== 200 || count($signatures) !== 1 || strlen($preflight->body) > 4096) {
                throw new WireError('files_unavailable', 503, 'Files authorization is unavailable.', true);
            }
            $request = new WireRequest($wireRequest->method, $wireRequest->path, $wireRequest->headers + [
                'FlexCrm-Admission' => sodium_bin2base64($preflight->body, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING),
                'FlexCrm-Admission-Sig' => $signatures[0],
            ], $wireRequest->body);
            $result = $this->wire->verifyResponse($request, 'files', $transport->send($request, 'files', $timeout()))->result;
        } catch (\RuntimeException $error) {
            throw new WireError('files_unavailable', 503, 'Files authority unavailable.', true);
        }
        if (in_array($result->status, [403, 404], true)) {
            throw TaskRuleViolation::notFound('file_unavailable', 'The selected revision is unavailable.');
        }
        if ($result->status === 422) {
            throw TaskRuleViolation::invalidInput('The selected revision is unsafe.', 'file_unavailable');
        }
        if ($result->outcome !== WireOutcome::Applied || $result->status !== 200 || !$budget->remainingMs() || !is_object($result->data)) {
            throw new WireError('files_unavailable', 503, 'Files authority unavailable.', true);
        }

        return (array) $result->data;
    }

    private function transport(): CurlWireTransport
    {
        $origins = [];
        foreach (['crm', 'files'] as $cell) {
            $origin = getenv('FLEXCRM_'.strtoupper($cell).'_WIRE_ORIGIN');
            if (!is_string($origin) || preg_match('#\Ahttps://[a-zA-Z0-9.-]+(?::[0-9]{1,5})?\z#D', $origin) !== 1) {
                throw new WireError('files_unavailable', 503, 'Files Wire origin is unavailable.', true);
            }
            $origins[$cell] = $origin;
        }
        $ca = getenv('FLEXCRM_CRM_WIRE_CA');
        if (!is_string($ca) || !str_starts_with($ca, '/') || !is_file($ca)) {
            throw new WireError('files_unavailable', 503, 'Files Wire trust is unavailable.', true);
        }

        return new CurlWireTransport($origins, static function (string $url) use ($ca): CurlHandle {
            $handle = curl_init($url);
            if (!$handle || !curl_setopt_array($handle, [CURLOPT_CAINFO => $ca, CURLOPT_MAXFILESIZE => 8192])) {
                throw new WireError('files_unavailable', 503, 'Files transport is unavailable.', true);
            }

            return $handle;
        });
    }
}
