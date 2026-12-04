<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Infrastructure\Persistence\Pg;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Commerce\Domain\Contracts\QuoteRepository;
use FlexCrm\Modules\Commerce\Domain\Entities\CommercialQuote;
use FlexCrm\Modules\Commerce\Domain\Entities\QuoteLineItem;
use FlexCrm\Modules\Commerce\Domain\Problems\CommerceProblems;
use FlexCrm\Modules\Commerce\Domain\ValueObjects\MoneyLineTotals;
use FlexCrm\Modules\Commerce\Domain\ValueObjects\RationalVatRate;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;

/**
 * PostgreSQL 19 repository for `commerce.quotes` and `commerce.quote_line_items`
 * enforcing OCC (`version`) and rational VAT constraints (`vat_rate_den > 0`, `net + vat = gross`).
 */
final readonly class PgQuoteRepository implements QuoteRepository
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

    public function findById(string $companyId, string $quoteId): ?CommercialQuote
    {
        $db = ($this->connection)();
        $row = $db->selectOne(
            'SELECT * FROM commerce.quotes WHERE company_id = CAST(? AS uuid) AND id = CAST(? AS uuid)',
            [$companyId, $quoteId],
            false,
        );

        if ($row === null) {
            return null;
        }

        return $this->hydrateQuote($db, (array) $row);
    }

    public function findForUpdate(string $companyId, string $quoteId): ?CommercialQuote
    {
        $db = ($this->connection)();
        $row = $db->selectOne(
            'SELECT * FROM commerce.quotes WHERE company_id = CAST(? AS uuid) AND id = CAST(? AS uuid) FOR NO KEY UPDATE',
            [$companyId, $quoteId],
            false,
        );

        if ($row === null) {
            return null;
        }

        return $this->hydrateQuote($db, (array) $row);
    }

    public function findPrimaryForDeal(string $companyId, string $dealId): ?CommercialQuote
    {
        $db = ($this->connection)();
        $row = $db->selectOne(
            <<<'SQL'
            SELECT * FROM commerce.quotes
            WHERE company_id = CAST(? AS uuid) AND deal_id = CAST(? AS uuid) AND status <> 'cancelled'
            ORDER BY created_at DESC, id DESC
            LIMIT 1
            SQL,
            [$companyId, $dealId],
            false,
        );

        if ($row === null) {
            return null;
        }

        return $this->hydrateQuote($db, (array) $row);
    }

    public function save(CommercialQuote $quote): CommercialQuote
    {
        $db = ($this->connection)();

        try {
            $row = $db->selectOne(
                <<<'SQL'
                INSERT INTO commerce.quotes (
                    id, company_id, deal_id, quote_number, status, shipment_tax_date, currency,
                    total_net_minor, total_vat_minor, total_gross_minor, commerz_quote_ref, version
                )
                VALUES (
                    CAST(? AS uuid), CAST(? AS uuid), CAST(? AS uuid), ?, ?, CAST(? AS date), ?,
                    ?, ?, ?, ?, ?
                )
                ON CONFLICT (id) DO UPDATE SET
                    status = EXCLUDED.status,
                    shipment_tax_date = EXCLUDED.shipment_tax_date,
                    currency = EXCLUDED.currency,
                    total_net_minor = EXCLUDED.total_net_minor,
                    total_vat_minor = EXCLUDED.total_vat_minor,
                    total_gross_minor = EXCLUDED.total_gross_minor,
                    commerz_quote_ref = EXCLUDED.commerz_quote_ref,
                    version = commerce.quotes.version + 1,
                    updated_at = pg_catalog.clock_timestamp()
                RETURNING *
                SQL,
                [
                    $quote->id,
                    $quote->companyId,
                    $quote->dealId,
                    $quote->quoteNumber,
                    $quote->status,
                    $quote->shipmentTaxDate,
                    $quote->currency,
                    $quote->totals->netMinor,
                    $quote->totals->vatMinor,
                    $quote->totals->grossMinor,
                    $quote->commerzQuoteRef,
                    $quote->version,
                ],
                false,
            );

            $this->replaceLines($db, $quote);

            return $row !== null ? $this->hydrateQuote($db, (array) $row, $quote->lines) : $quote;
        } catch (QueryException $e) {
            throw self::mapSqlException($e);
        }
    }

    public function saveWithVersion(CommercialQuote $quote, int $expectedVersion): CommercialQuote
    {
        $db = ($this->connection)();

        try {
            $row = $db->selectOne(
                <<<'SQL'
                UPDATE commerce.quotes
                SET status = ?,
                    shipment_tax_date = CAST(? AS date),
                    currency = ?,
                    total_net_minor = ?,
                    total_vat_minor = ?,
                    total_gross_minor = ?,
                    commerz_quote_ref = ?,
                    version = version + 1,
                    updated_at = pg_catalog.clock_timestamp()
                WHERE company_id = CAST(? AS uuid)
                  AND id = CAST(? AS uuid)
                  AND version = ?
                RETURNING *
                SQL,
                [
                    $quote->status,
                    $quote->shipmentTaxDate,
                    $quote->currency,
                    $quote->totals->netMinor,
                    $quote->totals->vatMinor,
                    $quote->totals->grossMinor,
                    $quote->commerzQuoteRef,
                    $quote->companyId,
                    $quote->id,
                    $expectedVersion,
                ],
                false,
            );

            if ($row === null) {
                throw new DomainProblem(
                    category: ProblemCategory::Conflict,
                    errorCode: 'commerce.version_conflict',
                    detail: sprintf('Quote "%s" failed OCC check for expected version %d.', $quote->id, $expectedVersion),
                );
            }

            $this->replaceLines($db, $quote);

            return $this->hydrateQuote($db, (array) $row, $quote->lines);
        } catch (QueryException $e) {
            throw self::mapSqlException($e);
        }
    }

    private function replaceLines(ConnectionInterface $db, CommercialQuote $quote): void
    {
        $db->delete(
            'DELETE FROM commerce.quote_line_items WHERE company_id = CAST(? AS uuid) AND quote_id = CAST(? AS uuid)',
            [$quote->companyId, $quote->id],
        );

        foreach ($quote->lines as $line) {
            $db->insert(
                <<<'SQL'
                INSERT INTO commerce.quote_line_items (
                    id, company_id, quote_id, line_no, product_ref, title, sku,
                    qty_fixed6, unit_minor, line_discount_minor,
                    vat_rate_num, vat_rate_den, net_minor, vat_minor, gross_minor
                )
                VALUES (
                    CAST(? AS uuid), CAST(? AS uuid), CAST(? AS uuid), ?, ?, ?, ?,
                    CAST(? AS numeric(18,6)), ?, ?,
                    ?, ?, ?, ?, ?
                )
                SQL,
                [
                    $line->id,
                    $quote->companyId,
                    $quote->id,
                    $line->lineNo,
                    $line->productRef,
                    $line->title,
                    $line->sku,
                    $line->qtyFixed6,
                    $line->unitMinor,
                    $line->lineDiscountMinor,
                    $line->vatRate->numerator,
                    $line->vatRate->denominator,
                    $line->totals->netMinor,
                    $line->totals->vatMinor,
                    $line->totals->grossMinor,
                ],
            );
        }
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<QuoteLineItem>|null  $overrideLines
     */
    private function hydrateQuote(ConnectionInterface $db, array $row, ?array $overrideLines = null): CommercialQuote
    {
        $currency = strtoupper((string) ($row['currency'] ?? 'RUB'));
        $totals = new MoneyLineTotals(
            netMinor: (int) $row['total_net_minor'],
            vatMinor: (int) $row['total_vat_minor'],
            grossMinor: (int) $row['total_gross_minor'],
            currency: $currency,
        );

        if ($overrideLines === null) {
            $lineRows = $db->select(
                'SELECT * FROM commerce.quote_line_items WHERE company_id = CAST(? AS uuid) AND quote_id = CAST(? AS uuid) ORDER BY line_no ASC',
                [(string) $row['company_id'], (string) $row['id']],
                false,
            );
            $lines = [];
            foreach ($lineRows as $lineObj) {
                $lineArr = (array) $lineObj;
                $vatRate = RationalVatRate::fromRational(
                    numerator: (int) $lineArr['vat_rate_num'],
                    denominator: (int) $lineArr['vat_rate_den'],
                );
                $lines[] = new QuoteLineItem(
                    id: (string) $lineArr['id'],
                    companyId: (string) $lineArr['company_id'],
                    quoteId: (string) $lineArr['quote_id'],
                    lineNo: (int) $lineArr['line_no'],
                    productRef: (string) $lineArr['product_ref'],
                    title: (string) $lineArr['title'],
                    sku: isset($lineArr['sku']) ? (string) $lineArr['sku'] : null,
                    qtyFixed6: (string) $lineArr['qty_fixed6'],
                    unitMinor: (int) $lineArr['unit_minor'],
                    vatRate: $vatRate,
                    totals: new MoneyLineTotals(
                        netMinor: (int) $lineArr['net_minor'],
                        vatMinor: (int) $lineArr['vat_minor'],
                        grossMinor: (int) $lineArr['gross_minor'],
                        currency: $currency,
                    ),
                    lineDiscountMinor: (int) ($lineArr['line_discount_minor'] ?? 0),
                );
            }
        } else {
            $lines = $overrideLines;
        }

        return new CommercialQuote(
            id: (string) $row['id'],
            companyId: (string) $row['company_id'],
            dealId: isset($row['deal_id']) ? (string) $row['deal_id'] : null,
            quoteNumber: (string) $row['quote_number'],
            status: (string) $row['status'],
            shipmentTaxDate: (string) $row['shipment_tax_date'],
            currency: $currency,
            totals: $totals,
            lines: $lines,
            commerzQuoteRef: isset($row['commerz_quote_ref']) ? (string) $row['commerz_quote_ref'] : null,
            version: (int) ($row['version'] ?? 1),
            createdAt: (string) ($row['created_at'] ?? ''),
            updatedAt: (string) ($row['updated_at'] ?? ''),
        );
    }

    public static function mapSqlException(QueryException $error): DomainProblem
    {
        $sqlState = $error->errorInfo[0] ?? null;

        return match ($sqlState) {
            '42501' => CommerceProblems::denied('Row-level security or role permission denied.'),
            '23503' => CommerceProblems::missing('Referenced commerce entity does not exist.'),
            '23514' => new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'commerce.invalid_tax_math',
                detail: 'PostgreSQL CHECK constraint rejected invalid VAT or monetary totals.',
                previous: $error,
            ),
            '23505', '23P01' => CommerceProblems::conflict('Duplicate or conflicting commerce record.'),
            default => CommerceProblems::persistenceFailure('Commerce persistence failure.'),
        };
    }
}
