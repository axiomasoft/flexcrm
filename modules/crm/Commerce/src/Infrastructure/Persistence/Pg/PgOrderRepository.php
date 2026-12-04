<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Infrastructure\Persistence\Pg;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Commerce\Domain\Contracts\OrderRepository;
use FlexCrm\Modules\Commerce\Domain\Entities\ClientSubscription;
use FlexCrm\Modules\Commerce\Domain\Entities\CommercialInvoice;
use FlexCrm\Modules\Commerce\Domain\Entities\CommercialOrder;
use FlexCrm\Modules\Commerce\Domain\ValueObjects\MoneyLineTotals;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;

/**
 * PostgreSQL 19 repository for `commerce.orders`, `commerce.invoices`, and `commerce.subscriptions`.
 */
final readonly class PgOrderRepository implements OrderRepository
{
    /** @var Closure(): ConnectionInterface */
    private Closure $connection;

    /**
     * @param  ConnectionInterface|(Closure(): ConnectionInterface)  $connection
     */
    public function __construct(ConnectionInterface|Closure $connection)
    {
        $this->connection = $connection instanceof Closure
            ? $connection
            : static fn (): ConnectionInterface => $connection;
    }

    public function findById(string $companyId, string $orderId): ?CommercialOrder
    {
        $row = ($this->connection)()->selectOne(
            'SELECT * FROM commerce.orders WHERE company_id = CAST(? AS uuid) AND id = CAST(? AS uuid)',
            [$companyId, $orderId],
            false,
        );

        return $row !== null ? $this->hydrateOrder((array) $row) : null;
    }

    public function findByDealId(string $companyId, string $dealId): ?CommercialOrder
    {
        $row = ($this->connection)()->selectOne(
            <<<'SQL'
            SELECT * FROM commerce.orders
            WHERE company_id = CAST(? AS uuid) AND deal_id = CAST(? AS uuid) AND status <> 'cancelled'
            ORDER BY created_at DESC, id DESC
            LIMIT 1
            SQL,
            [$companyId, $dealId],
            false,
        );

        return $row !== null ? $this->hydrateOrder((array) $row) : null;
    }

    public function findByQuoteId(string $companyId, string $quoteId): ?CommercialOrder
    {
        $row = ($this->connection)()->selectOne(
            'SELECT * FROM commerce.orders WHERE company_id = CAST(? AS uuid) AND quote_id = CAST(? AS uuid) LIMIT 1',
            [$companyId, $quoteId],
            false,
        );

        return $row !== null ? $this->hydrateOrder((array) $row) : null;
    }

    public function listByCompany(
        string $companyId,
        ?string $status = null,
        ?string $dealId = null,
        int $limit = 50,
        ?string $after = null,
    ): array {
        $clampedLimit = max(1, min(100, $limit));
        $rows = ($this->connection)()->select(
            <<<'SQL'
            SELECT * FROM commerce.orders
            WHERE company_id = CAST(? AS uuid)
              AND (?::text IS NULL OR status = ?)
              AND (?::uuid IS NULL OR deal_id = CAST(? AS uuid))
              AND (?::uuid IS NULL OR id > CAST(? AS uuid))
            ORDER BY id ASC
            LIMIT ?
            SQL,
            [$companyId, $status, $status, $dealId, $dealId, $after, $after, $clampedLimit],
            false,
        );

        $orders = [];
        foreach ($rows as $row) {
            $orders[] = $this->hydrateOrder((array) $row);
        }

        return $orders;
    }

    public function saveOrder(CommercialOrder $order): CommercialOrder
    {
        try {
            $row = ($this->connection)()->selectOne(
                <<<'SQL'
                INSERT INTO commerce.orders (
                    id, company_id, deal_id, quote_id, order_number, status, shipment_tax_date,
                    currency, total_net_minor, total_vat_minor, total_gross_minor, commerz_order_ref, version
                )
                VALUES (
                    CAST(? AS uuid), CAST(? AS uuid), CAST(? AS uuid), CAST(? AS uuid), ?, ?, CAST(? AS date),
                    ?, ?, ?, ?, ?, ?
                )
                ON CONFLICT (id) DO UPDATE SET
                    status = EXCLUDED.status,
                    commerz_order_ref = EXCLUDED.commerz_order_ref,
                    version = commerce.orders.version + 1
                RETURNING *
                SQL,
                [
                    $order->id,
                    $order->companyId,
                    $order->dealId,
                    $order->quoteId,
                    $order->orderNumber,
                    $order->status,
                    $order->shipmentTaxDate,
                    $order->currency,
                    $order->totals->netMinor,
                    $order->totals->vatMinor,
                    $order->totals->grossMinor,
                    $order->commerzOrderRef,
                    $order->version,
                ],
                false,
            );

            return $row !== null ? $this->hydrateOrder((array) $row) : $order;
        } catch (QueryException $e) {
            throw PgQuoteRepository::mapSqlException($e);
        }
    }

    public function findInvoiceById(string $companyId, string $invoiceId): ?CommercialInvoice
    {
        $row = ($this->connection)()->selectOne(
            'SELECT * FROM commerce.invoices WHERE company_id = CAST(? AS uuid) AND id = CAST(? AS uuid)',
            [$companyId, $invoiceId],
            false,
        );

        return $row !== null ? $this->hydrateInvoice((array) $row) : null;
    }

    public function findInvoiceByOrderId(string $companyId, string $orderId): ?CommercialInvoice
    {
        $row = ($this->connection)()->selectOne(
            'SELECT * FROM commerce.invoices WHERE company_id = CAST(? AS uuid) AND order_id = CAST(? AS uuid) LIMIT 1',
            [$companyId, $orderId],
            false,
        );

        return $row !== null ? $this->hydrateInvoice((array) $row) : null;
    }

    public function saveInvoice(CommercialInvoice $invoice): CommercialInvoice
    {
        try {
            $row = ($this->connection)()->selectOne(
                <<<'SQL'
                INSERT INTO commerce.invoices (
                    id, company_id, order_id, invoice_number, status, shipment_tax_date,
                    currency, total_net_minor, total_vat_minor, total_gross_minor, pdf_file_node_id, issued_at
                )
                VALUES (
                    CAST(? AS uuid), CAST(? AS uuid), CAST(? AS uuid), ?, ?, CAST(? AS date),
                    ?, ?, ?, ?, CAST(? AS uuid), CAST(? AS timestamptz)
                )
                ON CONFLICT (id) DO UPDATE SET
                    status = EXCLUDED.status,
                    pdf_file_node_id = COALESCE(EXCLUDED.pdf_file_node_id, commerce.invoices.pdf_file_node_id),
                    issued_at = COALESCE(EXCLUDED.issued_at, commerce.invoices.issued_at)
                RETURNING *
                SQL,
                [
                    $invoice->id,
                    $invoice->companyId,
                    $invoice->orderId,
                    $invoice->invoiceNumber,
                    $invoice->status,
                    $invoice->shipmentTaxDate,
                    $invoice->currency,
                    $invoice->totals->netMinor,
                    $invoice->totals->vatMinor,
                    $invoice->totals->grossMinor,
                    $invoice->pdfFileNodeId,
                    $invoice->issuedAt,
                ],
                false,
            );

            return $row !== null ? $this->hydrateInvoice((array) $row) : $invoice;
        } catch (QueryException $e) {
            throw PgQuoteRepository::mapSqlException($e);
        }
    }

    public function findSubscriptionById(string $companyId, string $subscriptionId): ?ClientSubscription
    {
        $row = ($this->connection)()->selectOne(
            'SELECT * FROM commerce.subscriptions WHERE company_id = CAST(? AS uuid) AND id = CAST(? AS uuid)',
            [$companyId, $subscriptionId],
            false,
        );

        return $row !== null ? $this->hydrateSubscription((array) $row) : null;
    }

    public function saveSubscriptionWithVersion(ClientSubscription $subscription, int $expectedVersion): ClientSubscription
    {
        try {
            $row = ($this->connection)()->selectOne(
                <<<'SQL'
                UPDATE commerce.subscriptions
                SET plan_code = ?,
                    status = ?,
                    billing_cycle = ?,
                    amount_minor = ?,
                    currency = ?,
                    next_billing_date = CAST(? AS date),
                    commerz_subscription_ref = ?,
                    version = version + 1,
                    updated_at = pg_catalog.clock_timestamp()
                WHERE company_id = CAST(? AS uuid)
                  AND id = CAST(? AS uuid)
                  AND version = ?
                RETURNING *
                SQL,
                [
                    $subscription->planCode,
                    $subscription->status,
                    $subscription->billingCycle,
                    $subscription->amountMinor,
                    $subscription->currency,
                    $subscription->nextBillingDate,
                    $subscription->commerzSubscriptionRef,
                    $subscription->companyId,
                    $subscription->id,
                    $expectedVersion,
                ],
                false,
            );

            if ($row === null) {
                throw new DomainProblem(
                    category: ProblemCategory::Conflict,
                    errorCode: 'commerce.version_conflict',
                    detail: sprintf('Subscription "%s" failed OCC check for expected version %d.', $subscription->id, $expectedVersion),
                );
            }

            return $this->hydrateSubscription((array) $row);
        } catch (QueryException $e) {
            throw PgQuoteRepository::mapSqlException($e);
        }
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function hydrateOrder(array $row): CommercialOrder
    {
        $currency = strtoupper((string) ($row['currency'] ?? 'RUB'));

        return new CommercialOrder(
            id: (string) $row['id'],
            companyId: (string) $row['company_id'],
            dealId: isset($row['deal_id']) ? (string) $row['deal_id'] : null,
            quoteId: isset($row['quote_id']) ? (string) $row['quote_id'] : null,
            orderNumber: (string) $row['order_number'],
            status: (string) $row['status'],
            shipmentTaxDate: (string) $row['shipment_tax_date'],
            currency: $currency,
            totals: new MoneyLineTotals(
                netMinor: (int) $row['total_net_minor'],
                vatMinor: (int) $row['total_vat_minor'],
                grossMinor: (int) $row['total_gross_minor'],
                currency: $currency,
            ),
            commerzOrderRef: isset($row['commerz_order_ref']) ? (string) $row['commerz_order_ref'] : null,
            version: (int) ($row['version'] ?? 1),
            createdAt: (string) ($row['created_at'] ?? ''),
        );
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function hydrateInvoice(array $row): CommercialInvoice
    {
        $currency = strtoupper((string) ($row['currency'] ?? 'RUB'));

        return new CommercialInvoice(
            id: (string) $row['id'],
            companyId: (string) $row['company_id'],
            orderId: (string) $row['order_id'],
            invoiceNumber: (string) $row['invoice_number'],
            status: (string) $row['status'],
            shipmentTaxDate: (string) $row['shipment_tax_date'],
            currency: $currency,
            totals: new MoneyLineTotals(
                netMinor: (int) $row['total_net_minor'],
                vatMinor: (int) $row['total_vat_minor'],
                grossMinor: (int) $row['total_gross_minor'],
                currency: $currency,
            ),
            pdfFileNodeId: isset($row['pdf_file_node_id']) ? (string) $row['pdf_file_node_id'] : null,
            issuedAt: isset($row['issued_at']) ? (string) $row['issued_at'] : null,
            createdAt: (string) ($row['created_at'] ?? ''),
        );
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function hydrateSubscription(array $row): ClientSubscription
    {
        return new ClientSubscription(
            id: (string) $row['id'],
            companyId: (string) $row['company_id'],
            customerRef: (string) $row['customer_ref'],
            planCode: (string) $row['plan_code'],
            status: (string) $row['status'],
            billingCycle: (string) $row['billing_cycle'],
            amountMinor: (int) $row['amount_minor'],
            currency: strtoupper((string) ($row['currency'] ?? 'RUB')),
            nextBillingDate: (string) $row['next_billing_date'],
            commerzSubscriptionRef: isset($row['commerz_subscription_ref']) ? (string) $row['commerz_subscription_ref'] : null,
            version: (int) ($row['version'] ?? 1),
        );
    }
}
