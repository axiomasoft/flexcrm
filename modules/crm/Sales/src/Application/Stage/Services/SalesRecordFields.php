<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Stage\Services;

use FlexCrm\Modules\Sales\Domain\Stage\SalesEntity;

final class SalesRecordFields
{
    /** @return list<string> */
    public static function editable(SalesEntity $entity): array
    {
        return match ($entity) {
            SalesEntity::Request => ['subject', 'description', 'requester_name', 'requester_company_name', 'estimated_amount_minor'],
            SalesEntity::Lead => ['title', 'estimated_amount_minor'],
            SalesEntity::Deal => ['title', 'amount_minor', 'win_probability', 'forecast_category'],
        };
    }

    /** @return list<string> */
    public static function readable(SalesEntity $entity): array
    {
        return ['id', 'company_id', 'pipeline_id', 'stage_id', 'status', 'owner_id', 'owner_department_id', 'currency',
            'version', 'created_at', 'updated_at', ...match ($entity) {
                SalesEntity::Request => ['subject', 'description', 'intake_channel', 'external_ref', 'requester_name',
                    'requester_company_name', 'estimated_amount_minor', 'converted_deal_id', 'converted_lead_id'],
                SalesEntity::Lead => ['title', 'estimated_amount_minor', 'converted_deal_id'],
                SalesEntity::Deal => ['title', 'amount_mode', 'amount_minor', 'amount_base_minor', 'base_currency', 'fx_rate',
                    'fx_snapshot_locked', 'win_probability', 'forecast_category', 'probability_is_manual', 'forecast_is_manual',
                    'commerz_order_id', 'pending_gate_stage_id', 'primary_quote_id', 'closed_at', 'lost_reason_id'],
            }];
    }

    /** @param array<string, mixed> $record @return array<string, mixed> */
    public static function project(SalesEntity $entity, array $record): array
    {
        $record = array_intersect_key($record, array_flip(self::readable($entity)));
        foreach (['amount_minor', 'amount_base_minor', 'estimated_amount_minor'] as $field) {
            if (isset($record[$field])) {
                $record[$field] = (string) $record[$field];
            }
        }

        return $record;
    }
}
