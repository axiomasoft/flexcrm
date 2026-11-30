<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Contracts;

use DateTimeImmutable;
use DateTimeZone;

final readonly class ProvisionedAccountReceipt
{
    public function __construct(
        private object $saga,
        private bool $replayed = false,
    ) {}

    public function completed(): bool
    {
        return $this->saga->state === 'COMPLETED';
    }

    public function toArray(bool $status = false): array
    {
        $row = $this->saga;
        $receipt = [
            'saga_id' => $row->id, 'operation_id' => $row->operation_id, 'signup_key' => $row->signup_key,
            'state' => $row->state, 'status_url' => '/internal/v1/provisioning/sagas/'.$row->id,
            'replayed' => $this->replayed,
        ];
        if ($this->completed()) {
            // The receipt is captured at activation. Route moves and policy changes leave it intact.
            $receipt += json_decode($row->payload_json, true, flags: JSON_THROW_ON_ERROR)['receipt'];
        }
        if ($status) {
            $receipt += [
                'attempt_count' => (int) $row->attempt_count, 'last_error_code' => $row->last_error_code,
                'capacity_released' => (bool) ($row->capacity_released ?? false),
                'lease_expires_at' => self::utcTimestamp($row->lease_expires_at),
            ];
        }

        return $receipt;
    }

    public static function utcTimestamp(?string $timestamp): ?string
    {
        return $timestamp === null ? null : (new DateTimeImmutable($timestamp))
            ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
    }
}
