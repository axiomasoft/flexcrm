<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Infrastructure\Persistence;

use DateTimeImmutable;
use DateTimeZone;
use FlexCrm\Sdk\Events\Finance\VatRateCode;
use FlexCrm\Verticals\Construction\Domain\Contracts\Ks2ActRepository;
use FlexCrm\Verticals\Construction\Domain\Entities\Ks2Act;
use FlexCrm\Verticals\Construction\Domain\Entities\Ks2Line;
use FlexCrm\Verticals\Construction\Domain\ValueObjects\KsDocumentStatus;
use Illuminate\Database\ConnectionInterface;

final readonly class PgKs2ActRepository implements Ks2ActRepository
{
    public function __construct(private ConnectionInterface $db) {}

    public function findById(string $accountId, string $companyId, string $ks2ActId, bool $forUpdate = false): ?Ks2Act
    {
        $sql = <<<'SQL'
            SELECT id, account_id, company_id, site_id, estimate_id, act_number, revision_no,
                   supersedes_ks2_id, accounting_direction, counterparty_company_id,
                   period_start, period_end, act_date, status,
                   total_net_minor, vat_rate_code, total_vat_minor, total_gross_minor,
                   currency, edo_format_code, edo_package_id, signed_xml_file_id, pdf_file_id,
                   document_jcs_sha256, finance_operation_id, statutory_hold_until,
                   created_by, finalized_by, finalized_at, created_at, updated_at
              FROM vert_construction.cns_ks2_acts
             WHERE account_id = ? AND company_id = ? AND id = ?
            SQL;

        if ($forUpdate) {
            $sql .= ' FOR UPDATE';
        }

        $row = $this->db->selectOne($sql, [$accountId, $companyId, $ks2ActId]);

        return $row !== null ? $this->hydrateAct((array) $row) : null;
    }

    public function listLines(string $accountId, string $companyId, string $ks2ActId): array
    {
        $rows = $this->db->select(<<<'SQL'
            SELECT id, account_id, company_id, ks2_act_id, estimate_item_id, line_no,
                   normative_code, work_name, okei_unit_code, quantity::text AS quantity,
                   unit_price_net_minor, line_net_minor, line_vat_minor, line_gross_minor
              FROM vert_construction.cns_ks2_lines
             WHERE account_id = ? AND company_id = ? AND ks2_act_id = ?
             ORDER BY line_no ASC
            SQL, [$accountId, $companyId, $ks2ActId]);

        $out = [];
        foreach ($rows as $row) {
            $out[] = $this->hydrateLine((array) $row);
        }

        return $out;
    }

    public function listBySite(string $accountId, string $companyId, string $siteId): array
    {
        $rows = $this->db->select(<<<'SQL'
            SELECT id, account_id, company_id, site_id, estimate_id, act_number, revision_no,
                   supersedes_ks2_id, accounting_direction, counterparty_company_id,
                   period_start, period_end, act_date, status,
                   total_net_minor, vat_rate_code, total_vat_minor, total_gross_minor,
                   currency, edo_format_code, edo_package_id, signed_xml_file_id, pdf_file_id,
                   document_jcs_sha256, finance_operation_id, statutory_hold_until,
                   created_by, finalized_by, finalized_at, created_at, updated_at
              FROM vert_construction.cns_ks2_acts
             WHERE account_id = ? AND company_id = ? AND site_id = ?
             ORDER BY act_date DESC, act_number ASC
            SQL, [$accountId, $companyId, $siteId]);

        $out = [];
        foreach ($rows as $row) {
            $out[] = $this->hydrateAct((array) $row);
        }

        return $out;
    }

    public function listByIds(string $accountId, string $companyId, array $actIds): array
    {
        if ($actIds === []) {
            return [];
        }

        $unique = array_values(array_unique($actIds));
        sort($unique, SORT_STRING);
        $placeholders = implode(', ', array_fill(0, count($unique), '?'));

        $sql = sprintf(<<<'SQL'
            SELECT id, account_id, company_id, site_id, estimate_id, act_number, revision_no,
                   supersedes_ks2_id, accounting_direction, counterparty_company_id,
                   period_start, period_end, act_date, status,
                   total_net_minor, vat_rate_code, total_vat_minor, total_gross_minor,
                   currency, edo_format_code, edo_package_id, signed_xml_file_id, pdf_file_id,
                   document_jcs_sha256, finance_operation_id, statutory_hold_until,
                   created_by, finalized_by, finalized_at, created_at, updated_at
              FROM vert_construction.cns_ks2_acts
             WHERE account_id = ? AND company_id = ? AND id IN (%s)
             ORDER BY act_date ASC, act_number ASC
            SQL, $placeholders);

        $rows = $this->db->select($sql, [$accountId, $companyId, ...$unique]);
        $out = [];
        foreach ($rows as $row) {
            $out[] = $this->hydrateAct((array) $row);
        }

        return $out;
    }

    public function listActiveStatutoryHolds(string $accountId, DateTimeImmutable $asOf): array
    {
        $rows = $this->db->select(<<<'SQL'
            SELECT id, account_id, company_id, site_id, estimate_id, act_number, revision_no,
                   supersedes_ks2_id, accounting_direction, counterparty_company_id,
                   period_start, period_end, act_date, status,
                   total_net_minor, vat_rate_code, total_vat_minor, total_gross_minor,
                   currency, edo_format_code, edo_package_id, signed_xml_file_id, pdf_file_id,
                   document_jcs_sha256, finance_operation_id, statutory_hold_until,
                   created_by, finalized_by, finalized_at, created_at, updated_at
              FROM vert_construction.cns_ks2_acts
             WHERE account_id = ?
               AND status = 'accepted_final'
               AND statutory_hold_until > ?
             ORDER BY statutory_hold_until DESC
            SQL, [$accountId, $asOf->format(DateTimeImmutable::ATOM)]);

        $out = [];
        foreach ($rows as $row) {
            $out[] = $this->hydrateAct((array) $row);
        }

        return $out;
    }

    public function saveWithLines(Ks2Act $act, array $lines): void
    {
        $this->save($act);

        foreach ($lines as $line) {
            $this->db->statement(<<<'SQL'
                INSERT INTO vert_construction.cns_ks2_lines (
                    id, account_id, company_id, ks2_act_id, estimate_item_id, line_no,
                    normative_code, work_name, okei_unit_code, quantity,
                    unit_price_net_minor, line_net_minor, line_vat_minor, line_gross_minor
                ) VALUES (
                    ?, ?, ?, ?, ?, ?,
                    ?, ?, ?, ?::numeric(18,6),
                    ?, ?, ?, ?
                )
                ON CONFLICT (ks2_act_id, line_no) DO UPDATE SET
                    normative_code = EXCLUDED.normative_code,
                    work_name = EXCLUDED.work_name,
                    okei_unit_code = EXCLUDED.okei_unit_code,
                    quantity = EXCLUDED.quantity,
                    unit_price_net_minor = EXCLUDED.unit_price_net_minor,
                    line_net_minor = EXCLUDED.line_net_minor,
                    line_vat_minor = EXCLUDED.line_vat_minor,
                    line_gross_minor = EXCLUDED.line_gross_minor
                SQL, [
                $line->id,
                $line->accountId,
                $line->companyId,
                $line->ks2ActId,
                $line->estimateItemId,
                $line->lineNo,
                $line->normativeCode,
                $line->workName,
                $line->okeiUnitCode,
                $line->quantityFixed6,
                $line->unitPriceNetMinor,
                $line->lineNetMinor,
                $line->lineVatMinor,
                $line->lineGrossMinor,
            ]);
        }
    }

    public function save(Ks2Act $act): void
    {
        $this->db->statement(<<<'SQL'
            INSERT INTO vert_construction.cns_ks2_acts (
                id, account_id, company_id, site_id, estimate_id, act_number, revision_no,
                supersedes_ks2_id, accounting_direction, counterparty_company_id,
                period_start, period_end, act_date, status,
                total_net_minor, vat_rate_code, total_vat_minor, total_gross_minor,
                currency, edo_format_code, edo_package_id, signed_xml_file_id, pdf_file_id,
                document_jcs_sha256, finance_operation_id, statutory_hold_until,
                created_by, finalized_by, finalized_at, created_at, updated_at
            ) VALUES (
                ?, ?, ?, ?, ?, ?, ?,
                ?, ?, ?,
                ?, ?, ?, ?,
                ?, ?, ?, ?,
                ?, ?, ?, ?, ?,
                ?, ?, ?,
                ?, ?, ?, ?, ?
            )
            ON CONFLICT (id) DO UPDATE SET
                status = EXCLUDED.status,
                total_net_minor = EXCLUDED.total_net_minor,
                total_vat_minor = EXCLUDED.total_vat_minor,
                total_gross_minor = EXCLUDED.total_gross_minor,
                edo_package_id = EXCLUDED.edo_package_id,
                signed_xml_file_id = EXCLUDED.signed_xml_file_id,
                pdf_file_id = EXCLUDED.pdf_file_id,
                document_jcs_sha256 = EXCLUDED.document_jcs_sha256,
                finance_operation_id = EXCLUDED.finance_operation_id,
                statutory_hold_until = EXCLUDED.statutory_hold_until,
                finalized_by = EXCLUDED.finalized_by,
                finalized_at = EXCLUDED.finalized_at,
                updated_at = EXCLUDED.updated_at
            SQL, [
            $act->id,
            $act->accountId,
            $act->companyId,
            $act->siteId,
            $act->estimateId,
            $act->actNumber,
            $act->revisionNo,
            $act->supersedesKs2Id,
            $act->accountingDirection,
            $act->counterpartyCompanyId,
            $act->periodStart->format('Y-m-d'),
            $act->periodEnd->format('Y-m-d'),
            $act->actDate->format('Y-m-d'),
            $act->status->value,
            $act->totalNetMinor,
            $act->vatRateCode->value,
            $act->totalVatMinor,
            $act->totalGrossMinor,
            $act->currency,
            $act->edoFormatCode,
            $act->edoPackageId,
            $act->signedXmlFileId,
            $act->pdfFileId,
            $act->documentJcsSha256,
            $act->financeOperationId,
            $act->statutoryHoldUntil?->format(DateTimeImmutable::ATOM),
            $act->createdBy,
            $act->finalizedBy,
            $act->finalizedAt?->format(DateTimeImmutable::ATOM),
            $act->createdAt->format(DateTimeImmutable::ATOM),
            $act->updatedAt->format(DateTimeImmutable::ATOM),
        ]);
    }

    public function deleteAct(string $accountId, string $companyId, string $ks2ActId): void
    {
        $this->db->statement(<<<'SQL'
            DELETE FROM vert_construction.cns_ks2_acts
             WHERE account_id = ? AND company_id = ? AND id = ?
            SQL, [$accountId, $companyId, $ks2ActId]);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrateAct(array $row): Ks2Act
    {
        return new Ks2Act(
            id: (string) $row['id'],
            accountId: (string) $row['account_id'],
            companyId: (string) $row['company_id'],
            siteId: (string) $row['site_id'],
            estimateId: (string) $row['estimate_id'],
            actNumber: (string) $row['act_number'],
            revisionNo: (int) $row['revision_no'],
            supersedesKs2Id: isset($row['supersedes_ks2_id']) ? (string) $row['supersedes_ks2_id'] : null,
            accountingDirection: (string) $row['accounting_direction'],
            counterpartyCompanyId: (string) $row['counterparty_company_id'],
            periodStart: new DateTimeImmutable((string) $row['period_start'], new DateTimeZone('UTC')),
            periodEnd: new DateTimeImmutable((string) $row['period_end'], new DateTimeZone('UTC')),
            actDate: new DateTimeImmutable((string) $row['act_date'], new DateTimeZone('UTC')),
            status: KsDocumentStatus::from((string) $row['status']),
            totalNetMinor: (int) $row['total_net_minor'],
            vatRateCode: VatRateCode::from((string) $row['vat_rate_code']),
            totalVatMinor: (int) $row['total_vat_minor'],
            totalGrossMinor: (int) $row['total_gross_minor'],
            currency: (string) $row['currency'],
            edoFormatCode: (string) $row['edo_format_code'],
            edoPackageId: isset($row['edo_package_id']) ? (string) $row['edo_package_id'] : null,
            signedXmlFileId: isset($row['signed_xml_file_id']) ? (string) $row['signed_xml_file_id'] : null,
            pdfFileId: isset($row['pdf_file_id']) ? (string) $row['pdf_file_id'] : null,
            documentJcsSha256: isset($row['document_jcs_sha256']) ? (string) $row['document_jcs_sha256'] : null,
            financeOperationId: isset($row['finance_operation_id']) ? (string) $row['finance_operation_id'] : null,
            statutoryHoldUntil: isset($row['statutory_hold_until']) ? new DateTimeImmutable((string) $row['statutory_hold_until'], new DateTimeZone('UTC')) : null,
            createdBy: (string) $row['created_by'],
            finalizedBy: isset($row['finalized_by']) ? (string) $row['finalized_by'] : null,
            finalizedAt: isset($row['finalized_at']) ? new DateTimeImmutable((string) $row['finalized_at'], new DateTimeZone('UTC')) : null,
            createdAt: new DateTimeImmutable((string) $row['created_at'], new DateTimeZone('UTC')),
            updatedAt: new DateTimeImmutable((string) $row['updated_at'], new DateTimeZone('UTC')),
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrateLine(array $row): Ks2Line
    {
        return new Ks2Line(
            id: (string) $row['id'],
            accountId: (string) $row['account_id'],
            companyId: (string) $row['company_id'],
            ks2ActId: (string) $row['ks2_act_id'],
            estimateItemId: (string) $row['estimate_item_id'],
            lineNo: (int) $row['line_no'],
            normativeCode: (string) $row['normative_code'],
            workName: (string) $row['work_name'],
            okeiUnitCode: (string) $row['okei_unit_code'],
            quantityFixed6: (string) $row['quantity'],
            unitPriceNetMinor: (int) $row['unit_price_net_minor'],
            lineNetMinor: (int) $row['line_net_minor'],
            lineVatMinor: (int) $row['line_vat_minor'],
            lineGrossMinor: (int) $row['line_gross_minor'],
        );
    }
}
