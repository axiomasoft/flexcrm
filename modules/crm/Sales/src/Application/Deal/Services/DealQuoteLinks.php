<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Deal\Services;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Access\Contracts\FieldPolicyEnforcer;
use FlexCrm\Modules\Sales\Application\Stage\Ports\SalesRecordRepository;
use FlexCrm\Modules\Sales\Application\Stage\Services\SalesCommandReplay;
use FlexCrm\Modules\Sales\Application\Stage\Services\StageTransitioner;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use FlexCrm\Modules\Sales\Contracts\QuoteSnapshotStore;
use FlexCrm\Modules\Sales\Contracts\QuoteSync;
use FlexCrm\Modules\Sales\Domain\Stage\SalesEntity;
use Illuminate\Database\Connection;

final readonly class DealQuoteLinks
{
    private const array FIELDS = ['id', 'quote_id'];

    public function __construct(
        private ScopedDatabasePort $database,
        private AccessPipeline $access,
        private FieldPolicyEnforcer $fields,
        private SalesRecordRepository $deals,
        private SalesCommandReplay $replay,
        private QuoteSnapshotStore $snapshots,
        private QuoteSync $sync,
    ) {}

    public function read(string $dealId, ?string $id, ?string $after): array
    {
        $facts = $this->facts($dealId);
        $grant = $this->access->prepare('crm.deal.edit', self::FIELDS, resource: $facts);
        $rows = $this->access->execute($grant, function (Connection $db) use ($grant, $dealId, $facts, $id, $after): array {
            $this->assertDeal($dealId, $facts);
            $query = $db->table('crm.crm_deal_quotes')->useWritePdo()->where(['company_id' => $grant->companyId, 'deal_id' => $dealId]);
            if ($id !== null) {
                $row = $query->where('id', $id)->first(['id', 'commerz_quote_id as quote_id']) ?? throw self::missing();

                return [(array) $row];
            }

            return $query->when($after !== null, static fn ($query) => $query->where('id', '>', $after))
                ->orderBy('id')->limit(100)->get(['id', 'commerz_quote_id as quote_id'])->map(static fn ($row) => (array) $row)->all();
        });
        $projected = array_map(fn (array $row): array => $this->fields->projectRead($grant->fields, $row), $rows);

        return $id === null ? $projected : $projected[0];
    }

    /** @param array{key: string, hash: string} $command */
    public function write(string $dealId, ?string $id, ?string $quoteId, array $command, bool $sync = false): array
    {
        $facts = $this->facts($dealId);
        $grant = $this->access->prepare('crm.deal.edit', self::FIELDS,
            input: $quoteId === null ? [] : ['quote_id' => $quoteId], resource: $facts);
        $quoteGrant = $quoteId === null ? null : $this->access->prepare('commerce.quote.view', [], resource: $facts);
        $receipt = $this->access->execute($grant, function (Connection $db) use ($grant, $dealId, $facts, $id, $quoteId, $command, $quoteGrant, $sync): array {
            if ($quoteGrant !== null) {
                $this->access->execute($quoteGrant, static fn () => null);
            }

            return $this->replay->execute($grant->companyId, 'deal:quote:'.$grant->actorId.':'.$grant->activeRoleId, $command,
                function () use ($db, $grant, $dealId, $facts, $id, $quoteId, $sync): array {
                    $this->assertDeal($dealId, $facts, true);
                    $links = $db->table('crm.crm_deal_quotes')->useWritePdo()->where(['company_id' => $grant->companyId, 'deal_id' => $dealId]);
                    $target = $id === null ? null : (clone $links)->where('id', $id);
                    if ($target !== null) {
                        $existing = $target->lock('FOR UPDATE NOWAIT')->first() ?? throw self::missing();
                        if ($existing->is_synced) {
                            throw SalesProblems::fromCode('deal_items_locked_by_synced_quote', 409, 'A synced quote drives this deal.');
                        }
                    }
                    if ($quoteId === null) {
                        $target?->delete();

                        return [];
                    }
                    $quote = $this->snapshots->find($dealId, $quoteId) ?? throw self::missing();
                    if ($sync) {
                        $this->sync->attachSyncedQuoteItems($dealId, $quote);

                        return ['id' => $links->where('commerz_quote_id', $quoteId)->where('is_synced', true)->value('id'), 'quote_id' => $quoteId];
                    }
                    $values = [
                        'commerz_quote_id' => $quote->id, 'quote_kind' => $quote->kind, 'quote_status' => $quote->status,
                        'quote_number' => $quote->number, 'quote_version' => $quote->version, 'currency' => $quote->currency,
                        'total_minor' => $quote->totalMinor, 'valid_until' => $quote->validUntil,
                    ];
                    if ($target === null) {
                        $id = $db->table('crm.crm_deal_quotes')->insertGetId($values + ['company_id' => $grant->companyId, 'deal_id' => $dealId]);
                    } else {
                        $target->update($values);
                    }

                    return ['id' => $id, 'quote_id' => $quoteId];
                });
        });

        return $this->fields->projectRead($grant->fields, $receipt);
    }

    public function sync(string $dealId, string $quoteId, array $command): array
    {
        return $this->write($dealId, null, $quoteId, $command, sync: true);
    }

    private function facts(string $deal): array
    {
        return $this->database->run(fn (): array => StageTransitioner::facts($this->deals->find(SalesEntity::Deal, $deal)));
    }

    private function assertDeal(string $deal, array $facts, bool $lock = false): void
    {
        if (StageTransitioner::facts($this->deals->find(SalesEntity::Deal, $deal, lock: $lock)) !== $facts) {
            throw SalesProblems::fromCode('authorization_changed', 409, 'The deal changed during authorization.', true);
        }
    }

    private static function missing(): DomainProblem
    {
        return SalesProblems::fromCode('resource_not_found', 404, 'The deal quote is unavailable.');
    }
}
