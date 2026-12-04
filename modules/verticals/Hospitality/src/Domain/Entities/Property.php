<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Hospitality\Domain\Entities;

final readonly class Property
{
    public function __construct(
        public string $id,
        public string $accountId,
        public string $companyId,
        public string $code,
        public string $name,
        public string $timezone = 'Europe/Moscow',
        public string $checkinTime = '14:00:00',
        public string $checkoutTime = '12:00:00',
        public string $currency = 'RUB',
    ) {}
}
