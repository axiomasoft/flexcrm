<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Domain\Contracts;

use DateTimeImmutable;
use FlexCrm\Verticals\Construction\Domain\Entities\Ks2Act;
use FlexCrm\Verticals\Construction\Domain\Entities\Ks2Line;

interface Ks2ActRepository
{
    #[\NoDiscard]
    public function findById(string $accountId, string $companyId, string $ks2ActId, bool $forUpdate = false): ?Ks2Act;

    /**
     * @return list<Ks2Line>
     */
    #[\NoDiscard]
    public function listLines(string $accountId, string $companyId, string $ks2ActId): array;

    /**
     * @return list<Ks2Act>
     */
    #[\NoDiscard]
    public function listBySite(string $accountId, string $companyId, string $siteId): array;

    /**
     * @param list<string> $actIds
     * @return list<Ks2Act>
     */
    #[\NoDiscard]
    public function listByIds(string $accountId, string $companyId, array $actIds): array;

    /**
     * Returns active statutory holds (`statutory_hold_until > $asOf`) across the account (`S12`, 402-ФЗ).
     *
     * @return list<Ks2Act>
     */
    #[\NoDiscard]
    public function listActiveStatutoryHolds(string $accountId, DateTimeImmutable $asOf): array;

    /**
     * @param list<Ks2Line> $lines
     */
    public function saveWithLines(Ks2Act $act, array $lines): void;

    public function save(Ks2Act $act): void;

    public function deleteAct(string $accountId, string $companyId, string $ks2ActId): void;
}
