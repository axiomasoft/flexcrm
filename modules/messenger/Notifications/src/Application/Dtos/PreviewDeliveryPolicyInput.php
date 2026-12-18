<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Application\Dtos;

use DateTimeImmutable;
use DateTimeZone;
use FlexCrm\Modules\Notifications\Application\Actions\UpdateNotificationPreferenceAction;
use FlexCrm\Modules\Notifications\Application\Services\NotificationDeliveryPolicy;
use FlexCrm\Modules\Notifications\Domain\NotificationInput;
use InvalidArgumentException;

final readonly class PreviewDeliveryPolicyInput
{
    public string $category;
    public DateTimeImmutable $time;

    public function __construct(
        public string $channel,
        string $category,
        public string $tzid,
        string $at,
        public ?array $objectRef = null,
        public ?array $preset = null,
    ) {
        $this->category = UpdateNotificationPreferenceAction::publicCategory($category);
        if (!in_array($channel, NotificationDeliveryPolicy::CHANNELS, true) || !in_array($tzid, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)
            || preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})\z/', $at) !== 1) {
            throw new InvalidArgumentException('Invalid delivery preview.');
        }
        $parsed = date_parse($at);
        if ($parsed['warning_count'] || $parsed['error_count']) {
            throw new InvalidArgumentException('Invalid preview time.');
        }
        $this->time = (new DateTimeImmutable($at))->setTimezone(new DateTimeZone($tzid));
        if ($objectRef !== null) {
            if (!is_string($objectRef['kind'] ?? null) || !in_array($objectRef['kind'], ['task', 'deal', 'company', 'document', 'vertical_record'], true)) {
                throw new InvalidArgumentException('Invalid notification reference.');
            }
            NotificationInput::uuid($objectRef['id'] ?? null);
        }
    }
}
