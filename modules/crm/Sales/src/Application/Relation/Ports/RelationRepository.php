<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Relation\Ports;

use FlexCrm\Modules\Sales\Domain\Relation\RelationEndpoint;

interface RelationRepository
{
    /** @return array<string, mixed> */
    public function endpoint(RelationEndpoint $endpoint, bool $lock = false): array;

    /** @param array<string, mixed> $metadata */
    public function attach(string $code, RelationEndpoint $source, RelationEndpoint $target, array $metadata, ?string $replaceId = null): string;
}
