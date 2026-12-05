<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Hospitality\Infrastructure\Persistence;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexCrm\Verticals\Hospitality\Domain\Contracts\FolioRepository;
use FlexCrm\Verticals\Hospitality\Domain\Entities\Folio;
use FlexCrm\Verticals\Hospitality\Domain\Entities\FolioCharge;
use Illuminate\Database\ConnectionInterface;
use stdClass;

/**
 * PostgreSQL 19 repository for `vert_hospitality.htl_folios` and `htl_folio_charges`.
 */
final readonly class PgFolioRepository implements FolioRepository
{
    /**
     * @param (Closure(): ConnectionInterface)|ConnectionInterface $db
     */
    public function __construct(
        private mixed $db,
    ) {}

    public function findById(string $companyId, string $folioId, bool $forUpdate = false): ?Folio
    {
        $sql = 'SELECT id, account_id, company_id, reservation_id, folio_number, status,
                       total_net_minor, total_vat_minor, total_gross_minor, paid_minor, currency,
                       finance_operation_id, closed_at, created_at
                  FROM vert_hospitality.htl_folios
                 WHERE company_id = ?::uuid AND id = ?::uuid
                 LIMIT 1';
        if ($forUpdate) {
            $sql .= ' FOR UPDATE';
        }

        $row = $this->conn()->selectOne($sql, [$companyId, $folioId]);

        return $row !== null ? self::hydrateFolio($row) : null;
    }

    public function findByReservationId(string $companyId, string $reservationId, bool $forUpdate = false): ?Folio
    {
        $sql = 'SELECT id, account_id, company_id, reservation_id, folio_number, status,
                       total_net_minor, total_vat_minor, total_gross_minor, paid_minor, currency,
                       finance_operation_id, closed_at, created_at
                  FROM vert_hospitality.htl_folios
                 WHERE company_id = ?::uuid AND reservation_id = ?::uuid
                 LIMIT 1';
        if ($forUpdate) {
            $sql .= ' FOR UPDATE';
        }

        $row = $this->conn()->selectOne($sql, [$companyId, $reservationId]);

        return $row !== null ? self::hydrateFolio($row) : null;
    }

    public function listCharges(string $companyId, string $folioId): array
    {
        $rows = $this->conn()->select(
            'SELECT id, account_id, company_id, folio_id, charge_date::text AS charge_date,
                    service_code, description, quantity::text AS quantity, unit_price_net_minor,
                    net_minor, vat_rate_code, vat_minor, gross_minor, created_by, created_at
               FROM vert_hospitality.htl_folio_charges
              WHERE company_id = ?::uuid AND folio_id = ?::uuid
              ORDER BY vert_hospitality.htl_folio_charges.charge_date ASC,
                       vert_hospitality.htl_folio_charges.created_at ASC,
                       vert_hospitality.htl_folio_charges.id ASC',
            [$companyId, $folioId],
        );

        return array_map(self::hydrateCharge(...), $rows);
    }

    public function saveFolio(Folio $folio): Folio
    {
        $existing = $this->findById($folio->companyId, $folio->id, forUpdate: true);
        $utc = new DateTimeZone('UTC');

        if ($existing === null) {
            $this->conn()->statement(
                'INSERT INTO vert_hospitality.htl_folios (
                    id, account_id, company_id, reservation_id, folio_number, status,
                    total_net_minor, total_vat_minor, total_gross_minor, paid_minor, currency,
                    finance_operation_id, closed_at, created_at
                ) VALUES (
                    ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, ?,
                    ?, ?, ?, ?, ?,
                    ?::uuid, ?::timestamptz, ?::timestamptz
                )',
                [
                    $folio->id,
                    $folio->accountId,
                    $folio->companyId,
                    $folio->reservationId,
                    $folio->folioNumber,
                    $folio->status,
                    $folio->totalNetMinor,
                    $folio->totalVatMinor,
                    $folio->totalGrossMinor,
                    $folio->paidMinor,
                    $folio->currency,
                    $folio->financeOperationId,
                    $folio->closedAt?->setTimezone($utc)->format(\DateTimeInterface::ATOM),
                    $folio->createdAt->setTimezone($utc)->format(\DateTimeInterface::ATOM),
                ],
            );
        } else {
            $this->conn()->statement(
                'UPDATE vert_hospitality.htl_folios
                    SET status = ?,
                        total_net_minor = ?,
                        total_vat_minor = ?,
                        total_gross_minor = ?,
                        paid_minor = ?,
                        finance_operation_id = ?::uuid,
                        closed_at = ?::timestamptz
                  WHERE company_id = ?::uuid AND id = ?::uuid',
                [
                    $folio->status,
                    $folio->totalNetMinor,
                    $folio->totalVatMinor,
                    $folio->totalGrossMinor,
                    $folio->paidMinor,
                    $folio->financeOperationId,
                    $folio->closedAt?->setTimezone($utc)->format(\DateTimeInterface::ATOM),
                    $folio->companyId,
                    $folio->id,
                ],
            );
        }

        return $folio;
    }

    public function appendCharge(FolioCharge $charge): FolioCharge
    {
        $utc = new DateTimeZone('UTC');
        $this->conn()->statement(
            'INSERT INTO vert_hospitality.htl_folio_charges (
                id, account_id, company_id, folio_id, charge_date, service_code, description,
                quantity, unit_price_net_minor, net_minor, vat_rate_code, vat_minor, gross_minor,
                created_by, created_at
            ) VALUES (
                ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::date, ?, ?,
                ?::numeric(18,6), ?, ?, ?, ?, ?,
                ?::uuid, ?::timestamptz
            )',
            [
                $charge->id,
                $charge->accountId,
                $charge->companyId,
                $charge->folioId,
                $charge->chargeDate,
                $charge->serviceCode,
                $charge->description,
                $charge->quantityFixed6,
                $charge->unitPriceNetMinor,
                $charge->netMinor,
                $charge->vatRateCode,
                $charge->vatMinor,
                $charge->grossMinor,
                $charge->createdBy,
                $charge->createdAt->setTimezone($utc)->format(\DateTimeInterface::ATOM),
            ],
        );

        return $charge;
    }

    public function listWithinRetentionWindow(string $accountId, DateTimeImmutable $createdAfterUtc): array
    {
        $rows = $this->conn()->select(
            "SELECT id, account_id, company_id, reservation_id, folio_number, status,
                    total_net_minor, total_vat_minor, total_gross_minor, paid_minor, currency,
                    finance_operation_id, closed_at, created_at
               FROM vert_hospitality.htl_folios
              WHERE account_id = ?::uuid
                AND status <> 'voided'
                AND created_at >= ?::timestamptz
              ORDER BY created_at DESC",
            [$accountId, $createdAfterUtc->setTimezone(new DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM)],
        );

        return array_map(self::hydrateFolio(...), $rows);
    }

    public function countByGuestContact(string $accountId, string $companyId, string $guestContactId): int
    {
        $row = $this->conn()->selectOne(
            'SELECT count(*)::int AS cnt
               FROM vert_hospitality.htl_folios f
               JOIN vert_hospitality.htl_reservations r ON r.id = f.reservation_id AND r.company_id = f.company_id
              WHERE f.account_id = ?::uuid
                AND f.company_id = ?::uuid
                AND r.guest_contact_id = ?::uuid',
            [$accountId, $companyId, $guestContactId],
        );

        if ($row === null) {
            return 0;
        }

        $d = $row instanceof stdClass ? (array) $row : (array) $row;

        return (int) ($d['cnt'] ?? 0);
    }

    private static function hydrateFolio(mixed $row): Folio
    {
        $d = $row instanceof stdClass ? (array) $row : (array) $row;
        $utc = new DateTimeZone('UTC');

        return new Folio(
            id: (string) ($d['id'] ?? ''),
            accountId: (string) ($d['account_id'] ?? ''),
            companyId: (string) ($d['company_id'] ?? ''),
            reservationId: (string) ($d['reservation_id'] ?? ''),
            folioNumber: (string) ($d['folio_number'] ?? ''),
            status: (string) ($d['status'] ?? 'open'),
            totalNetMinor: (int) ($d['total_net_minor'] ?? 0),
            totalVatMinor: (int) ($d['total_vat_minor'] ?? 0),
            totalGrossMinor: (int) ($d['total_gross_minor'] ?? 0),
            paidMinor: (int) ($d['paid_minor'] ?? 0),
            currency: (string) ($d['currency'] ?? 'RUB'),
            financeOperationId: isset($d['finance_operation_id']) && is_string($d['finance_operation_id']) && $d['finance_operation_id'] !== ''
                ? $d['finance_operation_id']
                : null,
            closedAt: isset($d['closed_at']) && is_string($d['closed_at']) && $d['closed_at'] !== ''
                ? new DateTimeImmutable($d['closed_at'], $utc)
                : null,
            createdAt: new DateTimeImmutable((string) ($d['created_at'] ?? '2026-01-01T00:00:00Z'), $utc),
        );
    }

    private static function hydrateCharge(mixed $row): FolioCharge
    {
        $d = $row instanceof stdClass ? (array) $row : (array) $row;
        $utc = new DateTimeZone('UTC');

        return new FolioCharge(
            id: (string) ($d['id'] ?? ''),
            accountId: (string) ($d['account_id'] ?? ''),
            companyId: (string) ($d['company_id'] ?? ''),
            folioId: (string) ($d['folio_id'] ?? ''),
            chargeDate: (string) ($d['charge_date'] ?? '2026-01-01'),
            serviceCode: (string) ($d['service_code'] ?? 'accommodation'),
            description: (string) ($d['description'] ?? ''),
            quantityFixed6: (string) ($d['quantity'] ?? '1.000000'),
            unitPriceNetMinor: (int) ($d['unit_price_net_minor'] ?? 0),
            netMinor: (int) ($d['net_minor'] ?? 0),
            vatRateCode: (string) ($d['vat_rate_code'] ?? 'vat_0'),
            vatMinor: (int) ($d['vat_minor'] ?? 0),
            grossMinor: (int) ($d['gross_minor'] ?? 0),
            createdBy: (string) ($d['created_by'] ?? ''),
            createdAt: new DateTimeImmutable((string) ($d['created_at'] ?? '2026-01-01T00:00:00Z'), $utc),
        );
    }

    private function conn(): ConnectionInterface
    {
        return $this->db instanceof Closure ? ($this->db)() : $this->db;
    }
}
