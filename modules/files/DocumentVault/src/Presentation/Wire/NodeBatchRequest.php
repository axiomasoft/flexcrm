<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Presentation\Wire;

use FlexChassis\Wire\WireError;
use Illuminate\Support\Str;
use stdClass;
use Vaulter\Drive\Enums\Access\Ability;

final readonly class NodeBatchRequest
{
    /** @param list<string> $nodes */
    private function __construct(public array $nodes, public ?Ability $ability) {}

    public static function fromPayload(stdClass $payload, bool $evaluateAccess): self
    {
        $ids = $payload->node_ids ?? null;
        $maximum = $evaluateAccess ? 200 : 500;
        if (!is_array($ids) || !array_is_list($ids) || count($ids) > $maximum
            || count(get_object_vars($payload)) !== ($evaluateAccess ? 2 : 1)) {
            throw self::invalid();
        }
        foreach ($ids as $id) {
            if (!is_string($id) || strtolower($id) !== $id || !Str::isUuid($id)) {
                throw self::invalid();
            }
        }
        if (count(array_unique($ids)) !== count($ids)) {
            throw self::invalid();
        }

        $ability = $evaluateAccess ? match ($payload->ability ?? null) {
            'view' => Ability::View,
            'download' => Ability::Download,
            'edit' => Ability::Edit,
            default => throw self::invalid(),
        } : null;

        return new self($ids, $ability);
    }

    private static function invalid(): WireError
    {
        return new WireError('invalid_node_batch', 422, 'Invalid node batch.');
    }
}
