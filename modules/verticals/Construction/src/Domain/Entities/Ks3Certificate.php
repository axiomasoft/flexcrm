<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Domain\Entities;

use DateTimeImmutable;

final readonly class Ks3Certificate
{
    public const array STATUSES = ['draft', 'in_approval', 'accepted_final', 'voided'];

    /**
     * @param list<string> $includedKs2Ids
     */
    public function __construct(
        public string $id,
        public string $accountId,
        public string $companyId,
        public string $siteId,
        public string $certificateNumber,
        public string $accountingDirection,
        public string $counterpartyCompanyId,
        public DateTimeImmutable $periodStart,
        public DateTimeImmutable $periodEnd,
        public DateTimeImmutable $certificateDate,
        public string $status,
        public array $includedKs2Ids,
        public int $cumulativeSinceStartMinor,
        public int $cumulativeYtdMinor,
        public int $periodNetMinor,
        public int $periodVatMinor,
        public int $periodGrossMinor,
        public string $currency,
        public ?string $pdfFileId,
        public ?DateTimeImmutable $statutoryHoldUntil,
        public string $createdBy,
        public DateTimeImmutable $createdAt,
    ) {}
}
