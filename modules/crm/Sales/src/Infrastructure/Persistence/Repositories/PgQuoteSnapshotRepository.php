<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use FlexCrm\Modules\Sales\Contracts\QuoteSnapshotStore;
use FlexCrm\Modules\Sales\Domain\Deal\SyncedQuote;
use Illuminate\Database\Query\Builder;
use LogicException;

final readonly class PgQuoteSnapshotRepository implements QuoteSnapshotStore
{
    public function __construct(private ScopedDatabasePort $database) {}

    public function publish(string $dealId, SyncedQuote $quote): void
    {
        $key = $this->key($dealId, $quote->id) + ['quote_version' => $quote->version];
        $document = json_encode(get_object_vars($quote), JSON_THROW_ON_ERROR);
        $db = $this->database->connection();
        if ($this->table()->insertOrIgnore($key + ['snapshot' => $document]) === 0
            && $db->scalar('SELECT snapshot = CAST(? AS jsonb) FROM crm.crm_quote_snapshots
                WHERE company_id = ? AND deal_id = ? AND quote_id = ? AND quote_version = ?',
                [$document, ...array_values($key)], false) !== true) {
            throw SalesProblems::fromCode('quote_version_conflict', 409, 'The quote revision was published with different data.');
        }
    }

    public function find(string $dealId, string $quoteId): ?SyncedQuote
    {
        $snapshot = $this->table()->where($this->key($dealId, $quoteId))->orderByDesc('quote_version')->value('snapshot');

        return $snapshot === null ? null : new SyncedQuote(...json_decode($snapshot, true, flags: JSON_THROW_ON_ERROR));
    }

    private function table(): Builder
    {
        return $this->database->connection()->table('crm.crm_quote_snapshots')->useWritePdo();
    }

    private function key(string $dealId, string $quoteId): array
    {
        return [
            'company_id' => $this->database->scope()->scopeId ?? throw new LogicException('A quote snapshot requires a company scope.'),
            'deal_id' => $dealId, 'quote_id' => $quoteId,
        ];
    }
}
