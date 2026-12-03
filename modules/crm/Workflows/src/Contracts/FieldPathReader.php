<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Contracts;

interface FieldPathReader
{
    /** @return list<string> */
    public function inputPaths(array $data): array;
}
