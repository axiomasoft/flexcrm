<?php

declare(strict_types=1);

namespace FlexCrm\Modules\KnowledgeRag\Application;

use FlexCrm\Modules\McpHub\Contracts\McpCallContext;
use stdClass;

interface BatchAcl
{
    /**
     * @param list<stdClass> $candidates
     * @return array<string, bool> Chunk decisions. Absent entries have no authoritative decision.
     */
    public function decide(McpCallContext $context, array $candidates): array;
}
