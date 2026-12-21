<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Presentation\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class CommerceResource extends JsonResource
{
    public const array FIELDS = [
        'id', 'kind', 'store_id', 'channel_id', 'handle', 'name', 'description', 'status', 'code', 'currency', 'priority',
        'category_path', 'unit', 'variants', 'variants.id', 'variants.sku', 'variants.status', 'variants.unit',
        'deal_id', 'deal_version', 'revision_token', 'number', 'revision', 'quote_request_id',
        'staged_quote_id', 'converted_order_ref', 'valid_until', 'total_minor', 'state', 'payment_state', 'fulfillment_state',
        'paid_at', 'placed_at', 'version', 'source_location_id', 'target_location_id', 'source_ref', 'occurred_at', 'dispatch_state', 'receive_state', 'operation_id', 'dispatch_operation_id', 'receive_operation_id', 'posted_at', 'reversal_reason', 'lines', 'created_at', 'updated_at', 'next_billing_at', 'expires_at',
    ];

    public static function project(array $record): array
    {
        $fields = array_intersect_key($record, array_fill_keys(self::FIELDS, true));
        if (is_array($fields['name'] ?? null)) {
            $fields['name'] = reset($fields['name']);
        }
        if (is_array($fields['description'] ?? null)) {
            $fields['description'] = reset($fields['description']);
        }
        if (isset($fields['total_minor'])) {
            $fields['total_minor'] = (string) $fields['total_minor'];
        }

        return $fields;
    }

    public function toArray(Request $request): array
    {
        return $this->resource;
    }
}
