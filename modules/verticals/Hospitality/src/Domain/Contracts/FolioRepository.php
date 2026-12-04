<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Hospitality\Domain\Contracts;

use DateTimeImmutable;
use FlexCrm\Verticals\Hospitality\Domain\Entities\Folio;
use FlexCrm\Verticals\Hospitality\Domain\Entities\FolioCharge;

interface FolioRepository
{
    public function findById(string $companyId, string $folioId, bool $forUpdate = false): ?Folio;

    public function findByReservationId(string $companyId, string $reservationId, bool $forUpdate = false): ?Folio;

    /**
     * @return list<FolioCharge>
     */
    public function listCharges(string $companyId, string $folioId): array;

    public function saveFolio(Folio $folio): Folio;

    public function appendCharge(FolioCharge $charge): FolioCharge;

    /**
     * @return list<Folio>
     */
    public function listWithinRetentionWindow(string $accountId, DateTimeImmutable $createdAfterUtc): array;

    public function countByGuestContact(string $accountId, string $companyId, string $guestContactId): int;
}
