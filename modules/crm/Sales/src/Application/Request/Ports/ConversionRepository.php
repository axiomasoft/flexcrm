<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Request\Ports;

interface ConversionRepository
{
    public function acquireLock(string $namespace, string $key): void;

    public function linkContact(string $companyId, string $counterpartyId, string $contactId): void;

    public function linkDealContact(string $companyId, string $dealId, string $contactId): void;
}
