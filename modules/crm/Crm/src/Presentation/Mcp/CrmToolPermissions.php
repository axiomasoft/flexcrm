<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Crm\Presentation\Mcp;

use InvalidArgumentException;
use stdClass;

final class CrmToolPermissions
{
    /** @return non-empty-list<string> */
    public static function forArguments(stdClass $descriptor, stdClass $arguments): array
    {
        $permission = $descriptor->required_capability;
        $name = $descriptor->name;
        $counterparties = ['company', 'contact'];

        return match ($name) {
            'crm.search_entities', 'crm.get_entity_summary', 'crm.get_timeline', 'crm.append_timeline_note' => [
                'crm.'.self::choose($arguments->entity_type ?? null, [...$counterparties, 'request', 'lead', 'deal'])
                    .($name === 'crm.append_timeline_note' ? '.edit' : '.view'),
            ],
            'crm.check_duplicates' => ['crm.'.self::choose($arguments->entity_type ?? null, $counterparties).'.view'],
            'crm.create_activity' => self::activityTargets($arguments->targets ?? null),
            'crm.convert_request', 'crm.convert_lead' => [$permission, 'crm.deal.create'],
            'crm.attach_quote_items' => [$permission, 'commerce.quote.view'],
            'crm.merge_entities' => self::mergePermissions($arguments->entity_type ?? null),
            'sp.search_records', 'sp.create_record', 'sp.move_record_stage' => [
                'sp.'.self::slug($arguments->slug ?? null).'.'.match ($name) {
                    'sp.search_records' => 'view',
                    'sp.create_record' => 'create',
                    'sp.move_record_stage' => 'move_stage',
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
            $keys['crm.'.$type.'.edit'] = true;
        }

        return array_keys($keys);
    }

    /** @return array{string, string} */
    private static function mergePermissions(mixed $type): array
    {
        $prefix = 'crm.'.self::choose($type, ['company', 'contact']);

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
