<?php

declare(strict_types=1);

namespace FlexCrm\Modules\TenantCommerce\Presentation\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class CommerceResource extends JsonResource
{
    public const array FIELDS = [
        'id', 'kind', 'store_id', 'channel_id', 'handle', 'name', 'description', 'status', 'code', 'currency', 'priority',
        'variants', 'variants.id', 'variants.sku', 'variants.status', 'number', 'revision', 'quote_request_id',
        'staged_quote_id', 'converted_order_ref', 'valid_until', 'total_minor', 'state', 'payment_state', 'fulfillment_state',
        'paid_at', 'placed_at', 'version', 'created_at', 'updated_at', 'next_billing_at', 'expires_at',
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
