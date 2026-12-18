<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Application\Actions;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Notifications\Application\Ports\Notifications;
use FlexCrm\Modules\Notifications\Domain\NotificationInput;
use FlexCrm\Modules\Notifications\Application\Services\NotificationDeliveryPolicy;
use DateTimeZone;
use InvalidArgumentException;

final readonly class UpdateNotificationPreferenceAction
{
    public function __construct(private Notifications $notifications, private ?NotificationDeliveryPolicy $policy = null) {}

    public function handle(ScopeContext $scope, mixed $category, mixed $digest, mixed $quiet): void
    {
        $category = self::publicCategory($category);
        if (!in_array($digest, NotificationInput::MODES, true)
            || (NotificationInput::mandatory($category) && ($digest !== 'instant' || $quiet !== null))) {
            throw new InvalidArgumentException('Mandatory notifications require instant delivery.');
        }
        self::validateQuiet($quiet);
        $this->notifications->savePreference($scope, $category, $digest, $quiet);
    }

    public static function publicCategory(mixed $value): string
    {
        $category = NotificationInput::category($value);
        if (str_starts_with($category, 'sub_')) {
            throw new InvalidArgumentException('Internal subscription category is unavailable.');
        }

        return $category;
    }

    public static function validateQuiet(mixed $quiet): void
    {
        if ($quiet !== null && (!is_array($quiet) || count($quiet) !== 3
            || !in_array($quiet['timezone'] ?? null, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)
            || !self::minute($quiet['start_minute'] ?? null) || !self::minute($quiet['end_minute'] ?? null))) {
            throw new InvalidArgumentException('Quiet hours require an IANA timezone and start and end minutes.');
        }
    }

    public function validateChanges(mixed $changes): array
    {
        if (!is_array($changes) || !array_is_list($changes) || $changes === [] || count($changes) > 100) {
            throw new InvalidArgumentException('A nonempty notification matrix is required.');
        }
        $seen = [];
        $quietByCategory = [];
        foreach ($changes as $change) {
            if (!is_array($change) || array_diff(array_keys($change), ['category', 'channel', 'mode', 'quiet_hours_json'])) {
                throw new InvalidArgumentException('Invalid notification matrix change.');
            }
            $category = self::publicCategory($change['category'] ?? null);
            $channel = $change['channel'] ?? null;
            $mode = $change['mode'] ?? null;
            $quiet = $change['quiet_hours_json'] ?? null;
            if (!is_string($channel) || !($this->policy ?? new NotificationDeliveryPolicy())->available($channel)
                || !in_array($mode, NotificationInput::MODES, true)
                || isset($seen[$category][$channel])
                || (NotificationInput::mandatory($category) && ($mode !== 'instant' || $quiet !== null))) {
                throw new InvalidArgumentException('Channel unavailable or invalid delivery mode.');
            }
            self::validateQuiet($quiet);
            if (array_key_exists('quiet_hours_json', $change)) {
                if (array_key_exists($category, $quietByCategory) && $quietByCategory[$category] !== $quiet) {
                    throw new InvalidArgumentException('A category must have one quiet period.');
                }
                $quietByCategory[$category] = $quiet;
            }
            $seen[$category][$channel] = true;
        }

        return $changes;
    }

    public function matrix(ScopeContext $scope, mixed $changes, string $expectedVersion, string $key, string $hash): array
    {
        return $this->notifications->saveMatrix($scope, $this->validateChanges($changes), $expectedVersion, $key, $hash);
    }

    private static function minute(mixed $value): bool
    {
        return is_int($value) && $value >= 0 && $value < 1440;
    }
}
