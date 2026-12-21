<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Application\Actions;

use FlexCrm\Modules\DocumentTemplates\Domain\Problems\DocumentTemplatesProblems;
use FlexCrm\Sdk\Attributes\FromRoute;

final readonly class DownloadSigningArtifactInput
{
    public function __construct(
        #[FromRoute] public string $artifact,
        public string $revisionRef,
        public string $envelopeRef,
    ) {
        if (preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $artifact) !== 1
            || preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $revisionRef) !== 1
            || preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $envelopeRef) !== 1) {
            throw DocumentTemplatesProblems::fromCode('invalid_download_grant_request', 422);
        }
    }
}
