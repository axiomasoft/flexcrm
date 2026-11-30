<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Ports;

use FlexCrm\Modules\Messenger\Domain\VaulterUploadSession;

interface ContentAddressedStorage
{
    /** Return false for a conditional write whose object already exists. */
    public function put(VaulterUploadSession $session, string $objectKey, string $path, int $size): bool;
}
