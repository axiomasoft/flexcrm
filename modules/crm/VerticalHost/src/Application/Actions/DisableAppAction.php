<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Application\Actions;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexCMS\Kernel\Identifiers\UuidV7;
use FlexCMS\Kernel\Problem\DomainProblem;
use FlexCMS\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\VerticalHost\Domain\Contracts\InstalledAppRepository;
use FlexCrm\Modules\VerticalHost\Domain\Entities\AppLifecycleEvent;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\AppLifecycleState;
use FlexCMS\Sdk\Attributes\ExposeRest;
use FlexCMS\Sdk\Attributes\ExposeWire;
use FlexCMS\Sdk\Attributes\HitlPolicy;
use FlexCMS\Sdk\Attributes\HttpMethod;
use FlexCMS\Sdk\Attributes\IdempotencyPolicy;
use FlexCMS\Sdk\Attributes\Operation;
use FlexCMS\Sdk\Attributes\RequiresPermission;
use FlexCMS\Sdk\Operations\OperationContext;

#[Operation(
    id: 'vertical_host.apps.disable',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'Disable an installed app into suspended_readonly with strictly zero deleted domain rows.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/vertical-host/apps/{slug}/disable', successStatus: 200)]
#[ExposeWire(path: '/internal/v1/vertical-host/apps/disable', allowedCallers: ['crm', 'central'], mutation: true)]
#[RequiresPermission(permissionKey: 'entitlements.apps.manage', resourceParam: 'slug')]
final readonly class DisableAppAction
{
    /**
     * @param ?Closure(): DateTimeImmutable $clock
     */
    public function __construct(
        private InstalledAppRepository $installedApps,
        private ?Closure $clock = null,
    ) {}

    #[\NoDiscard]
    public function execute(DisableAppInput $input, OperationContext $ctx): DisableAppOutput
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

        if ($existing->lifecycleState === AppLifecycleState::SuspendedReadonly) {
            return new DisableAppOutput(
                installedAppId: $existing->id,
                slug: $existing->slug,
                previousState: $existing->lifecycleState,
                lifecycleState: AppLifecycleState::SuspendedReadonly,
                deletedRowsCount: 0,
            );
        }

        if (! $existing->lifecycleState->canTransitionTo(AppLifecycleState::SuspendedReadonly)) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'vertical_host.invalid_lifecycle_transition',
                detail: sprintf('Cannot disable "%s" from state "%s".', $input->slug, $existing->lifecycleState->value),
                context: ['slug' => $input->slug, 'state' => $existing->lifecycleState->value],
            );
        }

        $now = $this->nowUtc();
        $suspended = $existing->withState(AppLifecycleState::SuspendedReadonly, $now);
        $this->installedApps->save($suspended);

        $idempotencyKey = $ctx->idempotencyKey ?? ('disable:'.$input->slug.':'.$ctx->operationId->value);
        $this->installedApps->appendLifecycleEvent(new AppLifecycleEvent(
            id: UuidV7::generate(),
            accountId: $accountId,
            installedAppId: $existing->id,
            fromState: $existing->lifecycleState,
            toState: AppLifecycleState::SuspendedReadonly,
            operationId: $ctx->operationId->value,
            idempotencyKey: $idempotencyKey,
            actorId: $ctx->actorId->value,
            reasonCode: $input->reasonCode,
            detailsJson: ['deleted_rows' => 0],
            occurredAt: $now,
        ));

        return new DisableAppOutput(
            installedAppId: $suspended->id,
            slug: $suspended->slug,
            previousState: $existing->lifecycleState,
            lifecycleState: AppLifecycleState::SuspendedReadonly,
            deletedRowsCount: 0,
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
