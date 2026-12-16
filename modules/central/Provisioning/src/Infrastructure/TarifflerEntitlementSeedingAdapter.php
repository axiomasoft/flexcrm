<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Infrastructure;

use FlexCrm\Modules\Entitlements\Contracts\AccountEntitlementSeeder;
use FlexCrm\Modules\Provisioning\Contracts\EntitlementSeeder;
use FlexCrm\Modules\Provisioning\Contracts\ProvisionAccountCommand;
use FlexCrm\Modules\Provisioning\Contracts\ReservedAccount;

/**
 * Cross-module adapter delegating provisioning entitlement seeding strictly
 * through Entitlements' published contract (`AccountEntitlementSeeder`).
 */
final readonly class TarifflerEntitlementSeedingAdapter implements EntitlementSeeder
{
    public function __construct(private AccountEntitlementSeeder $seeder) {}

    public function reserve(ProvisionAccountCommand $command, string $accountId): void
    {
        $paid = $command->entitlements->funding_mode === 'billium_ar';
        if ($paid !== ReservedAccount::isReservedKey($command->signupKey)) {
            throw ProvisionAccountCommand::problem('funding_mode_unavailable', 422, 'Funding mode does not match the provisioning source.');
        }

        $overrides = [];
        foreach ($command->entitlements->quota_overrides as $name => $limit) {
            $overrides[(string) $name] = $limit === null ? null : (string) $limit;
        }

        $this->seeder->reserve($command->operationId, $accountId, $command->inputHash, [
            'funding_mode' => (string) $command->entitlements->funding_mode,
            'base_plan_version' => (string) $command->entitlements->base_plan_version,
            'vertical_slots' => array_values($command->entitlements->vertical_slots),
            'addon_slots' => array_values($command->entitlements->addon_slots ?? []),
            'quota_overrides' => $overrides,
        ]);
    }

    public function snapshot(ProvisionAccountCommand $command, string $accountId): array
    {
        return $this->seeder->snapshot($command->operationId, $accountId);
    }

    public function release(string $operationId, string $accountId): void
    {
        $this->seeder->release($operationId, $accountId);
    }
}
