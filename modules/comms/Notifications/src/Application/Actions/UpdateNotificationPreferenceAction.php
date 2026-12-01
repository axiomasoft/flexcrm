<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Application\Actions;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Notifications\Application\Ports\Notifications;
use FlexCrm\Modules\Notifications\Domain\NotificationInput;
use DateTimeZone;
use InvalidArgumentException;

final readonly class UpdateNotificationPreferenceAction
{
    public function __construct(private Notifications $notifications) {}

    public function handle(ScopeContext $scope, mixed $category, mixed $digest, mixed $quiet): void
    {
        $category = NotificationInput::category($category);
        if (!in_array($digest, NotificationInput::MODES, true)
            || (NotificationInput::mandatory($category) && ($digest !== 'instant' || $quiet !== null))) {
            throw new InvalidArgumentException('Mandatory notifications require instant delivery.');
        }
        if ($quiet !== null && (!is_array($quiet) || count($quiet) !== 3
            || !in_array($quiet['timezone'] ?? null, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)
            || !self::minute($quiet['start_minute'] ?? null) || !self::minute($quiet['end_minute'] ?? null))) {
            throw new InvalidArgumentException('Quiet hours require an IANA timezone and start and end minutes.');
        }
        $this->notifications->savePreference($scope, $category, $digest, $quiet);
    }

    private static function minute(mixed $value): bool
    {
        return is_int($value) && $value >= 0 && $value < 1440;
    }
}
