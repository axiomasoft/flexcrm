<?php

declare(strict_types=1);

namespace FlexCrm\Modules\KnowledgeRag\Application;

use stdClass;

interface Snippets
{
    public function read(stdClass $candidate, bool $catalog = false): ?string;
}
