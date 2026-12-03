<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Domain\Render;

use FlexCrm\Modules\DocumentTemplates\Domain\Problems\DocumentTemplatesProblems;

final readonly class RenderedArtifact
{
    public const int MAX_BYTES = 16_777_216;

    public function __construct(public string $bytes, public string $extension, public string $mime)
    {
        if ($bytes === '' || strlen($bytes) > self::MAX_BYTES) {
            throw DocumentTemplatesProblems::fromCode('render_output_size_exceeded');
        }
    }
}
