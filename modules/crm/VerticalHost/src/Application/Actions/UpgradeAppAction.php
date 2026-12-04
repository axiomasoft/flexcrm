<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Application\Actions;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\VerticalHost\Application\Services\ThreeWaySeedSynchronizer;
use FlexCrm\Modules\VerticalHost\Domain\Contracts\InstalledAppRepository;
use FlexCrm\Modules\VerticalHost\Domain\Contracts\VerticalRegistry;
use FlexCrm\Modules\VerticalHost\Domain\Entities\AppLifecycleEvent;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\AppLifecycleState;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(
    id: 'vertical_host.apps.upgrade',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'Upgrade an installed app or vertical via 3-way SHA-256 merge without overwriting user customizations.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/vertical-host/apps/{slug}/upgrade', successStatus: 200)]
#[ExposeWire(path: '/internal/v1/vertical-host/apps/upgrade', allowedCallers: ['crm', 'central'], mutation: true)]
#[RequiresPermission(permissionKey: 'entitlements.apps.manage', resourceParam: 'slug')]
final readonly class UpgradeAppAction
{
    /**
     * @param ?Closure(): DateTimeImmutable $clock
     */
    public function __construct(
        private InstalledAppRepository $installedApps,
        private VerticalRegistry $registry,
        private ThreeWaySeedSynchronizer $seedSynchronizer,
        private ?Closure $clock = null,
    ) {}

    #[\NoDiscard]
    public function execute(UpgradeAppInput $input, OperationContext $ctx): UpgradeAppOutput
    {
        $accountId = $ctx->accountId->value;
        $existing = $this->installedApps->findBySlug($accountId, $input->slug);
        if ($existing === null) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'vertical_host.app_not_installed',
                detail: sprintf('Application "%s" is not installed for this account.', $input->slug),
                context: ['slug' => $input->slug],
            );
        }

        if (! in_array($existing->lifecycleState, [AppLifecycleState::Active, AppLifecycleState::GraceOverQuota], true)) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'vertical_host.invalid_lifecycle_transition',
                detail: sprintf('Cannot upgrade "%s" while in state "%s".', $input->slug, $existing->lifecycleState->value),
                context: ['slug' => $input->slug, 'state' => $existing->lifecycleState->value],
            );
        }

        $manifest = $this->registry->findManifestBySlug($input->slug);
        if ($manifest === null) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'vertical_host.app_not_found',
                detail: sprintf('Application "%s" is missing from the compiled registry.', $input->slug),
                context: ['slug' => $input->slug],
            );
        }

        $targetVersion = (string) ($manifest['version'] ?? $existing->installedVersion);
        if ($input->targetVersion !== null && $input->targetVersion !== $targetVersion) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'vertical_host.version_mismatch',
                detail: sprintf('Requested targetVersion "%s" does not match compiled "%s".', $input->targetVersion, $targetVersion),
                context: ['slug' => $input->slug, 'expected' => $input->targetVersion, 'actual' => $targetVersion],
            );
        }

        $now = $this->nowUtc();
        $previousVersion = $existing->installedVersion;

        $upgradeSpecs = $this->buildUpgradeSpecs($accountId, $input->slug, $previousVersion, $targetVersion, $existing->manifestSnapshot, $manifest);
        $riskClasses = $this->extractPermissionRiskClasses($manifest);

        $report = $this->seedSynchronizer->synchronizeOnUpgrade(
            accountId: $accountId,
            installedAppId: $existing->id,
            toVendorVersion: $targetVersion,
            upgradeSpecs: $upgradeSpecs,
            permissionRiskClasses: $riskClasses,
            now: $now,
        );

        $updated = $existing->withState(
            nextState: $existing->lifecycleState,
            updatedAt: $now,
            installedVersion: $targetVersion,
            seedChecksumSha256: $report['seed_checksum_sha256'],
            manifestSnapshot: $manifest,
        );
        $this->installedApps->save($updated);

        $idempotencyKey = $ctx->idempotencyKey ?? ('upgrade:'.$input->slug.':'.$ctx->operationId->value);
        $this->installedApps->appendLifecycleEvent(new AppLifecycleEvent(
            id: UuidV7::generate(),
            accountId: $accountId,
            installedAppId: $existing->id,
            fromState: $existing->lifecycleState,
            toState: $existing->lifecycleState,
            operationId: $ctx->operationId->value,
            idempotencyKey: $idempotencyKey,
            actorId: $ctx->actorUserId->value,
            reasonCode: 'upgraded_seed_synced',
            detailsJson: [
                'from_version' => $previousVersion,
                'to_version' => $targetVersion,
                'upgraded_keys' => $report['upgraded_keys'],
                'preserved_customized_keys' => $report['preserved_customized_keys'],
                'skipped_critical_permissions' => $report['skipped_critical_permissions'],
            ],
            occurredAt: $now,
        ));

        return new UpgradeAppOutput(
            installedAppId: $updated->id,
            slug: $updated->slug,
            previousVersion: $previousVersion,
            installedVersion: $targetVersion,
            seedChecksumSha256: $report['seed_checksum_sha256'],
            upgradedArtifactKeys: [...$report['created_keys'], ...$report['upgraded_keys']],
            preservedCustomizedKeys: $report['preserved_customized_keys'],
            skippedCriticalPermissions: $report['skipped_critical_permissions'],
        );
    }

    /**
     * @param array<string, mixed> $previousManifest
     * @param array<string, mixed> $newManifest
     * @return list<array{
     *   artifact_kind: string,
     *   artifact_key: string,
     *   payload: array<string, mixed>,
     *   previous_grants?: list<string>,
     *   target_entity_ref?: string|null
     * }>
     */
    private function buildUpgradeSpecs(
        string $accountId,
        string $slug,
        string $fromVersion,
        string $toVersion,
        array $previousManifest,
        array $newManifest,
    ): array {
        $prevGrantsByRole = [];
        $prevPermBlock = $previousManifest['permissions'] ?? null;
        if (is_array($prevPermBlock) && is_array($prevPermBlock['role_presets'] ?? null)) {
            foreach ($prevPermBlock['role_presets'] as $preset) {
                if (is_array($preset) && is_string($preset['key'] ?? null) && is_array($preset['grants'] ?? null)) {
                    $grants = [];
                    foreach ($preset['grants'] as $g) {
                        if (is_string($g)) {
                            $grants[] = $g;
                        }
                    }
                    $prevGrantsByRole[$preset['key']] = $grants;
                }
            }
        }

        $verticalModule = $this->registry->resolveModule($slug);
        if ($verticalModule !== null) {
            $rawSpecs = $verticalModule->lifecycle()->upgradeSeeded($accountId, $fromVersion, $toVersion);
            $enriched = [];
            foreach ($rawSpecs as $spec) {
                if ($spec['artifact_kind'] === 'role_preset' && isset($prevGrantsByRole[$spec['artifact_key']])) {
                    $spec['previous_grants'] = $prevGrantsByRole[$spec['artifact_key']];
                }
                $enriched[] = $spec;
            }

            return $enriched;
        }

        $specs = [];
        $permBlock = $newManifest['permissions'] ?? null;
        if (is_array($permBlock) && is_array($permBlock['role_presets'] ?? null)) {
            foreach ($permBlock['role_presets'] as $preset) {
                if (! is_array($preset) || ! is_string($preset['key'] ?? null)) {
                    continue;
                }
                $key = $preset['key'];
                $entry = [
                    'artifact_kind' => 'role_preset',
                    'artifact_key' => $key,
                    'payload' => $preset,
                ];
                if (isset($prevGrantsByRole[$key])) {
                    $entry['previous_grants'] = $prevGrantsByRole[$key];
                }
                $specs[] = $entry;
            }
        }

        foreach (($newManifest['placements'] ?? []) as $placement) {
            if (! is_array($placement) || ! is_string($placement['placement_code'] ?? null)) {
                continue;
            }
            $specs[] = [
                'artifact_kind' => 'placement_binding',
                'artifact_key' => $placement['placement_code'],
                'payload' => $placement,
            ];
        }

        return $specs;
    }

    /**
     * @param array<string, mixed> $manifest
     * @return array<string, string>
     */
    private function extractPermissionRiskClasses(array $manifest): array
    {
        $riskMap = [];
        $permBlock = $manifest['permissions'] ?? null;
        if (is_array($permBlock) && is_array($permBlock['catalog'] ?? null)) {
            foreach ($permBlock['catalog'] as $entry) {
                if (is_array($entry) && is_string($entry['key'] ?? null)) {
                    $riskMap[$entry['key']] = is_string($entry['risk_class'] ?? null)
                        ? $entry['risk_class']
                        : 'standard';
                }
            }
        }

        return $riskMap;
    }

    private function nowUtc(): DateTimeImmutable
    {
        if ($this->clock !== null) {
            return ($this->clock)();
        }

        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }
}
