<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Application\Dtos;

use FlexCrm\Modules\Collab\Domain\Exchange\DocxJob;

final class CollabResourceFormatter
{
    /** @return array<string, mixed> */
    public static function docxJob(DocxJob $job): array
    {
        return [
            'id' => $job->id,
            'kind' => $job->kind,
            'state' => $job->state,
            'source_generation' => $job->generation,
            'source_position' => $job->position,
            'error_code' => $job->error,
        ];
    }
}
