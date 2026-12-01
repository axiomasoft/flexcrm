<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeAiBridge\Infrastructure;

use FlexCrm\Modules\DocumentVault\Infrastructure\AiBridge\OfficeExecutionScope;
use Illuminate\Http\Request;
use Vaulter\Ai\Core\Contracts\CallContextResolver;
use Vaulter\Ai\Core\Data\CallContext;

final readonly class ScopedCallContextResolver implements CallContextResolver
{
    public function __construct(private OfficeExecutionScope $scope) {}

    public function resolve(Request $request): CallContext
    {
        return $this->scope->current()->context;
    }
}
