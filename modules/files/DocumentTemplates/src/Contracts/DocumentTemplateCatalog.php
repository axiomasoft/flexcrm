<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Contracts;

use FlexChassis\Kernel\Scope\ScopeContext;

interface DocumentTemplateCatalog
{
    public function render(ScopeContext $scope, RenderRequestDto $request): RenderReceiptDto;

    public function status(ScopeContext $scope, string $job): RenderReceiptDto;
}
