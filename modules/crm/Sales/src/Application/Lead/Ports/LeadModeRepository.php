<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Lead\Ports;

interface LeadModeRepository
{
    public function enabled(bool $lock = false): bool;

    public function setEnabled(bool $enabled): void;

    public function countOpenLeads(): int;

    /** @return list<array{id: string, version: int}> */
    public function openLeadBatch(?string $after = null): array;
}
