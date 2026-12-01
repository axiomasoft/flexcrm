<?php

declare(strict_types=1);

namespace FlexCrm\Modules\KnowledgeRag\Infrastructure\Ingestion;

use FlexChassis\Outbox\Consumer\FencedConsumer;
use Illuminate\Database\DatabaseManager;
use RuntimeException;

final readonly class ConsumeRagEvents
{
    public const string JOB = 'ai.rag.consume_events';

    public function __construct(private DatabaseManager $connections, private RagEventConsumer $handler) {}

    /** @param array<string, bool|int|string|null> $payload */
    public function __invoke(array $payload): array
    {
        $worker = $payload['worker_id'] ?? null;
        if (!is_string($worker) || !preg_match('/\A[A-Za-z0-9._:-]{1,96}\z/', $worker)) {
            throw new RuntimeException('A stable RAG worker identifier is required.');
        }
        $db = $this->connections->connection('pgsql');
        $result = (new FencedConsumer())->consumeBatch($db, $this->handler, $worker, limit: 20,
            deadlineNs: hrtime(true) + 5_000_000_000);

        return ['claimed' => $result->claimedCount, 'acked' => $result->ackedCount];
    }
}
