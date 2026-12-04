<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Application\Actions;

use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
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
    id: 'vertical_host.apps.start_offboard_export',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'Inspect statutory purge blockers and transition a suspended_readonly app to offboarding_export.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/vertical-host/apps/{slug}/offboard-export', successStatus: 202)]
#[ExposeWire(path: '/internal/v1/vertical-host/apps/offboard-export', allowedCallers: ['crm', 'central'], mutation: true)]
#[RequiresPermission(permissionKey: 'entitlements.apps.manage', resourceParam: 'slug')]
final readonly class StartOffboardExportAction
{
    /**
     * @param ?Closure(): DateTimeImmutable $clock
     */
    public function __construct(
        private InstalledAppRepository $installedApps,
        private VerticalRegistry $registry,
        private ?Closure $clock = null,
    ) {}

    #[\NoDiscard]
    public function execute(StartOffboardExportInput $input, OperationContext $ctx): StartOffboardExportOutput
    {
        $accountId = $ctx->accountId->value;
        $existing = $this->installedApps->findBySlug($accountId, $input->slug);
        if ($existing === null) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'vertical_host.app_not_installed',
                detail: sprintf('Application "%s" is not installed.', $input->slug),
                context: ['slug' => $input->slug],
            );
        }

        if (! $existing->lifecycleState->canTransitionTo(AppLifecycleState::OffboardingExport)) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'vertical_host.invalid_lifecycle_transition',
                detail: sprintf(
                    'Application "%s" must be in suspended_readonly before starting offboarding export (current: "%s").',
                    $input->slug,
                    $existing->lifecycleState->value,
                ),
                context: ['slug' => $input->slug, 'state' => $existing->lifecycleState->value],
            );
        }

        $now = $this->nowUtc();
        $blockerCodes = [];
        $maxRetainUntil = null;

        $module = $this->registry->resolveModule($input->slug);
        if ($module !== null) {
            foreach ($module->lifecycle()->inspectPurgeBlockers($accountId) as $blocker) {
                $blockerCodes[] = $blocker->blockerCode;
                if ($blocker->retainUntil !== null && ($maxRetainUntil === null || $blocker->retainUntil > $maxRetainUntil)) {
                    $maxRetainUntil = $blocker->retainUntil;
                }
            }
        }

        $blockerCodes = array_values(array_unique($blockerCodes, SORT_STRING));
        sort($blockerCodes, SORT_STRING);

        $offboarding = $existing->withState(
            nextState: AppLifecycleState::OffboardingExport,
            updatedAt: $now,
            purgeEligibleAfter: $maxRetainUntil,
        );
        $this->installedApps->save($offboarding);

        $idempotencyKey = $ctx->idempotencyKey ?? ('offboard:'.$input->slug.':'.$ctx->operationId->value);
        $this->installedApps->appendLifecycleEvent(new AppLifecycleEvent(
            id: UuidV7::generate(),
            accountId: $accountId,
            installedAppId: $existing->id,
            fromState: $existing->lifecycleState,
            toState: AppLifecycleState::OffboardingExport,
            operationId: $ctx->operationId->value,
            idempotencyKey: $idempotencyKey,
            actorId: $ctx->actorUserId->value,
            reasonCode: $input->reasonCode,
            detailsJson: [
                'purge_blocker_codes' => $blockerCodes,
                'purge_eligible_after' => $maxRetainUntil?->format(DateTimeInterface::ATOM),
            ],
            occurredAt: $now,
        ));

        return new StartOffboardExportOutput(
            installedAppId: $offboarding->id,
            slug: $offboarding->slug,
            lifecycleState: AppLifecycleState::OffboardingExport,
            purgeBlockerCodes: $blockerCodes,
            purgeEligibleAfterIso: $maxRetainUntil?->format(DateTimeInterface::ATOM),
        );
    }

    private function nowUtc(): DateTimeImmutable
    {
        if ($this->clock !== null) {
            return ($this->clock)();
        }

        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }
}
