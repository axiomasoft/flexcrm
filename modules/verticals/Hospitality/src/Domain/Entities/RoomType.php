<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Hospitality\Domain\Entities;

final readonly class RoomType
{
    public function __construct(
        public string $id,
        public string $accountId,
        public string $companyId,
        public string $propertyId,
        public string $code,
        public string $name,
        public int $baseOccupancy,
        public int $maxOccupancy,
    ) {}
}
