<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Consumers;

use Flex\Outbox\Consumer\FencedConsumer;
use Flex\Outbox\Consumer\ConsumeBatchResult;
use Illuminate\Database\Connection;
use LogicException;

final readonly class ConsumeFilesAclBatch
{
    public function __construct(private FencedConsumer $consumer, private FilesAclConsumer $handler) {}

    public function execute(Connection $db, string $workerId, int $limit = 50, ?int $deadlineNs = null): ConsumeBatchResult
    {
        if ($db->getConfig('username') !== 'office_files_worker') {
            throw new LogicException('ACL deliveries require the Files worker PostgreSQL login.');
        }

        return $this->consumer->consumeBatch($db, $this->handler, $workerId, $limit, deadlineNs: $deadlineNs);
    }
}
