<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Ports;

use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use FlexCrm\Modules\Messenger\Domain\AttachmentUpload;
use FlexCrm\Modules\Messenger\Domain\VaulterUploadSession;

interface UploadSessions
{
    /** @param array{size: int, sha256: string, mime: string} $file */
    public function create(MessengerAccess $access, AttachmentUpload $upload, array $file): VaulterUploadSession;
}
