<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Application;

use FlexCrm\Modules\AccessControl\Application\Actions\InspectActiveRoleAction;
use FlexCrm\Modules\AccessControl\Application\Actions\SwitchActiveRoleAction;
use FlexCrm\Modules\AccessControl\Application\Services\ActiveRoleSelectionPolicy;

final readonly class ActiveRoleSwitchService
{
    public const array CONSUMERS = ['comms', 'files', 'ai'];

    public function __construct(
        private InspectActiveRoleAction $inspectRole,
        private SwitchActiveRoleAction $switchRole,
    ) {}

    public function inspect(string $account, string $company, string $actor, string $sessionKey): array
    {
        return $this->inspectRole->execute($account, $company, $actor, $sessionKey);
    }

    public static function selection(?object $session, array $roles): array
    {
        return ActiveRoleSelectionPolicy::selection($session, $roles);
    }

    public function switch(
        string $account,
        string $company,
        string $actor,
        string $sessionKey,
        string $roleId,
        string $key,
        ?string $traceparent,
        bool $initial = false,
        ?string $expectedRole = null,
    ): array {
        return $this->switchRole->execute(
            $account,
            $company,
            $actor,
            $sessionKey,
            $roleId,
            $key,
            $traceparent,
            $initial,
            $expectedRole,
        );
    }

    public static function newTraceparent(): string
    {
        return ActiveRoleSelectionPolicy::newTraceparent();
    }

    public static function capabilitiesHash(string $company, string $role, int $revision, int $policyEpoch): string
    {
        return ActiveRoleSelectionPolicy::capabilitiesHash($company, $role, $revision, $policyEpoch);
    }
}
