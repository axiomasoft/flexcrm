<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Domain\Render;

use FlexCrm\Modules\DocumentTemplates\Contracts\LegalHoldPolicyDto;
use FlexCrm\Modules\DocumentTemplates\Domain\Template\TemplateVersion;

final readonly class RenderClaim
{
    public function __construct(
        public string $id,
        public string $lease,
        public TemplateVersion $template,
        public string $drive,
        public string $folder,
        public string $format,
        public string $snapshot,
        public ?LegalHoldPolicyDto $hold,
    ) {}
}
