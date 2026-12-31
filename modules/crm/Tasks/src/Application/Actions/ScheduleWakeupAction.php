<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Actions;

use DateTimeImmutable;
use DateTimeZone;
use Exception;
use FlexCMS\Kernel\Problem\DomainProblem;
use FlexCMS\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Tasks\Domain\Contracts\WakeupScheduler;
use FlexCMS\Sdk\Attributes\ExposeWire;
use FlexCMS\Sdk\Attributes\HitlPolicy;
use FlexCMS\Sdk\Attributes\IdempotencyPolicy;
use FlexCMS\Sdk\Attributes\Operation;
use FlexCMS\Sdk\Attributes\RequiresEntitlement;
use FlexCMS\Sdk\Attributes\RequiresPermission;
use FlexCMS\Sdk\Operations\OperationContext;
use JsonException;

final readonly class ScheduleWakeupInput
{
    public function __construct(
        public string $wakeupType,
        public string $dedupeKey,
        public string $entityType,
        public string $entityId,
        public string $dueAtIso8601,
        public string $action = 'schedule',
        public ?string $payloadJson = null,
    ) {}
}

final readonly class ScheduleWakeupOutput
{
    public function __construct(
        public ?string $wakeupId,
        public string $action,
        public string $dedupeKey,
    ) {}
}

#[Operation(
    id: 'tasks.wakeups.schedule',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::NONE,
    summary: 'Wire-only operation to schedule or cancel a delayed wakeup trigger via WakeupDriver',
)]
#[ExposeWire(path: '/internal/v1/tasks/wakeups/schedule', allowedCallers: ['crm'], mutation: true)]
#[RequiresEntitlement(appSlot: 'plan:base')]
#[RequiresPermission('wire.tasks.schedule_wakeup')]
final readonly class ScheduleWakeupAction
{
    public function __construct(
        private WakeupScheduler $wakeups,
    ) {}

    #[\NoDiscard]
    public function execute(ScheduleWakeupInput $in, OperationContext $ctx): ScheduleWakeupOutput
    {
        if ($ctx->channel === 'wire' && $ctx->callerApp !== 'crm') {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'tasks.wire_caller_forbidden',
                detail: sprintf('Caller cell "%s" is not allowed to schedule task wakeups.', (string) $ctx->callerApp),
            );
        }

        $companyId = $ctx->activeScopeId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'tasks.active_company_required',
            detail: 'Scheduling a wakeup requires an active company.',
        );

        if ($in->action === 'cancel') {
            $cancelledId = $this->wakeups->cancel(
                companyId: $companyId,
                wakeupType: $in->wakeupType,
                dedupeKey: $in->dedupeKey,
                context: $ctx,
            );

            return new ScheduleWakeupOutput(
                wakeupId: $cancelledId,
                action: 'cancel',
                dedupeKey: $in->dedupeKey,
            );
        }

        if ($in->action !== 'schedule') {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'tasks.invalid_wakeup_action',
                detail: sprintf('Unsupported wakeup action "%s"; expected "schedule" or "cancel".', $in->action),
            );
        }

        try {
            $dueAtUtc = (new DateTimeImmutable($in->dueAtIso8601))->setTimezone(new DateTimeZone('UTC'));
        } catch (Exception) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'tasks.invalid_timestamp',
                detail: 'due_at_iso8601 must be a valid ISO-8601 timestamp.',
            );
        }

        $payload = [];
        if ($in->payloadJson !== null && trim($in->payloadJson) !== '') {
            try {
                $decoded = json_decode($in->payloadJson, true, 16, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'tasks.invalid_wakeup_payload',
                    detail: 'payload_json must be valid JSON.',
                );
            }
            if (! is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'tasks.invalid_wakeup_payload',
                    detail: 'payload_json must decode to a JSON object.',
                );
            }
            /** @var array<string, scalar|null|array<mixed>> $decoded */
            $payload = $decoded;
        }

        $wakeupId = $this->wakeups->schedule(
            companyId: $companyId,
            entityType: strtolower(trim($in->entityType)),
            entityId: strtolower(trim($in->entityId)),
            wakeupType: trim($in->wakeupType),
            dedupeKey: $in->dedupeKey,
            dueAtUtc: $dueAtUtc,
            payload: $payload,
            correlationId: $ctx->operationId->value,
            context: $ctx,
        );

        return new ScheduleWakeupOutput(
            wakeupId: $wakeupId,
            action: 'schedule',
            dedupeKey: $in->dedupeKey,
        );
    }
}
