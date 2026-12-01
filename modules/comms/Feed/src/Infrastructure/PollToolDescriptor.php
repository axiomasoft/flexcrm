<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure;

use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Jcs\JcsDigest;

final class PollToolDescriptor
{
    public static function build(string $name, string $description, bool $readOnly, array $permissions,
        array $input, array $required, array $output): array
    {
        $descriptor = [
            'schema_version' => 1,
            'name' => $name,
            'wire_name' => str_replace('.', '_', $name),
            'module' => 'soc',
            'owner_cell' => 'comms',
            'description' => $description,
            'pinned' => false,
            'deferred' => true,
            'cache_scope' => 'none',
            'read_only' => $readOnly,
            'destructive' => false,
            'idempotent' => $readOnly,
            'requires_confirmation' => !$readOnly,
            'tariff_slot' => 'base:plan',
            'required_permissions' => $permissions,
            'input_schema' => self::object($input, $required),
            'output_schema' => self::object($output, array_keys($output)),
        ];
        $canonical = (new JcsCanonicalizer())->canonicalize(json_encode($descriptor, JSON_THROW_ON_ERROR), true);

        return $descriptor + ['contract_hash' => JcsDigest::ofCanonical($canonical)->value];
    }

    private static function object(array $fields, array $required): array
    {
        return ['type' => 'object', 'additionalProperties' => false, 'properties' => $fields, 'required' => $required];
    }
}
