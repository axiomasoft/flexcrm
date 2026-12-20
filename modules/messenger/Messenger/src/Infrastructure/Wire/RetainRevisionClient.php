<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Wire;

use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use Illuminate\Support\Str;

class RetainRevisionClient extends ResolveFilesPointerClient
{
    public function retain(MessengerAccess $access, string $operation, array $binding): string
    {
        $receipt = $this->call($access, $operation, true, [
            'purpose' => 'message_attachment', 'operationId' => $operation,
            'nodeId' => $binding['node_id'], 'revisionId' => $binding['revision_id'],
        ]);
        if (($receipt['nodeId'] ?? null) !== $binding['node_id'] || ($receipt['revisionId'] ?? null) !== $binding['revision_id']
            || ($receipt['operationId'] ?? null) !== $operation || ($receipt['retention'] ?? null) !== 'keep_forever'
            || !Str::isUuid($receipt['receiptRef'] ?? '', 7)) {
            throw self::denied();
        }

        return $receipt['receiptRef'];
    }
}
