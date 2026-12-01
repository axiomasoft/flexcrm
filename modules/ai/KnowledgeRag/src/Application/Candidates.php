<?php

declare(strict_types=1);

namespace FlexCrm\Modules\KnowledgeRag\Application;

use FlexCrm\Modules\McpHub\Contracts\McpCallContext;
use stdClass;

interface Candidates
{
    /** @return list<stdClass> */
    public function search(McpCallContext $context, string $query, int $limit, ?string $folder = null): array;

    /** @param list<string> $ids @return list<stdClass> */
    public function current(McpCallContext $context, array $ids): array;

    public function invalidate(McpCallContext $context, string $sourceId, int $epoch): void;
}
