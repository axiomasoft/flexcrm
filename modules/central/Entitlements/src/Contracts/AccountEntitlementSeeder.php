<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Contracts;

/**
 * Cross-module contract allowing Provisioning to seed, snapshot, and release account entitlements
 * without importing any Entitlements internals.
 */
interface AccountEntitlementSeeder
{
    /**
     * @param  array{
     *     funding_mode: string,
     *     base_plan_version: string,
     *     vertical_slots: list<string>,
     *     addon_slots: list<string>,
     *     quota_overrides: array<string, ?string>
     * }  $entitlements
     */
    public function reserve(string $operationId, string $accountId, string $inputHash, array $entitlements): void;

    /**
     * @return array<string, mixed>
     */
    public function snapshot(string $operationId, string $accountId): array;

    public function release(string $operationId, string $accountId): void;
}
