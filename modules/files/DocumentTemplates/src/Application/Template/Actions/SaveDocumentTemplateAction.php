<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Application\Template\Actions;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\DocumentTemplates\Domain\Render\DocumentRenderer;
use FlexCrm\Modules\DocumentTemplates\Domain\Template\TemplateCatalog;
use FlexCrm\Modules\DocumentTemplates\Domain\Template\TemplateDefinition;
use FlexCrm\Modules\DocumentTemplates\Domain\Template\TemplateSourceReader;

final readonly class SaveDocumentTemplateAction
{
    public function __construct(
        private TemplateSourceReader $sources,
        private DocumentRenderer $renderer,
        private TemplateCatalog $templates,
    ) {}

    /** @return array<string,mixed> */
    public function execute(ScopeContext $scope, ?string $id, TemplateDefinition $input): array
    {
        $source = $this->sources->read($scope, $input->node, $input->revision);
        $this->renderer->validate($input->engine, $input->code, $source);

        return $this->templates->save($scope, $id, $input, hash('sha256', $source));
    }
}
