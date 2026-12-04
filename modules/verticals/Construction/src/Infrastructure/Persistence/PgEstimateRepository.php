<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Infrastructure\Persistence;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexCrm\Sdk\Events\Finance\VatRateCode;
use FlexCrm\Verticals\Construction\Domain\Contracts\EstimateRepository;
use FlexCrm\Verticals\Construction\Domain\Entities\Estimate;
use FlexCrm\Verticals\Construction\Domain\Entities\EstimateItem;
use FlexCrm\Verticals\Construction\Domain\ValueObjects\EstimateMethodology;
use Illuminate\Database\ConnectionInterface;

final readonly class PgEstimateRepository implements EstimateRepository
{
    public function __construct(
        private ConnectionInterface $db,
        private JcsCanonicalizer $canonicalizer = new JcsCanonicalizer(),
    ) {}

    public function findById(string $accountId, string $companyId, string $estimateId, bool $forUpdate = false): ?Estimate
    {
        $sql = <<<'SQL'
            SELECT id, account_id, company_id, site_id, estimate_number, revision_no,
                   title, methodology, price_level_quarter, status,
                   validation_421pr_status, validation_report_json, validated_at, source_file_id,
                   total_direct_cost_minor, total_overhead_minor, total_estimated_profit_minor,
                   total_net_minor, vat_rate_code, total_vat_minor, total_gross_minor,
                   internal_margin_minor, currency, created_by, approved_by, approved_at,
                   created_at, updated_at
              FROM vert_construction.cns_estimates
             WHERE account_id = ? AND company_id = ? AND id = ?
            SQL;

        if ($forUpdate) {
            $sql .= ' FOR UPDATE';
        }

        $row = $this->db->selectOne($sql, [$accountId, $companyId, $estimateId]);

        return $row !== null ? $this->hydrateEstimate((array) $row) : null;
    }

    public function listBySite(string $accountId, string $companyId, string $siteId): array
    {
        $rows = $this->db->select(<<<'SQL'
            SELECT id, account_id, company_id, site_id, estimate_number, revision_no,
                   title, methodology, price_level_quarter, status,
                   validation_421pr_status, validation_report_json, validated_at, source_file_id,
                   total_direct_cost_minor, total_overhead_minor, total_estimated_profit_minor,
                   total_net_minor, vat_rate_code, total_vat_minor, total_gross_minor,
                   internal_margin_minor, currency, created_by, approved_by, approved_at,
                   created_at, updated_at
              FROM vert_construction.cns_estimates
             WHERE account_id = ? AND company_id = ? AND site_id = ?
             ORDER BY estimate_number ASC, revision_no DESC
            SQL, [$accountId, $companyId, $siteId]);

        $out = [];
        foreach ($rows as $row) {
            $out[] = $this->hydrateEstimate((array) $row);
        }

        return $out;
    }

    public function listItems(string $accountId, string $companyId, string $estimateId, bool $forUpdate = false): array
    {
        $sql = <<<'SQL'
            SELECT id, account_id, company_id, estimate_id, section_code, line_no,
                   normative_code, item_kind, name, okei_unit_code, unit_label,
                   quantity::text AS quantity, unit_price_net_minor, overhead_bps, profit_bps,
                   line_net_minor, internal_unit_cost_minor,
                   closed_quantity_cumul::text AS closed_quantity_cumul
              FROM vert_construction.cns_estimate_items
             WHERE account_id = ? AND company_id = ? AND estimate_id = ?
             ORDER BY line_no ASC
            SQL;

        if ($forUpdate) {
            $sql .= ' FOR UPDATE';
        }

        $rows = $this->db->select($sql, [$accountId, $companyId, $estimateId]);
        $out = [];
        foreach ($rows as $row) {
            $out[] = $this->hydrateItem((array) $row);
        }

        return $out;
    }

    public function lockItemsForUpdate(string $accountId, string $companyId, array $itemIds): array
    {
        if ($itemIds === []) {
            return [];
        }

        $uniqueIds = array_values(array_unique($itemIds));
        sort($uniqueIds, SORT_STRING);
        $placeholders = implode(', ', array_fill(0, count($uniqueIds), '?'));

        $sql = sprintf(<<<'SQL'
            SELECT id, account_id, company_id, estimate_id, section_code, line_no,
                   normative_code, item_kind, name, okei_unit_code, unit_label,
                   quantity::text AS quantity, unit_price_net_minor, overhead_bps, profit_bps,
                   line_net_minor, internal_unit_cost_minor,
                   closed_quantity_cumul::text AS closed_quantity_cumul
              FROM vert_construction.cns_estimate_items
             WHERE account_id = ? AND company_id = ? AND id IN (%s)
             ORDER BY id ASC
               FOR UPDATE
            SQL, $placeholders);

        $rows = $this->db->select($sql, [$accountId, $companyId, ...$uniqueIds]);
        $map = [];
        foreach ($rows as $row) {
            $item = $this->hydrateItem((array) $row);
            $map[$item->id] = $item;
        }

        return $map;
    }

    public function saveEstimateWithItems(Estimate $estimate, array $items): void
    {
        $this->saveEstimate($estimate);

        foreach ($items as $item) {
            $this->db->statement(<<<'SQL'
                INSERT INTO vert_construction.cns_estimate_items (
                    id, account_id, company_id, estimate_id, section_code, line_no,
                    normative_code, item_kind, name, okei_unit_code, unit_label,
                    quantity, unit_price_net_minor, overhead_bps, profit_bps,
                    line_net_minor, internal_unit_cost_minor, closed_quantity_cumul
                ) VALUES (
                    ?, ?, ?, ?, ?, ?,
                    ?, ?, ?, ?, ?,
                    ?::numeric(18,6), ?, ?, ?,
                    ?, ?, ?::numeric(18,6)
                )
                ON CONFLICT (estimate_id, line_no) DO UPDATE SET
                    section_code = EXCLUDED.section_code,
                    normative_code = EXCLUDED.normative_code,
                    item_kind = EXCLUDED.item_kind,
                    name = EXCLUDED.name,
                    okei_unit_code = EXCLUDED.okei_unit_code,
                    unit_label = EXCLUDED.unit_label,
                    quantity = EXCLUDED.quantity,
                    unit_price_net_minor = EXCLUDED.unit_price_net_minor,
                    overhead_bps = EXCLUDED.overhead_bps,
                    profit_bps = EXCLUDED.profit_bps,
                    line_net_minor = EXCLUDED.line_net_minor,
                    internal_unit_cost_minor = EXCLUDED.internal_unit_cost_minor
                SQL, [
                $item->id,
                $item->accountId,
                $item->companyId,
                $item->estimateId,
                $item->sectionCode,
                $item->lineNo,
                $item->normativeCode,
                $item->itemKind,
                $item->name,
                $item->okeiUnitCode,
                $item->unitLabel,
                $item->quantityFixed6,
                $item->unitPriceNetMinor,
                $item->overheadBps,
                $item->profitBps,
                $item->lineNetMinor,
                $item->internalUnitCostMinor,
                $item->closedQuantityCumulFixed6,
            ]);
        }
    }

    public function saveEstimate(Estimate $estimate): void
    {
        $reportJson = $this->canonicalizer->canonicalizeValue($estimate->validationReportJson, true);

        $this->db->statement(<<<'SQL'
            INSERT INTO vert_construction.cns_estimates (
                id, account_id, company_id, site_id, estimate_number, revision_no,
                title, methodology, price_level_quarter, status,
                validation_421pr_status, validation_report_json, validated_at, source_file_id,
                total_direct_cost_minor, total_overhead_minor, total_estimated_profit_minor,
                total_net_minor, vat_rate_code, total_vat_minor, total_gross_minor,
                internal_margin_minor, currency, created_by, approved_by, approved_at,
                created_at, updated_at
            ) VALUES (
                ?, ?, ?, ?, ?, ?,
                ?, ?, ?, ?,
                ?, ?::jsonb, ?, ?,
                ?, ?, ?,
                ?, ?, ?, ?,
                ?, ?, ?, ?, ?,
                ?, ?
            )
            ON CONFLICT (id) DO UPDATE SET
                title = EXCLUDED.title,
                methodology = EXCLUDED.methodology,
                price_level_quarter = EXCLUDED.price_level_quarter,
                status = EXCLUDED.status,
                validation_421pr_status = EXCLUDED.validation_421pr_status,
                validation_report_json = EXCLUDED.validation_report_json,
                validated_at = EXCLUDED.validated_at,
                source_file_id = EXCLUDED.source_file_id,
                total_direct_cost_minor = EXCLUDED.total_direct_cost_minor,
                total_overhead_minor = EXCLUDED.total_overhead_minor,
                total_estimated_profit_minor = EXCLUDED.total_estimated_profit_minor,
                total_net_minor = EXCLUDED.total_net_minor,
                vat_rate_code = EXCLUDED.vat_rate_code,
                total_vat_minor = EXCLUDED.total_vat_minor,
                total_gross_minor = EXCLUDED.total_gross_minor,
                internal_margin_minor = EXCLUDED.internal_margin_minor,
                approved_by = EXCLUDED.approved_by,
                approved_at = EXCLUDED.approved_at,
                updated_at = EXCLUDED.updated_at
            SQL, [
            $estimate->id,
            $estimate->accountId,
            $estimate->companyId,
            $estimate->siteId,
            $estimate->estimateNumber,
            $estimate->revisionNo,
            $estimate->title,
            $estimate->methodology->value,
            $estimate->priceLevelQuarter,
            $estimate->status,
            $estimate->validation421PrStatus,
            $reportJson,
            $estimate->validatedAt?->format(DateTimeImmutable::ATOM),
            $estimate->sourceFileId,
            $estimate->totalDirectCostMinor,
            $estimate->totalOverheadMinor,
            $estimate->totalEstimatedProfitMinor,
            $estimate->totalNetMinor,
            $estimate->vatRateCode->value,
            $estimate->totalVatMinor,
            $estimate->totalGrossMinor,
            $estimate->internalMarginMinor,
            $estimate->currency,
            $estimate->createdBy,
            $estimate->approvedBy,
            $estimate->approvedAt?->format(DateTimeImmutable::ATOM),
            $estimate->createdAt->format(DateTimeImmutable::ATOM),
            $estimate->updatedAt->format(DateTimeImmutable::ATOM),
        ]);
    }

    public function updateItemClosedQuantity(string $accountId, string $companyId, string $itemId, string $closedQuantityCumulFixed6): void
    {
        $this->db->statement(<<<'SQL'
            UPDATE vert_construction.cns_estimate_items
               SET closed_quantity_cumul = ?::numeric(18,6)
             WHERE account_id = ? AND company_id = ? AND id = ?
            SQL, [$closedQuantityCumulFixed6, $accountId, $companyId, $itemId]);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrateEstimate(array $row): Estimate
    {
        $rawReport = $row['validation_report_json'] ?? '{}';
        /** @var array<string, mixed> $report */
        $report = is_string($rawReport)
            ? (json_decode($rawReport, true, 512, JSON_THROW_ON_ERROR) ?: [])
            : (is_array($rawReport) ? $rawReport : []);

        return new Estimate(
            id: (string) $row['id'],
            accountId: (string) $row['account_id'],
            companyId: (string) $row['company_id'],
            siteId: (string) $row['site_id'],
            estimateNumber: (string) $row['estimate_number'],
            revisionNo: (int) $row['revision_no'],
            title: (string) $row['title'],
            methodology: EstimateMethodology::from((string) $row['methodology']),
            priceLevelQuarter: (string) $row['price_level_quarter'],
            status: (string) $row['status'],
            validation421PrStatus: (string) $row['validation_421pr_status'],
            validationReportJson: $report,
            validatedAt: isset($row['validated_at']) ? new DateTimeImmutable((string) $row['validated_at'], new DateTimeZone('UTC')) : null,
            sourceFileId: isset($row['source_file_id']) ? (string) $row['source_file_id'] : null,
            totalDirectCostMinor: (int) $row['total_direct_cost_minor'],
            totalOverheadMinor: (int) $row['total_overhead_minor'],
            totalEstimatedProfitMinor: (int) $row['total_estimated_profit_minor'],
            totalNetMinor: (int) $row['total_net_minor'],
            vatRateCode: VatRateCode::from((string) $row['vat_rate_code']),
            totalVatMinor: (int) $row['total_vat_minor'],
            totalGrossMinor: (int) $row['total_gross_minor'],
            internalMarginMinor: (int) $row['internal_margin_minor'],
            currency: (string) $row['currency'],
            createdBy: (string) $row['created_by'],
            approvedBy: isset($row['approved_by']) ? (string) $row['approved_by'] : null,
            approvedAt: isset($row['approved_at']) ? new DateTimeImmutable((string) $row['approved_at'], new DateTimeZone('UTC')) : null,
            createdAt: new DateTimeImmutable((string) $row['created_at'], new DateTimeZone('UTC')),
            updatedAt: new DateTimeImmutable((string) $row['updated_at'], new DateTimeZone('UTC')),
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrateItem(array $row): EstimateItem
    {
        return new EstimateItem(
            id: (string) $row['id'],
            accountId: (string) $row['account_id'],
            companyId: (string) $row['company_id'],
            estimateId: (string) $row['estimate_id'],
            sectionCode: (string) $row['section_code'],
            lineNo: (int) $row['line_no'],
            normativeCode: (string) $row['normative_code'],
            itemKind: (string) $row['item_kind'],
            name: (string) $row['name'],
            okeiUnitCode: (string) $row['okei_unit_code'],
            unitLabel: (string) $row['unit_label'],
            quantityFixed6: (string) $row['quantity'],
            unitPriceNetMinor: (int) $row['unit_price_net_minor'],
            overheadBps: (int) $row['overhead_bps'],
            profitBps: (int) $row['profit_bps'],
            lineNetMinor: (int) $row['line_net_minor'],
            internalUnitCostMinor: (int) $row['internal_unit_cost_minor'],
            closedQuantityCumulFixed6: (string) $row['closed_quantity_cumul'],
        );
    }
}
