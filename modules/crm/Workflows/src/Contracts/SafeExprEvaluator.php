<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Contracts;

interface SafeExprEvaluator
{
    /** @param array<string,string>|null $variables Trusted variable types, when available. */
    public function evaluate(array $expression, array $context, ?array $variables = null): bool;
}
