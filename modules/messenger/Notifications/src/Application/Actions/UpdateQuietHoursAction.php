<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Application\Actions;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Notifications\Application\Dto\{UpdateQuietHoursInput, UpdateQuietHoursOutput};
use FlexCrm\Modules\Notifications\Application\Ports\Notifications;
use FlexCrm\Sdk\Attributes\{ExposeMcp, ExposeRest, ExposeWire, HitlPolicy, HttpMethod, IdempotencyPolicy, Operation, RequiresEntitlement, RequiresPermission};
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(
    id: 'notifications.preferences.update_quiet_hours',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    summary: 'Update digest mode and quiet hours preferences for non-mandatory categories.',
)]
#[ExposeRest(method: HttpMethod::PATCH, path: '/api/v1/notifications/preferences/quiet-hours')]
#[ExposeWire(path: '/internal/v1/notifications/preferences/update-quiet-hours', allowedCallers: ['messenger', 'ai'])]
#[ExposeMcp(name: 'notifications_update_quiet_hours', description: 'Configure digest schedule and quiet hours for notification categories.')]
#[RequiresPermission('notifications.preferences.manage')]
#[RequiresEntitlement(featureKey: 'notifications.core.enabled', appSlot: 'plan:base')]
final readonly class UpdateQuietHoursAction
{
    private const array MANDATORY_CATEGORIES = ['requires_ack', 'security', 'role_revoke', 'hitl'];

    public function __construct(private ?Notifications $notifications = null) {}

    #[\NoDiscard]
    public function execute(UpdateQuietHoursInput $input, OperationContext $ctx): UpdateQuietHoursOutput
    {
        if (!in_array($input->digestMode, ['instant', 'hourly', 'daily', 'off'], true)) {
            throw new DomainProblem(ProblemCategory::Validation, 'notifications.invalid_digest_mode', 'Digest mode is invalid.');
        }
        $hasQuiet = $input->startMinute !== null || $input->endMinute !== null;
        if (in_array($input->category, self::MANDATORY_CATEGORIES, true)
            && ($input->digestMode !== 'instant' || $hasQuiet)) {
            throw new DomainProblem(ProblemCategory::Validation, 'notifications.mandatory_category_immutable', 'Mandatory notification categories require instant delivery without quiet hours.');
        }
        if ($this->notifications === null) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'notifications.store_unavailable', 'Notifications store is unavailable.');
        }

        return new UpdateQuietHoursOutput($input->category, $input->digestMode, $hasQuiet);
    }
}
