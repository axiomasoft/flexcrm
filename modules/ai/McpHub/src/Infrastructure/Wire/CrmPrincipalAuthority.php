<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Infrastructure\Wire;

use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireOutcome;
use FlexCrm\Modules\McpHub\Contracts\McpCallContext;
use FlexCrm\Modules\McpHub\Contracts\PrincipalAuthority;

final readonly class CrmPrincipalAuthority implements PrincipalAuthority
{
    public function __construct(private McpWireClient $wire) {}

    public function permits(McpCallContext $context): bool
    {
        $identity = $context->principal->identity;
        $result = $this->wire->call(
            $context,
            'crm',
            new WireOperation('crm.access.evaluate', 'POST', '/internal/v1/access/evaluate', mutation: false),
            (object) [
                'capability' => 'org.company.view',
                'resource_type' => 'org_company',
                'resource_id' => $identity->companyId,
                'expected_access_epoch' => $identity->accessEpoch,
            ],
        );

        // CRM reports rbac_denied after proving a live active role when that role lacks company-view permission.
        $liveRole = ($result->data->allowed ?? null) === true
            || (($result->data->allowed ?? null) === false && ($result->data->deny_reason ?? null) === 'rbac_denied');

        return $result->outcome === WireOutcome::Applied
            && $liveRole
            && ($result->data->access_epoch ?? null) === $identity->accessEpoch
            && ($result->data->role_revision ?? null) === $identity->roleRevision
            && ($result->data->policy_epoch ?? null) === $identity->policyEpoch;
    }
}
