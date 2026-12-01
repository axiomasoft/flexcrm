<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Contracts;

interface DocxExchangePort
{
    /** @return array<string, mixed> TipTap document */
    public function import(string $job, string $bytes): array;

    /** @param array<string, mixed> $document TipTap document */
    public function export(string $job, array $document): string;
}
