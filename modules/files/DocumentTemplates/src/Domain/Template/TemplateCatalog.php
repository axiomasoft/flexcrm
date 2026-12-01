<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Domain\Template;

use FlexChassis\Kernel\Scope\ScopeContext;

interface TemplateCatalog
{
    /** @return list<array<string,mixed>> */
    public function list(ScopeContext $scope, ?string $after): array;

    /** @return array<string,mixed> */
    public function find(ScopeContext $scope, string $id): array;

    /** @return array<string,mixed> */
    public function save(ScopeContext $scope, ?string $id, TemplateDefinition $input, string $sha256): array;

    public function deactivate(ScopeContext $scope, string $id): void;
}
