<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Wakeup\Actions;

use DateTimeImmutable;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Tasks\Contracts\WakeupScheduler;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupSchedule;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupTypeRegistry;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;
use stdClass;

final readonly class ScheduleWakeupAction
{
    public function __construct(private WakeupScheduler $wakeups) {}

    public function execute(ConnectionInterface $db, string $companyId, stdClass $body): stdClass
    {
        if (($body->wakeup_type ?? null) !== WakeupTypeRegistry::AckReminder->value || !is_string($body->dedupe_key ?? null)) {
            throw self::invalid();
        }
        try {
            if (($body->action ?? 'schedule') === 'cancel') {
                if (array_diff(array_keys(get_object_vars($body)), ['action', 'wakeup_type', 'dedupe_key']) !== []) {
                    throw self::invalid();
                }

                return (object) ['wakeup_id' => $this->wakeups->cancel($db, $companyId, WakeupTypeRegistry::AckReminder, $body->dedupe_key)];
            }

            if ((property_exists($body, 'action') && $body->action !== 'schedule')
                || !is_string($body->entity_type ?? null) || !is_string($body->entity_id ?? null)
                || !is_string($body->due_at ?? null) || !($body->payload_json ?? null) instanceof stdClass
                || array_diff(array_keys(get_object_vars($body)), ['action', 'wakeup_type', 'dedupe_key', 'entity_type',
                    'entity_id', 'due_at', 'payload_json']) !== []) {
                throw self::invalid();
            }

            $wakeup = new WakeupSchedule(
                WakeupTypeRegistry::AckReminder, $body->dedupe_key, $body->entity_type, $body->entity_id,
                $this->parseDueAt($body->due_at), $body->payload_json,
            );

            return (object) ['wakeup_id' => $this->wakeups->schedule($db, $companyId, $wakeup)];
        } catch (InvalidArgumentException) {
            throw self::invalid();
        }
    }

    private function parseDueAt(string $value): DateTimeImmutable
    {
        if (!preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}(?:\.[0-9]{1,6})?(?:Z|[+-](?:0[0-9]|1[0-9]|2[0-3]):[0-5][0-9])\z/', $value)
            || str_starts_with($value, '0000-')) {
            throw self::invalid();
        }
        $date = new DateTimeImmutable($value);
        if (DateTimeImmutable::getLastErrors() !== false) {
            throw self::invalid();
        }

        return $date;
    }

    private static function invalid(): WireError
    {
        return new WireError('invalid_wakeup', 422, 'Invalid wakeup schedule or cancellation.');
    }
}
