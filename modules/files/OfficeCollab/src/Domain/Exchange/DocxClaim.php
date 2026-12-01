<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Domain\Exchange;

final readonly class DocxClaim
{
    public function __construct(
        public string $job,
        public string $token,
        public string $source,
        public string $drive,
        public string $kind,
    ) {}
}
