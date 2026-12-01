<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Domain\Render;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\DocumentTemplates\Contracts\RenderReceiptDto;

interface RenderJobStore
{
    public function status(ScopeContext $scope, string $job): RenderReceiptDto;

    public function claim(ScopeContext $scope, string $job): ?RenderClaim;

    public function fail(ScopeContext $scope, RenderClaim $claim, string $problem): void;
}
