<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Contracts;

use stdClass;

interface McpToolContributor
{
    /** @return iterable<stdClass> */
    public function descriptors(): iterable;
}
