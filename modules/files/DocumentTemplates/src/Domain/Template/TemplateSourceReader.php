<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Domain\Template;

use Flex\Kernel\Scope\ScopeContext;

interface TemplateSourceReader
{
    public function read(ScopeContext $scope, string $node, string $revision): string;
}
