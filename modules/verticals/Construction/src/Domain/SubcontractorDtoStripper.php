<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Domain;

final class SubcontractorDtoStripper
{
    public static function object(array $object): array
    {
        return self::scalars($object, ['id', 'code', 'name', 'object_kind', 'status']);
    }

    public static function workOrder(array $order): array
    {
        return self::scalars($order, [
            'id', 'object_id', 'title', 'status', 'assignee_kind',
            'chatom_channel_id', 'vaulter_photo_folder_id',
        ]);
    }

    public static function mirrorWorkOrder(array $order): array
    {
        return self::scalars($order, ['id', 'title', 'subcontract_amount_minor']);
    }

    public static function scalars(array $data, array $fields): array
    {
        return array_filter(array_intersect_key($data, array_fill_keys($fields, true)),
            static fn (mixed $value): bool => is_string($value) || is_int($value) || is_bool($value) || $value === null);
    }
}
