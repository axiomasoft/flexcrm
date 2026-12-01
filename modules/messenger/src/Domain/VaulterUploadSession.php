<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Domain;

final readonly class VaulterUploadSession
{
    public function __construct(
        public VaulterPointer $pointer,
        #[\SensitiveParameter] public string $uploadUrl,
        public ?string $priorCleanDefinitions,
    ) {}
}
