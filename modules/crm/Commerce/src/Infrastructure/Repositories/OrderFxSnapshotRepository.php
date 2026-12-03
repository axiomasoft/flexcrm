<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Infrastructure\Repositories;

use FlexCrm\Modules\Commerce\Infrastructure\CommercePersistenceErrorMapper;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\Commerce\Contracts\FxSnapshotStore;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Commerce\Domain\Problems\CommerceProblems;

final readonly class OrderFxSnapshotRepository implements FxSnapshotStore
{
    private const string TABLE = 'commerce.tcom_order_fx_snapshots';

    public function __construct(private ScopedDatabasePort $database) {}

    public function finalize(array $store, array $order, string $quoteId, array $terms): void
    {
        $row = [
            'order_id' => $order['id'],
            'quote_id' => $quoteId,
            'company_id' => $store['company_id'],
            'org_path' => $store['org_path'],
            'finalized_at' => $order['placed_at'],
        ] + $terms;
        // Decimal strings preserve the complete bigint range in the JSON digest.
        $digestable = array_map(static fn (int|string $value): string => (string) $value, $row);
        $canonical = (new JcsCanonicalizer())->canonicalize(json_encode($digestable, JSON_THROW_ON_ERROR), zeroFloat: true);
        $row['snapshot_sha256'] = hash('sha256', $canonical);
        $inserted = $this->database->connection()->table(self::TABLE)->insertOrIgnore($row);
        if ($inserted === 0 && ($this->find($store, $order['id'])['snapshot_sha256'] ?? null) !== $row['snapshot_sha256']) {
            throw CommerceProblems::conflict();
        }
    }

    public function find(array $store, string $orderId): ?array
    {
        $row = $this->database->connection()->table(self::TABLE)->useWritePdo()
            ->where(['company_id' => $store['company_id'], 'order_id' => $orderId])->first();

        return $row === null ? null : (array) $row;
    }
}
