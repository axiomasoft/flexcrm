<?php

declare(strict_types=1);

namespace FlexCrm\Sdk\Verticals;

/**
 * Zero-DDL lifecycle hook for a native vertical module.
 * Supplies deterministic seed artifacts for 3-way SHA-256 synchronization and statutory purge blockers.
 */
interface VerticalLifecycleHook
{
    /**
     * Returns initial vendor seed artifact specifications upon app installation (strictly zero DDL).
     *
     * @return list<array{
     *   artifact_kind: string,
     *   artifact_key: string,
     *   payload: array<string, mixed>,
     *   target_entity_ref?: string|null
     * }>
     */
    #[\NoDiscard]
    public function seedDefaults(string $accountId, string $installedVersion): array;

    /**
     * Returns updated vendor seed artifact specifications for 3-way SHA-256 merge on upgrade.
     *
     * @return list<array{
     *   artifact_kind: string,
     *   artifact_key: string,
     *   payload: array<string, mixed>,
     *   target_entity_ref?: string|null
     * }>
     */
    #[\NoDiscard]
    public function upgradeSeeded(string $accountId, string $fromVersion, string $toVersion): array;

    /**
     * Inspects statutory retention holds and custody blockers preventing data purge (S12).
     *
     * @return list<PurgeBlocker>
     */
    #[\NoDiscard]
    public function inspectPurgeBlockers(string $accountId): array;
}
