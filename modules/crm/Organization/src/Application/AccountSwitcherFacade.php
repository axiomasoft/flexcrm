<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Application;

use FlexCrm\Modules\Organization\Application\Services\AccountSwitcherService;

final readonly class AccountSwitcherFacade
{
    public function __construct(private AccountSwitcherService $service) {}

    /** @param array<string, string> $headers @return array{accounts: list<array<string, mixed>>} */
    public function accounts(array $headers): array
    {
        return $this->service->accounts($headers);
    }

    /** @param array<string, string> $headers @param array<string, mixed> $input @return array<string, mixed> */
    public function switchAccount(array $headers, string $key, array $input): array
    {
        return $this->service->switchAccount($headers, $key, $input);
    }
}
