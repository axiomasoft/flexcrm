<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Application\Actions;

use FlexCrm\Sdk\Attributes\FromRoute;

/**
 * `entities.relations.unlink` request (actor and company come from the signed OperationContext).
 */
final readonly class UnlinkEntitiesInput
{
    public function __construct(
        #[FromRoute]
        public string $relationId,
    ) {}

    /**
     * @return array{operation: string, relation_id: string}
     */
    #[\NoDiscard]
    public function canonicalRequest(): array
    {
        return ['operation' => 'entities.relations.unlink', 'relation_id' => $this->relationId];
    }
}
