<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Domain;

use InvalidArgumentException;
use stdClass;

final readonly class NotificationInput
{
    private const array MANDATORY = ['requires_ack', 'security', 'role_revoke', 'hitl', 'webhook_subscription_paused'];
    public const array MODES = ['instant', 'hourly', 'daily', 'off'];

    public function __construct(
        public string $source,
        public string $recipient,
        public string $category,
        public string $urgency,
        public ?string $coalescingKey,
        public string $payloadJson,
    ) {}

    public static function from(array $item): self
    {
        $source = self::uuid($item['source_event_id'] ?? null);
        $recipient = self::uuid($item['recipient_id'] ?? null);
        $category = self::category($item['category'] ?? null);
        $urgency = $item['urgency'] ?? 'direct_action';
        $immediate = $item['is_mandatory_immediate'] ?? false;
        $key = $item['coalescing_key'] ?? null;
        $payload = $item['payload'] ?? new stdClass();
        if (!in_array($urgency, ['mandatory_immediate', 'direct_action', 'ambient_digest'], true)
            || !is_bool($immediate) || ($key !== null && (!is_string($key) || strlen($key) > 160 || trim($key) === ''))
            || !$payload instanceof stdClass) {
            throw new InvalidArgumentException('Malformed notification.');
        }
        $json = json_encode($payload, JSON_THROW_ON_ERROR);
        // Keep room for jsonb's whitespace and rendered escaping.
        if (strlen($json) > 4000) {
            throw new InvalidArgumentException('Notification payload is too large.');
        }
        if ($immediate || self::mandatory($category) || $urgency === 'mandatory_immediate') {
            $urgency = 'mandatory_immediate';
            $key = null;
        }

        return new self($source, $recipient, $category, $urgency, $key, $json);
    }

    public static function mandatory(string $category): bool
    {
        return in_array($category, self::MANDATORY, true);
    }

    public static function uuid(mixed $value): string
    {
        if (!is_string($value) || preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $value) !== 1) {
            throw new InvalidArgumentException('Expected a UUID.');
        }

        return $value;
    }

    public static function category(mixed $value): string
    {
        if (!is_string($value) || preg_match('/\A[a-z][a-z0-9_.-]{0,62}\z/', $value) !== 1) {
            throw new InvalidArgumentException('Invalid notification category.');
        }

        return $value;
    }
}
