<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Domain\Render;

use FlexCrm\Modules\DocumentTemplates\Domain\Template\TemplateEngine;

interface DocumentRenderer
{
    public function validate(TemplateEngine $engine, string $code, string $source): void;

    public function render(RenderClaim $claim, string $source): RenderedArtifact;
}
