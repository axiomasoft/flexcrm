<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Application\Actions;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\AccessControl\Application\Ports\ActiveRoleSessionRepositoryPort;
use FlexCrm\Modules\AccessControl\Application\Services\ActiveRoleSelectionPolicy;
use FlexCrm\Modules\OrgStructure\Contracts\HttpProblemException;

final readonly class InspectActiveRoleAction
{
    public function __construct(
        private ScopedDatabasePort $database,
        private ActiveRoleSessionRepositoryPort $sessions,
    ) {}

    public function execute(string $accountId, string $companyId, string $actorId, string $sessionKey): array
    {
        if ($this->database->isActive()) {
            throw new HttpProblemException('transaction_scope_violation', 503);
        }

        return $this->database->run(function () use ($accountId, $companyId, $actorId, $sessionKey): array {
            $db = $this->sessions->assertBoundConnection($accountId, $companyId, $actorId);
            $this->sessions->assertActiveMember($db, $companyId, $actorId, false);
            $session = $this->sessions->findWebSession($db, $sessionKey, $actorId, $companyId, false);
            $roles = $this->sessions->listAssignableRoles($db, $companyId, $actorId, false);

            return [
                'session' => $session,
                'roles' => $roles,
                'state' => ActiveRoleSelectionPolicy::selection($session, $roles),
            ];
        });
    }
}
