<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Domain\Render;

use RuntimeException;

final class RenderProblem extends RuntimeException
{
    public function __construct(public readonly string $problem, public readonly int $status = 422)
    {
        parent::__construct($problem);
    }
}
