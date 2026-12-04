<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Application\Actions;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\VerticalHost\Application\Services\ThreeWaySeedSynchronizer;
use FlexCrm\Modules\VerticalHost\Application\Services\VerticalCoreWiringOrchestrator;
use FlexCrm\Modules\VerticalHost\Domain\Contracts\InstalledAppRepository;
use FlexCrm\Modules\VerticalHost\Domain\Contracts\VerticalRegistry;
use FlexCrm\Modules\VerticalHost\Domain\Entities\AppLifecycleEvent;
use FlexCrm\Modules\VerticalHost\Domain\Entities\InstalledApp;
use FlexCrm\Modules\VerticalHost\Domain\Events\AppInstalledV1;
use FlexCrm\Modules\VerticalHost\Domain\Events\AppLifecycleChangedV1;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\AppCode;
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
    id: 'vertical_host.apps.install',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'Install an app or vertical via zero-DDL 3-way SHA-256 seed synchronization.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/vertical-host/apps/install', successStatus: 201)]
#[ExposeWire(path: '/internal/v1/vertical-host/apps/install', allowedCallers: ['crm', 'central', 'ai'], mutation: true)]
#[RequiresPermission(permissionKey: 'entitlements.apps.manage')]
final readonly class InstallAppAction
{
    /**
     * @param ?Closure(): DateTimeImmutable $clock
     * @param ?Closure(object): void $eventPublisher
     */
    public function __construct(
        private InstalledAppRepository $installedApps,
        private VerticalRegistry $registry,
        private ThreeWaySeedSynchronizer $seedSynchronizer,
        private ?TariffGatePort $tariffGate = null,
        private ?VerticalCoreWiringOrchestrator $wiringOrchestrator = null,
        private ?Closure $clock = null,
        private ?Closure $eventPublisher = null,
    ) {}

    #[\NoDiscard]
    public function execute(InstallAppInput $input, OperationContext $ctx): InstallAppOutput
    {
        $manifest = $this->registry->findManifestBySlug($input->slug);
        if ($manifest === null) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'vertical_host.app_not_found',
                detail: sprintf('Application "%s" is not registered in the compiled vertical catalog.', $input->slug),
                context: ['slug' => $input->slug],
            );
        }

        $version = (string) ($manifest['version'] ?? '1.0.0');
        if ($input->expectedVersion !== null && $input->expectedVersion !== $version) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'vertical_host.version_mismatch',
                detail: sprintf('Requested version "%s" does not match compiled version "%s".', $input->expectedVersion, $version),
                context: ['slug' => $input->slug, 'expected' => $input->expectedVersion, 'actual' => $version],
            );
        }

        $accountId = $ctx->accountId->value;
        $tariffSlot = (string) ($manifest['tariff_slot'] ?? '');

        if ($this->tariffGate === null || ! $this->tariffGate->hasFeature($accountId, $tariffSlot, true, $ctx->policyEpoch)) {
            throw new DomainProblem(
                category: ProblemCategory::EntitlementRequired,
                errorCode: 'entitlements.tariff_slot_required',
                detail: sprintf('Account does not hold an active "%s" entitlement slot.', $tariffSlot),
                context: ['slug' => $input->slug, 'slot' => $tariffSlot],
                httpStatusOverride: 403,
            );
        }

        $now = $this->nowUtc();
        $existing = $this->installedApps->findBySlug($accountId, $input->slug);

        if ($existing !== null && $existing->lifecycleState === AppLifecycleState::Active) {
            return new InstallAppOutput(
                installedAppId: $existing->id,
                appCode: $existing->appCode->value,
                slug: $existing->slug,
                lifecycleState: $existing->lifecycleState,
                installedVersion: $existing->installedVersion,
                seedChecksumSha256: $existing->seedChecksumSha256,
                seededArtifactKeys: [],
            );
        }

        if ($existing !== null && ! $existing->lifecycleState->canTransitionTo(AppLifecycleState::ProvisioningSeed)) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'vertical_host.invalid_lifecycle_transition',
                detail: sprintf('Cannot install "%s" from state "%s".', $input->slug, $existing->lifecycleState->value),
                context: ['slug' => $input->slug, 'state' => $existing->lifecycleState->value],
            );
        }

        $appId = $existing !== null ? $existing->id : UuidV7::generate();
        $fromState = $existing !== null ? $existing->lifecycleState : AppLifecycleState::Available;

        $provisioning = new InstalledApp(
            id: $appId,
            accountId: $accountId,
            appCode: AppCode::fromString((string) ($manifest['app_code'] ?? '')),
            slug: $input->slug,
            deliveryTier: (string) ($manifest['delivery_tier'] ?? 'native_vertical'),
            trustTier: (string) ($manifest['trust_tier'] ?? 'first_party_native'),
            tariffSlot: $tariffSlot,
            companionExternalSlot: isset($manifest['companion_external_slot']) && is_string($manifest['companion_external_slot'])
                ? $manifest['companion_external_slot']
                : null,
            lifecycleState: AppLifecycleState::ProvisioningSeed,
            installedVersion: $version,
            seedChecksumSha256: str_repeat('0', 64),
            manifestSnapshot: $manifest,
            installedBy: $ctx->actorUserId->value,
            installedAt: $existing !== null ? $existing->installedAt : $now,
            updatedAt: $now,
        );
        $this->installedApps->save($provisioning);

        $idempotencyBase = $ctx->idempotencyKey ?? ('install:'.$input->slug.':'.$ctx->operationId->value);
        $this->installedApps->appendLifecycleEvent(new AppLifecycleEvent(
            id: UuidV7::generate(),
            accountId: $accountId,
            installedAppId: $appId,
            fromState: $fromState,
            toState: AppLifecycleState::ProvisioningSeed,
            operationId: $ctx->operationId->value,
            idempotencyKey: $idempotencyBase.':provisioning',
            actorId: $ctx->actorUserId->value,
            reasonCode: 'install_requested',
            detailsJson: ['version' => $version],
            occurredAt: $now,
        ));
        if ($this->eventPublisher !== null) {
            ($this->eventPublisher)(new AppLifecycleChangedV1(
                installedAppId: $appId,
                accountId: $accountId,
                slug: $input->slug,
                fromState: $fromState,
                toState: AppLifecycleState::ProvisioningSeed,
                operationId: $ctx->operationId->value,
                reasonCode: 'install_requested',
                actorId: $ctx->actorUserId->value,
                occurredAt: $now,
            ));
        }

        $seedSpecs = $this->collectSeedSpecs($accountId, $input->slug, $version, $manifest);
        $syncReport = $this->seedSynchronizer->synchronizeOnInstall(
            accountId: $accountId,
            installedAppId: $appId,
            vendorVersion: $version,
            seedSpecs: $seedSpecs,
            now: $now,
        );

        $verticalModule = $this->registry->resolveModule($input->slug);
        if ($verticalModule !== null && $this->wiringOrchestrator !== null) {
            $_wired = $this->wiringOrchestrator->wireContributor($verticalModule->entityTypes());
        }

        $active = $provisioning->withState(
            nextState: AppLifecycleState::Active,
            updatedAt: $now,
            installedVersion: $version,
            seedChecksumSha256: $syncReport['seed_checksum_sha256'],
            manifestSnapshot: $manifest,
        );
        $this->installedApps->save($active);

        $this->installedApps->appendLifecycleEvent(new AppLifecycleEvent(
            id: UuidV7::generate(),
            accountId: $accountId,
            installedAppId: $appId,
            fromState: AppLifecycleState::ProvisioningSeed,
            toState: AppLifecycleState::Active,
            operationId: $ctx->operationId->value,
            idempotencyKey: $idempotencyBase.':active',
            actorId: $ctx->actorUserId->value,
            reasonCode: 'seed_completed',
            detailsJson: [
                'version' => $version,
                'seed_checksum_sha256' => $syncReport['seed_checksum_sha256'],
                'seeded_count' => count($syncReport['created_keys']),
            ],
            occurredAt: $now,
        ));
        if ($this->eventPublisher !== null) {
            ($this->eventPublisher)(new AppLifecycleChangedV1(
                installedAppId: $appId,
                accountId: $accountId,
                slug: $input->slug,
                fromState: AppLifecycleState::ProvisioningSeed,
                toState: AppLifecycleState::Active,
                operationId: $ctx->operationId->value,
                reasonCode: 'seed_completed',
                actorId: $ctx->actorUserId->value,
                occurredAt: $now,
            ));
            ($this->eventPublisher)(new AppInstalledV1(
                installedAppId: $active->id,
                accountId: $accountId,
                appCode: $active->appCode->value,
                slug: $active->slug,
                deliveryTier: $active->deliveryTier,
                tariffSlot: $active->tariffSlot,
                installedVersion: $active->installedVersion,
                seedChecksumSha256: $active->seedChecksumSha256,
                actorId: $ctx->actorUserId->value,
                occurredAt: $now,
            ));
        }

        return new InstallAppOutput(
            installedAppId: $active->id,
            appCode: $active->appCode->value,
            slug: $active->slug,
            lifecycleState: $active->lifecycleState,
            installedVersion: $active->installedVersion,
            seedChecksumSha256: $active->seedChecksumSha256,
            seededArtifactKeys: $syncReport['created_keys'],
        );
    }

    /**
     * @param array<string, mixed> $manifest
     * @return list<array{artifact_kind: string, artifact_key: string, payload: array<string, mixed>, target_entity_ref?: string|null}>
     */
    private function collectSeedSpecs(string $accountId, string $slug, string $version, array $manifest): array
    {
        $verticalModule = $this->registry->resolveModule($slug);
        if ($verticalModule !== null) {
            return $verticalModule->lifecycle()->seedDefaults($accountId, $version);
        }

        $specs = [];
        $permBlock = $manifest['permissions'] ?? null;
        if (is_array($permBlock) && is_array($permBlock['role_presets'] ?? null)) {
            foreach ($permBlock['role_presets'] as $preset) {
                if (! is_array($preset) || ! is_string($preset['key'] ?? null)) {
                    continue;
                }
                $specs[] = [
                    'artifact_kind' => 'role_preset',
                    'artifact_key' => $preset['key'],
                    'payload' => $preset,
                ];
            }
        }

        foreach (($manifest['placements'] ?? []) as $placement) {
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

    private function nowUtc(): DateTimeImmutable
    {
        if ($this->clock !== null) {
            return ($this->clock)();
        }

        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }
}
