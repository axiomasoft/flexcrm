<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Domain;

use FlexCrm\Modules\Commerce\Infrastructure\CommercePersistenceErrorMapper;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Commerce\Domain\Problems\CommerceProblems;
use FlexCrm\Modules\Commerce\Contracts\CommerceGateway;

final readonly class StoreScopeGuard
{
    public function __construct(private CommerceGateway $commerce) {}

    public function requireStore(string $company, string $store, string $channel): array
    {
        return $this->commerce->findStore($company, $store, $channel) ?? throw CommerceProblems::missing();
    }

    public function requireRecord(array $store, string $kind, string $id, bool $lock = false): array
    {
        return $this->commerce->findRecord($store, $kind, $id, $lock) ?? throw CommerceProblems::missing();
    }
}
