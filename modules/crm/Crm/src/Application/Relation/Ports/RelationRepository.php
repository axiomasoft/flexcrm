<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Crm\Application\Relation\Ports;

use FlexCrm\Modules\Crm\Domain\Relation\RelationEndpoint;

interface RelationRepository
{
    /** @return array<string, mixed> */
    public function endpoint(RelationEndpoint $endpoint, bool $lock = false): array;

    /** @param array<string, mixed> $metadata */
    public function attach(string $code, RelationEndpoint $source, RelationEndpoint $target, array $metadata, ?string $replaceId = null): string;
}
