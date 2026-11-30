<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Infrastructure\Http;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Jcs\JcsDigest;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireProtocol;
use FlexCrm\Modules\AccessControl\Application\Data\AccessEvaluationContext;
use FlexCrm\Modules\AccessControl\Application\Data\RoleMutationCommand;
use FlexCrm\Modules\AccessControl\Contracts\PreparedAuthorization;
use FlexCrm\Modules\OrgStructure\Contracts\AccessProofContract;
use FlexCrm\Modules\OrgStructure\Contracts\Exceptions\OrgConcurrencyException;
use FlexCrm\Modules\OrgStructure\Contracts\Exceptions\OrgNotFoundException;
use FlexCrm\Modules\OrgStructure\Contracts\Exceptions\OrgValidationException;
use FlexCrm\Modules\OrgStructure\Contracts\HttpProblemException;
use FlexCrm\Modules\OrgStructure\Contracts\UuidGeneratorInterface;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use JsonException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Tenant\Exceptions\Context\ContextDenied;
use Throwable;

final readonly class AccessCommandFactory
{
    public function __construct(
        private ScopedDatabasePort $database,
        private WireProtocol $wire,
        private UuidGeneratorInterface $ids,
    ) {}

    public static function canonicalizeJsonBody(string $body): string
    {
        if ($body === '') {
            return '{}';
        }
        if (strlen($body) > 32768) {
            throw new HttpProblemException('payload_too_large', 413);
        }
        try {
            $json = (new JcsCanonicalizer())->canonicalize($body, zeroFloat: true);
        } catch (JsonException) {
            throw new HttpProblemException('invalid_json', 400);
        }
        if (!str_starts_with($json, '{') || str_contains($json, '\\u0000')) {
            throw new HttpProblemException('invalid_json', 400);
        }

        return $json;
    }

    /** @return ?array{error_code: string, status: int, retryable: bool} */
    public function mapException(Throwable $error): ?array
    {
        if ($error instanceof HttpProblemException) {
            return ['error_code' => $error->errorCode, 'status' => $error->status, 'retryable' => $error->retryable];
        }
        if ($error instanceof WireError) {
            return ['error_code' => str_replace('.', '_', $error->errorCode), 'status' => $error->status, 'retryable' => $error->retryable];
        }
        if ($error instanceof ContextDenied) {
            return ['error_code' => 'tenant_scope_mismatch', 'status' => 403, 'retryable' => false];
        }
        if ($error instanceof QueryException) {
            $detail = $error->errorInfo[2] ?? '';
            $state = $error->errorInfo[0] ?? '';
            [$code, $status] = match (true) {
                $state === 'P0001' && str_contains($detail, 'stale_authz_fence') => ['authorization_changed', 409],
                $state === 'P0001' && str_contains($detail, 'quota_exceeded') => ['quota_exceeded', 402],
                $state === 'P0001' && str_contains($detail, 'lockout_prevented.last_company_owner') => ['lockout_prevented_last_company_owner', 403],
                $state === '55P03' => ['command_in_progress', 409],
                $state === '23505' => ['org_resource_conflict', 409],
                $state === '23503' => ['resource_not_found', 404],
                default => ['tenant_authority_unavailable', 503],
            };
            $retryable = in_array($code, ['command_in_progress', 'tenant_authority_unavailable', 'authorization_changed'], true);

            return ['error_code' => $code, 'status' => $status, 'retryable' => $retryable];
        }

        return match (true) {
            $error instanceof OrgConcurrencyException => ['error_code' => 'command_in_progress', 'status' => 409, 'retryable' => true],
            $error instanceof OrgNotFoundException => ['error_code' => 'resource_not_found', 'status' => 404, 'retryable' => false],
            $error instanceof OrgValidationException => ['error_code' => 'validation_failed', 'status' => 422, 'retryable' => false],
            $error instanceof TooManyRequestsHttpException => ['error_code' => 'rate_limit_exceeded', 'status' => 429, 'retryable' => true],
            default => null,
        };
    }

    public function buildDecisionContext(AccessProofContract $proof): AccessEvaluationContext
    {
        return $this->database->run(function () use ($proof): AccessEvaluationContext {
            $scope = $this->database->scope();
            if ($scope->binding === null || $scope->accountId !== $proof->accountId() || $scope->scopeId !== $proof->companyId()
                || $scope->actorId !== $proof->actorId() || $scope->activeRoleId !== $proof->roleId() || $scope->scopeMode->isSystem()) {
                throw new HttpProblemException('tenant_scope_mismatch', 403);
            }

            return new AccessEvaluationContext(
                $proof->accountId(),
                $scope->incarnation,
                $proof->companyId(),
                $scope->scopeMode,
                $proof->actorId(),
                $proof->roleId(),
                (string) $scope->activeRoleSlug,
                $proof->roleRevision(),
                $proof->policyEpoch(),
                $proof->accessEpoch(),
                $proof->orgEpoch(),
            );
        });
    }

    public function buildMutationCommand(
        Request $request,
        AccessProofContract $proof,
        PreparedAuthorization $auth,
        string $body,
        string $idempotencyHeader,
        ?string $traceparent,
    ): RoleMutationCommand {
        [$contextMode, $incarnation] = $this->database->run(function () use ($auth): array {
            $scope = $this->database->scope();
            if ($scope->binding === null || $scope->accountId !== $auth->accountId || $scope->scopeId !== $auth->companyId
                || $scope->actorId !== $auth->actorId || $scope->activeRoleId !== $auth->activeRoleId) {
                throw new HttpProblemException('tenant_scope_mismatch', 403);
            }

            return [$scope->scopeMode->value, $scope->incarnation];
        });
        $claims = WireContext::fromClaims([
            'account_id' => $auth->accountId, 'incarnation' => $incarnation, 'company_id' => $auth->companyId,
            'company_mode' => $contextMode, 'actor_id' => $auth->actorId, 'active_role_id' => $auth->activeRoleId,
            'active_role_slug' => $auth->activeRoleSlug, 'role_revision' => $auth->roleRevision,
            'policy_epoch' => $auth->policyEpoch, 'access_epoch' => $auth->accessEpoch, 'org_epoch' => $auth->hierarchyEpoch,
            'issuer_cell' => 'crm', 'audience_cell' => 'crm', 'issued_at_unix_ms' => 0,
            'nonce' => str_repeat('0', 32), 'hop_count' => 0,
        ], $this->wire->headers);
        $parsed = json_decode($body, flags: JSON_THROW_ON_ERROR);
        $canonical = (new JcsCanonicalizer())->canonicalize(json_encode([
            'path' => $request->getPathInfo(), 'query' => (object) $request->query->all(), 'body' => $parsed,
        ], JSON_THROW_ON_ERROR), zeroFloat: true);
        $key = hash('sha256', implode(':', [$proof->principalType(), $proof->principalId(), $auth->companyId, $idempotencyHeader]));
        $operationId = $this->ids->nextUuidV7();
        $call = new WireCall(
            new WireOperation((string) $request->route()->getName(), $request->method(), '/internal/v1/access/rest-command'),
            $operationId, $key, $claims, JcsDigest::ofCanonical($canonical), 2000,
            WireDeadlineBudget::start(2000), $traceparent ?? '', '', $body,
        );

        return new RoleMutationCommand($operationId, $key, $traceparent ?? '', $call);
    }
}
