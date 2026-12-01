<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Presentation\Http\Requests;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireProtocol;
use FlexCrm\Modules\OrgStructure\Contracts\AccessProofContract;
use Illuminate\Http\Request;

final readonly class VerticalRequest
{
    public function __construct(private ScopedDatabasePort $database, private WireProtocol $wire) {}

    public function proof(Request $request): AccessProofContract
    {
        $proof = $request->attributes->get(AccessProofContract::REQUEST_ATTRIBUTE);
        if (!$proof instanceof AccessProofContract) {
            throw new WireError('unauthenticated', 401, 'An authenticated tenant principal is required.');
        }

        return $proof;
    }

    public function owner(Request $request): AccessProofContract
    {
        $proof = $this->proof($request);
        $this->database->run(function () use ($proof): void {
            $scope = $this->database->scope();
            if (!in_array($proof->principalType(), ['spa', 'assertion'], true) || $scope->activeRoleSlug !== 'company_owner'
                || $scope->accountId !== $proof->accountId() || $scope->scopeId !== $proof->companyId()
                || $scope->actorId !== $proof->actorId() || $scope->activeRoleId !== $proof->roleId()) {
                throw new WireError('vertical_owner_required', 403, 'The active company owner role is required.');
            }
        });

        return $proof;
    }

    public function filesContext(AccessProofContract $proof): WireContext
    {
        $scope = $this->database->run(fn () => $this->database->scope());

        return WireContext::fromClaims([
            'account_id' => $scope->accountId, 'incarnation' => $scope->incarnation,
            'company_id' => $scope->scopeId, 'company_mode' => $scope->scopeMode->value,
            'actor_id' => $scope->actorId, 'active_role_id' => $scope->activeRoleId,
            'active_role_slug' => $scope->activeRoleSlug, 'role_revision' => $proof->roleRevision(),
            'policy_epoch' => $proof->policyEpoch(), 'org_epoch' => $proof->orgEpoch(), 'access_epoch' => $proof->accessEpoch(),
            'issuer_cell' => 'crm', 'audience_cell' => 'files',
            'issued_at_unix_ms' => 0, 'nonce' => str_repeat('0', 32), 'hop_count' => 0,
        ], $this->wire->headers);
    }

    public function operationId(Request $request): string
    {
        $id = $request->input('operation_id');
        if (!is_string($id) || preg_match(WireContext::UUID_V7, $id) !== 1) {
            throw new WireError('vertical_operation_id_required', 422, 'A UUIDv7 purge operation ID is required.');
        }

        return $id;
    }
}
