<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Application\Queries;

use FlexCrm\Modules\DocumentTemplates\Domain\Problems\DocumentTemplatesProblems;
use FlexCrm\Sdk\Attributes\FromRoute;

final readonly class ReadSigningArtifactInput
{
    public function __construct(#[FromRoute] public string $artifact)
    {
        if (preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $artifact) !== 1) {
            throw DocumentTemplatesProblems::fromCode('invalid_artifact_id', 422);
        }
    }
}
