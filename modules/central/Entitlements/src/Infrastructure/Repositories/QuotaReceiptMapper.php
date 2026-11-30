<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Infrastructure\Repositories;

use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Entitlements\Application\Quotas\QuotaCommandResult;
use Tariffler\Core\Data\CommandReceipt;
use Tariffler\Core\Enums\CommandResultCode;

final class QuotaReceiptMapper
{
    public static function toResult(CommandReceipt $receipt, string $holderField, string $holder): QuotaCommandResult
    {
        if ($receipt->resultCode === CommandResultCode::Succeeded && $receipt->resultRef !== null) {
            return new QuotaCommandResult(
                [$holderField => $holder, 'allocation_ref' => $receipt->resultRef],
                replayed: $receipt->replayed,
            );
        }

        throw match ($receipt->resultCode) {
            CommandResultCode::Busy => new WireError('command_in_progress', 409, 'The quota command is in progress.', true, 1),
            CommandResultCode::IdempotencyConflict => new WireError('idempotency_payload_mismatch', 409, 'The quota command key is already in use.'),
            default => match ($receipt->resultBody['reason'] ?? null) {
                'seat_capacity_exhausted', 'capacity_exhausted' => new WireError('quota_exceeded', 402, 'The occupancy limit is full.'),
                'seat_unavailable', 'capacity_allocation_unavailable' => new WireError('allocation_not_found', 404, 'The allocation is unavailable.'),
                'capacity_already_allocated' => new WireError('capacity_already_allocated', 409, 'The resource already holds capacity.'),
                'authority_unavailable', 'authority_denied' => new WireError('entitlement_unverifiable', 403, 'Quota authority is unavailable.'),
                default => new WireError('control_plane_unavailable', 503, 'The quota command could not be confirmed.', true),
            },
        };
    }
}
