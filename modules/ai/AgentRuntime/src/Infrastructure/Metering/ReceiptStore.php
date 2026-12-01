<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Infrastructure\Metering;

use ControLLM\Receipts\ReceiptStore as ControLlmReceiptStore;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use Illuminate\Database\DatabaseManager;
use LogicException;

final readonly class ReceiptStore implements ReceiptStorage
{
    public function __construct(private DatabaseManager $connections, private TenantMeteringDatabase $database) {}

    /** @param array<string, mixed> $receipt */
    public function persist(string $effectKey, array $receipt): string
    {
        $this->assertOutsideTransaction();
        $json = (new JcsCanonicalizer())->canonicalize(json_encode($receipt, JSON_THROW_ON_ERROR), true);
        $store = new ControLlmReceiptStore((string) config('proxyma.policy.project_defaults.metering_receipt_directory'),
            $this->database->connection());
        return $store->store($effectKey, $json)['sha256'];
    }

    public function assertOutsideTransaction(): void
    {
        foreach ($this->connections->getConnections() as $connection) {
            if ($connection->transactionLevel() !== 0 || $connection->getRawPdo() instanceof \PDO
                && $connection->getRawPdo()->inTransaction()) {
                throw new LogicException('LLM provider operations and receipt storage require Tx0.');
            }
        }
    }
}
