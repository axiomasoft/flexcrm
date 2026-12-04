<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Infrastructure\Persistence;

use DateTimeImmutable;
use DateTimeZone;
use FlexCrm\Verticals\Construction\Domain\Contracts\Ks3CertificateRepository;
use FlexCrm\Verticals\Construction\Domain\Entities\Ks3Certificate;
use Illuminate\Database\ConnectionInterface;

final readonly class PgKs3CertificateRepository implements Ks3CertificateRepository
{
    public function __construct(private ConnectionInterface $db) {}

    public function findById(string $accountId, string $companyId, string $certificateId): ?Ks3Certificate
    {
        $row = $this->db->selectOne(<<<'SQL'
            SELECT id, account_id, company_id, site_id, certificate_number,
                   accounting_direction, counterparty_company_id,
                   period_start, period_end, certificate_date, status,
                   array_to_json(included_ks2_ids)::text AS included_ks2_ids_json,
                   cumulative_since_start_minor, cumulative_ytd_minor,
                   period_net_minor, period_vat_minor, period_gross_minor,
                   currency, pdf_file_id, statutory_hold_until, created_by, created_at
              FROM vert_construction.cns_ks3_certificates
             WHERE account_id = ? AND company_id = ? AND id = ?
            SQL, [$accountId, $companyId, $certificateId]);

        return $row !== null ? $this->hydrate((array) $row) : null;
    }

    public function listBySite(string $accountId, string $companyId, string $siteId): array
    {
        $rows = $this->db->select(<<<'SQL'
            SELECT id, account_id, company_id, site_id, certificate_number,
                   accounting_direction, counterparty_company_id,
                   period_start, period_end, certificate_date, status,
                   array_to_json(included_ks2_ids)::text AS included_ks2_ids_json,
                   cumulative_since_start_minor, cumulative_ytd_minor,
                   period_net_minor, period_vat_minor, period_gross_minor,
                   currency, pdf_file_id, statutory_hold_until, created_by, created_at
              FROM vert_construction.cns_ks3_certificates
             WHERE account_id = ? AND company_id = ? AND site_id = ?
             ORDER BY certificate_date DESC, certificate_number ASC
            SQL, [$accountId, $companyId, $siteId]);

        $out = [];
        foreach ($rows as $row) {
            $out[] = $this->hydrate((array) $row);
        }

        return $out;
    }

    public function listActiveStatutoryHolds(string $accountId, DateTimeImmutable $asOf): array
    {
        $rows = $this->db->select(<<<'SQL'
            SELECT id, account_id, company_id, site_id, certificate_number,
                   accounting_direction, counterparty_company_id,
                   period_start, period_end, certificate_date, status,
                   array_to_json(included_ks2_ids)::text AS included_ks2_ids_json,
                   cumulative_since_start_minor, cumulative_ytd_minor,
                   period_net_minor, period_vat_minor, period_gross_minor,
                   currency, pdf_file_id, statutory_hold_until, created_by, created_at
              FROM vert_construction.cns_ks3_certificates
             WHERE account_id = ?
               AND status <> 'voided'
               AND statutory_hold_until IS NOT NULL
               AND statutory_hold_until > ?
             ORDER BY statutory_hold_until DESC
            SQL, [$accountId, $asOf->format(DateTimeImmutable::ATOM)]);

        $out = [];
        foreach ($rows as $row) {
            $out[] = $this->hydrate((array) $row);
        }

        return $out;
    }

    public function save(Ks3Certificate $certificate): void
    {
        $ks2ArrayLiteral = '{'.implode(',', $certificate->includedKs2Ids).'}';

        $this->db->statement(<<<'SQL'
            INSERT INTO vert_construction.cns_ks3_certificates (
                id, account_id, company_id, site_id, certificate_number,
                accounting_direction, counterparty_company_id,
                period_start, period_end, certificate_date, status,
                included_ks2_ids, cumulative_since_start_minor, cumulative_ytd_minor,
                period_net_minor, period_vat_minor, period_gross_minor,
                currency, pdf_file_id, statutory_hold_until, created_by, created_at
            ) VALUES (
                ?, ?, ?, ?, ?,
                ?, ?,
                ?, ?, ?, ?,
                ?::uuid[], ?, ?,
                ?, ?, ?,
                ?, ?, ?, ?, ?
            )
            ON CONFLICT (id) DO UPDATE SET
                status = EXCLUDED.status,
                pdf_file_id = EXCLUDED.pdf_file_id,
                statutory_hold_until = EXCLUDED.statutory_hold_until
            SQL, [
            $certificate->id,
            $certificate->accountId,
            $certificate->companyId,
            $certificate->siteId,
            $certificate->certificateNumber,
            $certificate->accountingDirection,
            $certificate->counterpartyCompanyId,
            $certificate->periodStart->format('Y-m-d'),
            $certificate->periodEnd->format('Y-m-d'),
            $certificate->certificateDate->format('Y-m-d'),
            $certificate->status,
            $ks2ArrayLiteral,
            $certificate->cumulativeSinceStartMinor,
            $certificate->cumulativeYtdMinor,
            $certificate->periodNetMinor,
            $certificate->periodVatMinor,
            $certificate->periodGrossMinor,
            $certificate->currency,
            $certificate->pdfFileId,
            $certificate->statutoryHoldUntil?->format(DateTimeImmutable::ATOM),
            $certificate->createdBy,
            $certificate->createdAt->format(DateTimeImmutable::ATOM),
        ]);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): Ks3Certificate
    {
        $rawIds = $row['included_ks2_ids_json'] ?? '[]';
        /** @var list<string> $ks2Ids */
        $ks2Ids = is_string($rawIds) ? (json_decode($rawIds, true, 512, JSON_THROW_ON_ERROR) ?: []) : [];

        return new Ks3Certificate(
            id: (string) $row['id'],
            accountId: (string) $row['account_id'],
            companyId: (string) $row['company_id'],
            siteId: (string) $row['site_id'],
            certificateNumber: (string) $row['certificate_number'],
            accountingDirection: (string) $row['accounting_direction'],
            counterpartyCompanyId: (string) $row['counterparty_company_id'],
            periodStart: new DateTimeImmutable((string) $row['period_start'], new DateTimeZone('UTC')),
            periodEnd: new DateTimeImmutable((string) $row['period_end'], new DateTimeZone('UTC')),
            certificateDate: new DateTimeImmutable((string) $row['certificate_date'], new DateTimeZone('UTC')),
            status: (string) $row['status'],
            includedKs2Ids: array_values(array_map('strval', $ks2Ids)),
            cumulativeSinceStartMinor: (int) $row['cumulative_since_start_minor'],
            cumulativeYtdMinor: (int) $row['cumulative_ytd_minor'],
            periodNetMinor: (int) $row['period_net_minor'],
            periodVatMinor: (int) $row['period_vat_minor'],
            periodGrossMinor: (int) $row['period_gross_minor'],
            currency: (string) $row['currency'],
            pdfFileId: isset($row['pdf_file_id']) ? (string) $row['pdf_file_id'] : null,
            statutoryHoldUntil: isset($row['statutory_hold_until']) ? new DateTimeImmutable((string) $row['statutory_hold_until'], new DateTimeZone('UTC')) : null,
            createdBy: (string) $row['created_by'],
            createdAt: new DateTimeImmutable((string) $row['created_at'], new DateTimeZone('UTC')),
        );
    }
}
