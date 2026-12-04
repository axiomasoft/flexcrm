<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Domain\Entities;

use DateTimeImmutable;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Commerce\Domain\ValueObjects\MoneyLineTotals;

/**
 * Commercial order (`commerce.orders` / `commerce.cmz_orders`) with immutable `shipment_tax_date`
 * and exact `MoneyLineTotals`.
 */
final readonly class CommercialOrder
{
    public const array ALLOWED_STATUSES = [
        'draft',
        'quoted',
        'issued',
        'paid',
        'cancelled',
        'refunded',
    ];

    /**
     * @param  list<QuoteLineItem>  $lines
     */
    public function __construct(
        public string $id,
        public string $companyId,
        public ?string $dealId,
        public ?string $quoteId,
        public string $orderNumber,
        public string $status,
        public string $shipmentTaxDate,
        public string $currency,
        public MoneyLineTotals $totals,
        public array $lines = [],
        public ?string $commerzOrderRef = null,
        public int $version = 1,
        public string $createdAt = '',
    ) {
        if (! in_array($status, self::ALLOWED_STATUSES, true)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'commerce.invalid',
                detail: sprintf('Unsupported commercial order status "%s".', $status),
            );
        }

        $parsedDate = DateTimeImmutable::createFromFormat('!Y-m-d', $shipmentTaxDate);
        if ($parsedDate === false || $parsedDate->format('Y-m-d') !== $shipmentTaxDate) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'commerce.invalid_tax_math',
                detail: sprintf('Invalid order shipment_tax_date "%s".', $shipmentTaxDate),
            );
        }
    }
}
