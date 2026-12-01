<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Contracts;

interface SafeExprEvaluatorPort
{
    /** @param array<string,string>|null $variables Trusted variable types, when available. */
    public function evaluate(array $expression, array $context, ?array $variables = null): bool;
}
