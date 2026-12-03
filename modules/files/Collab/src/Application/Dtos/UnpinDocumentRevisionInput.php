<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Application\Dtos;

final readonly class UnpinDocumentRevisionInput
{
    public function __construct(
        public string $id,
        public string $revision,
    ) {}
}
