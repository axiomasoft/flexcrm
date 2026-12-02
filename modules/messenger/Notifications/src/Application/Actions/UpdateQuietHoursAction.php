<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Application\Actions;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Notifications\Application\Dto\{UpdateQuietHoursInput, UpdateQuietHoursOutput};
use FlexCrm\Modules\Notifications\Application\Ports\Notifications;
use FlexCrm\Modules\Notifications\Application\Support\NotificationsOperationScope;
use FlexCrm\Sdk\Attributes\{ExposeMcp, ExposeRest, ExposeWire, HitlPolicy, HttpMethod, IdempotencyPolicy, Operation, RequiresEntitlement, RequiresPermission};
use FlexCrm\Sdk\Operations\OperationContext;
use InvalidArgumentException;

#[Operation(
    id: 'notifications.preferences.update_quiet_hours',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    summary: 'Update digest mode and quiet hours preferences for non-mandatory categories.',
)]
#[ExposeRest(method: HttpMethod::PATCH, path: '/api/v1/notifications/preferences/quiet-hours')]
#[ExposeWire(path: '/internal/v1/notifications/preferences/update-quiet-hours', allowedCallers: ['messenger', 'ai'])]
#[ExposeMcp(name: 'notifications_preferences_update_quiet_hours', description: 'Configure digest schedule and quiet hours for notification categories.')]
#[RequiresPermission('notifications.preferences.manage')]
#[RequiresEntitlement(featureKey: 'notifications.core.enabled', appSlot: 'plan:base')]
final readonly class UpdateQuietHoursAction
{
    private const array MANDATORY_CATEGORIES = ['requires_ack', 'security', 'role_revoke', 'hitl', 'webhook_subscription_paused'];

    public function __construct(
        private ?Notifications $notifications = null,
        private ?UpdateNotificationPreferenceAction $updater = null,
    ) {}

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
        if ($hasQuiet && ($input->startMinute === null || $input->endMinute === null)) {
            throw new DomainProblem(ProblemCategory::Validation, 'notifications.invalid_quiet_hours', 'Both startMinute and endMinute are required when configuring quiet hours.');
        }
        if ($this->notifications === null) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'notifications.store_unavailable', 'Notifications store is unavailable.');
        }

        $scope = NotificationsOperationScope::fromContext($ctx);
        $quiet = $hasQuiet ? [
            'timezone' => $input->timezone,
            'start_minute' => (int) $input->startMinute,
            'end_minute' => (int) $input->endMinute,
        ] : null;

        try {
            if ($this->updater !== null) {
                $this->updater->handle($scope, $input->category, $input->digestMode, $quiet);
            } else {
                $this->notifications->savePreference($scope, $input->category, $input->digestMode, $quiet);
            }
        } catch (InvalidArgumentException $e) {
            throw new DomainProblem(ProblemCategory::Validation, 'notifications.invalid_quiet_hours', $e->getMessage());
        }

        return new UpdateQuietHoursOutput($input->category, $input->digestMode, $hasQuiet);
    }
}
