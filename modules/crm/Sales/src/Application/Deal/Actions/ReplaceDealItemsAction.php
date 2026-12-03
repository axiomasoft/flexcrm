<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Deal\Actions;

use Brick\Math\Exception\MathException;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Sales\Application\Deal\Ports\DealItemsRepository;
use FlexCrm\Modules\Sales\Application\Stage\Ports\SalesEventPublisher;
use FlexCrm\Modules\Sales\Application\Stage\Ports\SalesRecordRepository;
use FlexCrm\Modules\Sales\Application\Stage\Services\SalesCommandReplay;
use FlexCrm\Modules\Sales\Application\Stage\Services\StageTransitioner;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use FlexCrm\Modules\Sales\Domain\Money\DealTotalsCalculator;
use FlexCrm\Modules\Sales\Domain\Stage\SalesEntity;
use InvalidArgumentException;

final readonly class ReplaceDealItemsAction
{
    public function __construct(
        private AccessPipeline $access,
        private ScopedDatabasePort $database,
        private SalesRecordRepository $records,
        private DealItemsRepository $items,
        private DealTotalsCalculator $calculator,
        private SalesCommandReplay $replay,
        private SalesEventPublisher $events,
    ) {}

    /**
     * @param list<array<string, mixed>> $lines
     * @param array{key: string, hash: string}|null $command
     * @return array{id: string}
     */
    public function execute(string $id, int $version, array $lines, string $discountType, int $bps, int $fixed, ?array $command = null): array
    {
        $snapshot = $this->database->run(fn (): array => $this->records->find(SalesEntity::Deal, $id));
        $fields = ['items' => $lines, 'doc_discount_type' => $discountType, 'doc_discount_bps' => $bps, 'doc_discount_minor' => $fixed];
        $itemFields = ['name', 'quantity', 'unit_price_minor', 'currency', 'discount_type', 'discount_bps', 'discount_minor',
            'tax_mode', 'tax_rate_code', 'product_ref', 'sku', 'unit_code', 'sort_order'];
        foreach ($lines as $line) {
            if (!is_array($line) || array_diff(array_keys($line), $itemFields) !== []) {
                throw SalesProblems::invalidInput();
            }
        }
        $policy = [...array_keys($fields), ...array_map(static fn (string $field): string => 'items.'.$field, $itemFields)];
        $auth = $this->access->prepare('crm.deal.edit', $policy, input: $fields, resource: StageTransitioner::facts($snapshot));

        $write = function () use ($snapshot, $version, $lines, $discountType, $bps, $fixed): array {
            $deal = $this->records->find(SalesEntity::Deal, $snapshot['id'], lock: true);
            if (StageTransitioner::facts($snapshot) !== StageTransitioner::facts($deal)) {
                throw SalesProblems::fromCode('stale_version', 409, 'The CRM record changed. Refresh and retry.');
            }
            if ($deal['amount_mode'] === 'synced_quote') {
                throw SalesProblems::fromCode('deal_items_locked_by_synced_quote', 409, 'A synced quote drives these deal items.');
            }
            if ((int) $deal['version'] !== $version) {
                throw SalesProblems::fromCode('stale_version', 409, 'The CRM record changed. Refresh and retry.');
            }
            if ($deal['status'] !== 'open' || $deal['commerz_order_id'] !== null) {
                throw SalesProblems::fromCode('deal_financials_locked', 409, 'Closed or ordered deals have locked financials.');
            }
            try {
                $totals = $this->calculator->calculate($deal['currency'], $lines, $discountType, $bps, $fixed);
                $base = $this->calculator->convertCurrency($totals->amountMinor, $deal['currency'], $deal['base_currency'], (string) $deal['fx_rate']);
            } catch (InvalidArgumentException|MathException) {
                throw SalesProblems::invalidInput();
            }
            $this->items->replace($deal['id'], $totals, $discountType, $bps, $base, null);
            $this->events->publish('crm.deal.updated', 'deal', $deal['id'], (int) $deal['version'] + 1, ['amount_mode' => 'items']);

            return ['id' => $deal['id']];
        };

        return $this->access->execute($auth,
            fn (): array => $this->replay->execute($auth->companyId, 'crm.deal.replace_items', $command, $write));
    }
}
