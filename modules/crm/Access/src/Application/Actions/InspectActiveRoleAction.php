<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Application\Actions;

use FlexCrm\Modules\Access\Domain\Problems\AccessControlProblems;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\Access\Application\Ports\ActiveRoleSessionRepository;
use FlexCrm\Modules\Access\Application\Services\ActiveRoleSelectionPolicy;

final readonly class InspectActiveRoleAction
{
    public function __construct(
        private ScopedDatabasePort $database,
        private ActiveRoleSessionRepository $sessions,
    ) {}

    public function execute(string $accountId, string $companyId, string $actorId, string $sessionKey): array
    {
        if ($this->database->isActive()) {
            throw AccessControlProblems::fromCode('transaction_scope_violation', 503);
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
