<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Domain;

final readonly class CatalogVersion
{
    /** @param array<string, bool|string|null> $terms */
    public function __construct(
        public string $code,
        public string $title,
        public string $slot,
        public ?string $baseCode,
        public array $terms,
    ) {}
}
