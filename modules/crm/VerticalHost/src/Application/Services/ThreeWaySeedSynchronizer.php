<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Application\Services;

use Closure;
use DateTimeImmutable;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\VerticalHost\Domain\Contracts\SeededArtifactRepository;
use FlexCrm\Modules\VerticalHost\Domain\Entities\SeededArtifact;

/**
 * Deterministic 3-way SHA-256 seed synchronizer (`mod.seeded_artifacts`, strictly zero runtime DDL).
 *
 * Invariants:
 * - Compares `vendor_payload_sha256` vs `current_payload_sha256` on upgrade.
 * - Uncustomized artifacts (`is_user_customized === false`) are automatically upgraded to the new vendor payload.
 * - Customized artifacts (`is_user_customized === true`) remain untouched.
 * - Critical permissions (`risk_class === 'critical'`) are NEVER silently auto-granted to existing non-owner roles on upgrade.
 */
final readonly class ThreeWaySeedSynchronizer
{
    /**
     * @param ?Closure(string, string, array<string, mixed>): void $artifactMaterializer Optional DML applier `(artifactKind, artifactKey, effectivePayload)`
     */
    public function __construct(
        private SeededArtifactRepository $artifacts,
        private JcsCanonicalizer $canonicalizer = new JcsCanonicalizer(),
        private ?Closure $artifactMaterializer = null,
    ) {}

    /**
     * @param list<array{
     *   artifact_kind: string,
     *   artifact_key: string,
     *   payload: array<string, mixed>,
     *   target_entity_ref?: string|null
     * }> $seedSpecs
     * @return array{
     *   seed_checksum_sha256: string,
     *   created_keys: list<string>
     * }
     */
    #[\NoDiscard]
    public function synchronizeOnInstall(
        string $accountId,
        string $installedAppId,
        string $vendorVersion,
        array $seedSpecs,
        DateTimeImmutable $now,
    ): array {
        $existing = $this->artifacts->listByInstalledApp($accountId, $installedAppId);
        $createdKeys = [];
        $digests = [];

        foreach ($seedSpecs as $spec) {
            $kind = $this->assertArtifactKind($spec['artifact_kind']);
            $key = $this->assertNonEmpty($spec['artifact_key'], 'artifact_key');
            $compositeKey = $kind.':'.$key;

            $vendorSha = $this->computePayloadSha256($spec['payload']);
            $digests[$compositeKey] = $vendorSha;

            $prev = $existing[$compositeKey] ?? null;
            if ($prev !== null && $prev->isUserCustomized) {
                continue;
            }

            $artifact = new SeededArtifact(
                id: $prev !== null ? $prev->id : UuidV7::generate(),
                accountId: $accountId,
                installedAppId: $installedAppId,
                artifactKind: $kind,
                artifactKey: $key,
                targetEntityRef: $spec['target_entity_ref'] ?? null,
                vendorVersion: $vendorVersion,
                vendorPayloadSha256: $vendorSha,
                currentPayloadSha256: $vendorSha,
                syncedAt: $now,
            );

            $this->artifacts->upsert($artifact);
            if ($this->artifactMaterializer !== null) {
                ($this->artifactMaterializer)($kind, $key, $spec['payload']);
            }
            $createdKeys[] = $compositeKey;
        }

        return [
            'seed_checksum_sha256' => $this->computeBundleSha256($digests),
            'created_keys' => $createdKeys,
        ];
    }

    /**
     * @param list<array{
     *   artifact_kind: string,
     *   artifact_key: string,
     *   payload: array<string, mixed>,
     *   previous_grants?: list<string>,
     *   target_entity_ref?: string|null
     * }> $upgradeSpecs
     * @param array<string, string> $permissionRiskClasses Map of `permission_key => 'standard'|'sensitive'|'critical'`
     * @return array{
     *   seed_checksum_sha256: string,
     *   created_keys: list<string>,
     *   upgraded_keys: list<string>,
     *   preserved_customized_keys: list<string>,
     *   unchanged_keys: list<string>,
     *   skipped_critical_permissions: array<string, list<string>>,
     *   effective_role_grants: array<string, list<string>>
     * }
     */
    #[\NoDiscard]
    public function synchronizeOnUpgrade(
        string $accountId,
        string $installedAppId,
        string $toVendorVersion,
        array $upgradeSpecs,
        array $permissionRiskClasses,
        DateTimeImmutable $now,
    ): array {
        $existingMap = $this->artifacts->listByInstalledApp($accountId, $installedAppId);

        $createdKeys = [];
        $upgradedKeys = [];
        $preservedCustomizedKeys = [];
        $unchangedKeys = [];
        $skippedCriticalPermissions = [];
        $effectiveRoleGrants = [];
        $digests = [];

        foreach ($upgradeSpecs as $spec) {
            $kind = $this->assertArtifactKind($spec['artifact_kind']);
            $key = $this->assertNonEmpty($spec['artifact_key'], 'artifact_key');
            $compositeKey = $kind.':'.$key;
            $effectivePayload = $spec['payload'];

            $existing = $existingMap[$compositeKey] ?? null;

            if ($existing === null) {
                $vendorSha = $this->computePayloadSha256($effectivePayload);
                $digests[$compositeKey] = $vendorSha;

                if ($kind === 'role_preset' && is_array($effectivePayload['grants'] ?? null)) {
                    $effectiveRoleGrants[$key] = $this->stringList($effectivePayload['grants']);
                }

                $created = new SeededArtifact(
                    id: UuidV7::generate(),
                    accountId: $accountId,
                    installedAppId: $installedAppId,
                    artifactKind: $kind,
                    artifactKey: $key,
                    targetEntityRef: $spec['target_entity_ref'] ?? null,
                    vendorVersion: $toVendorVersion,
                    vendorPayloadSha256: $vendorSha,
                    currentPayloadSha256: $vendorSha,
                    syncedAt: $now,
                );
                $this->artifacts->upsert($created);
                if ($this->artifactMaterializer !== null) {
                    ($this->artifactMaterializer)($kind, $key, $effectivePayload);
                }
                $createdKeys[] = $compositeKey;

                continue;
            }

            if ($existing->isUserCustomized) {
                $digests[$compositeKey] = $existing->currentPayloadSha256;
                $preservedCustomizedKeys[] = $compositeKey;

                continue;
            }

            if ($kind === 'role_preset' && is_array($effectivePayload['grants'] ?? null)) {
                $candidateGrants = $this->stringList($effectivePayload['grants']);
                $previousGrants = isset($spec['previous_grants'])
                    ? $this->stringList($spec['previous_grants'])
                    : [];
                $isOwnerPreset = ($effectivePayload['is_account_owner_archetype'] ?? false) === true;

                $filteredGrants = [];
                $blockedForRole = [];
                foreach ($candidateGrants as $permKey) {
                    $wasAlreadyGranted = in_array($permKey, $previousGrants, true);
                    $riskClass = strtolower((string) ($permissionRiskClasses[$permKey] ?? 'standard'));

                    if (! $wasAlreadyGranted && $riskClass === 'critical' && ! $isOwnerPreset) {
                        $blockedForRole[] = $permKey;

                        continue;
                    }
                    $filteredGrants[] = $permKey;
                }

                if ($blockedForRole !== []) {
                    $skippedCriticalPermissions[$key] = $blockedForRole;
                }

                $effectivePayload['grants'] = $filteredGrants;
                $effectiveRoleGrants[$key] = $filteredGrants;
            }

            $newVendorSha = $this->computePayloadSha256($effectivePayload);
            $digests[$compositeKey] = $newVendorSha;

            if (hash_equals($existing->vendorPayloadSha256, $newVendorSha)) {
                $unchangedKeys[] = $compositeKey;

                continue;
            }

            $upgraded = $existing->withUpgradedVendorPayload(
                newVendorVersion: $toVendorVersion,
                newVendorSha256: $newVendorSha,
                syncedAt: $now,
            );
            $this->artifacts->upsert($upgraded);
            if ($this->artifactMaterializer !== null) {
                ($this->artifactMaterializer)($kind, $key, $effectivePayload);
            }
            $upgradedKeys[] = $compositeKey;
        }

        return [
            'seed_checksum_sha256' => $this->computeBundleSha256($digests),
            'created_keys' => $createdKeys,
            'upgraded_keys' => $upgradedKeys,
            'preserved_customized_keys' => $preservedCustomizedKeys,
            'unchanged_keys' => $unchangedKeys,
            'skipped_critical_permissions' => $skippedCriticalPermissions,
            'effective_role_grants' => $effectiveRoleGrants,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[\NoDiscard]
    public function computePayloadSha256(array $payload): string
    {
        return hash('sha256', $this->canonicalizer->canonicalizeValue($payload, true));
    }

    /**
     * @param array<string, string> $digests
     */
    private function computeBundleSha256(array $digests): string
    {
        ksort($digests, SORT_STRING);

        return hash('sha256', $this->canonicalizer->canonicalizeValue($digests, true));
    }

    private function assertArtifactKind(string $kind): string
    {
        if (! in_array($kind, SeededArtifact::ALLOWED_KINDS, true)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'vertical_host.invalid_artifact_kind',
                detail: sprintf('Unsupported seed artifact kind "%s".', $kind),
                context: ['artifact_kind' => $kind],
            );
        }

        return $kind;
    }

    private function assertNonEmpty(string $value, string $field): string
    {
        if (trim($value) === '') {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'vertical_host.empty_seed_field',
                detail: sprintf('Seed artifact field "%s" must not be empty.', $field),
            );
        }

        return $value;
    }

    /**
     * @param array<mixed> $raw
     * @return list<string>
     */
    private function stringList(array $raw): array
    {
        $out = [];
        foreach ($raw as $item) {
            if (is_string($item) && $item !== '') {
                $out[] = $item;
            }
        }

        return $out;
    }
}
