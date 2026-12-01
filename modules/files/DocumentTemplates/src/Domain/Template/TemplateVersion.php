<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Domain\Template;

final readonly class TemplateVersion
{
    public function __construct(
        public string $id,
        public string $template,
        public string $code,
        public TemplateEngine $engine,
        public string $node,
        public string $revision,
        public string $sha256,
    ) {}
}
