<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Application\Services;

/**
 * Runtime policy, assignment, revocation, and scope context checked immediately before
 * outbound draft delivery and before surfacing a delayed response (`C50a`, `Z289`, `Z290`, `Z292`).
 */
final readonly class DraftDeliveryContext
{
    public function __construct(
        public string $workerId,
        public string $accountId,
        public string $companyId,
        public bool $f3DeliveryEnabled,
        public string $configuredLeaderMode,
        public bool $backgroundDelegationApproved,
        public int $assignmentEpoch,
        public int $mappingVersion,
        public int $crmPolicyEpoch,
        public int $aifinaPolicyEpoch,
        public int $appSeatEpoch,
        public int $roleEpoch,
        public int $appGrantEpoch,
        public bool $aifinaLeaseConfirmed = true,
        public bool $seatReadOnlyOverQuota = false,
        public bool $grantRevoked = false,
        public bool $sessionRevoked = false,
        public bool $delegationRevoked = false,
        public bool $reconciliationEnabled = true,
        public string $backRoute = '/crm/deals',
    ) {}

    /**
     * @return array{
     *   crm_policy_epoch: int,
     *   aifina_policy_epoch: int,
     *   mapping_version: int,
     *   assignment_epoch: int,
     *   app_seat_epoch: int,
     *   role_epoch: int,
     *   app_grant_epoch: int
     * }
     */
    public function versions(): array
    {
        return [
            'crm_policy_epoch' => $this->crmPolicyEpoch,
            'aifina_policy_epoch' => $this->aifinaPolicyEpoch,
            'mapping_version' => $this->mappingVersion,
            'assignment_epoch' => $this->assignmentEpoch,
            'app_seat_epoch' => $this->appSeatEpoch,
            'role_epoch' => $this->roleEpoch,
            'app_grant_epoch' => $this->appGrantEpoch,
        ];
    }
}
