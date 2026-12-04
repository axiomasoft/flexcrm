<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Presentation\Mcp;

use InvalidArgumentException;
use stdClass;

final class CrmToolPermissions
{
    /** @return non-empty-list<string> */
    public static function forArguments(stdClass $descriptor, stdClass $arguments): array
    {
        $permission = $descriptor->required_capability ?? ($descriptor->required_permissions[0] ?? '');
        $name = $descriptor->name;
        $counterparties = ['company', 'contact'];

        return match ($name) {
            'sales_search_entities', 'sales_get_entity_summary', 'sales_get_timeline', 'sales_append_timeline_note' => [
                'sales.'.self::choose($arguments->entity_type ?? null, [...$counterparties, 'request', 'lead', 'deal'])
                    .($name === 'sales_append_timeline_note' ? '.edit' : '.view'),
            ],
            'sales_check_duplicates' => ['sales.'.self::choose($arguments->entity_type ?? null, $counterparties).'.view'],
            'sales_create_activity', 'sales_log_activity' => self::activityTargets($arguments->targets ?? null),
            'sales_convert_request', 'sales_convert_lead' => [$permission, 'sales.deal.create'],
            'sales_attach_quote_items', 'sales_create_quote_from_deal' => [$permission, 'commerce.quote.view'],
            'commerce_create_quote_from_deal' => ['sales.deal.edit', 'commerce.quote.view'],
            'sales_merge_entities' => self::mergePermissions($arguments->entity_type ?? null),
            'smart_process_search_records', 'sp_search_records', 'smart_process_create_record', 'sp_create_record', 'smart_process_move_record_stage', 'sp_move_stage' => [
                'smart_process.'.self::slug($arguments->slug ?? null).'.'.match ($name) {
                    'smart_process_search_records', 'sp_search_records' => 'view',
                    'smart_process_create_record', 'sp_create_record' => 'create',
                    'smart_process_move_record_stage', 'sp_move_stage' => 'move_stage',
                },
            ],
            default => [$permission],
        };
    }

    /** @return non-empty-list<string> */
    private static function activityTargets(mixed $targets): array
    {
        if (!is_array($targets) || !array_is_list($targets) || $targets === [] || count($targets) > 50) {
            throw new InvalidArgumentException('A bounded list of CRM targets is required.');
        }

        $keys = [];
        foreach ($targets as $target) {
            $type = self::choose($target instanceof stdClass ? $target->entity_type ?? null : null,
                ['company', 'contact', 'request', 'lead', 'deal']);
            $keys['sales.'.$type.'.edit'] = true;
        }

        return array_keys($keys);
    }

    /** @return array{string, string} */
    private static function mergePermissions(mixed $type): array
    {
        $prefix = 'sales.'.self::choose($type, ['company', 'contact']);

        return [$prefix.'.edit', $prefix.'.delete'];
    }

    /** @param list<string> $types */
    private static function choose(mixed $value, array $types): string
    {
        if (!is_string($value) || !in_array($value, $types, true)) {
            throw new InvalidArgumentException('The CRM entity type is invalid.');
        }

        return $value;
    }

    private static function slug(mixed $value): string
    {
        if (!is_string($value) || $value === 'entity' || preg_match('/\A[a-z][a-z0-9_]{0,62}\z/', $value) !== 1) {
            throw new InvalidArgumentException('The Smart Process entity slug is invalid.');
        }

        return $value;
    }
}
