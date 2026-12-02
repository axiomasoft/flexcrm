<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Infrastructure\Repositories;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Notifications\Application\Ports\NotificationEventStore;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * Local Notifications projection of group membership updated via LWW revision
 * from Feed outbox events soc.group.member_{joined,left}.
 */
final readonly class PgGroupMembersRef
{
    public function __construct(
        private DatabaseManager $database,
        private NotificationEventStore $store,
    ) {}

    public function sync(
        ScopeContext $scope,
        string $companyId,
        string $groupId,
        string $userId,
        string $state,
        int $revision,
    ): void {
        if (!in_array($state, ['active', 'left'], true) || $revision < 1) {
            throw new InvalidArgumentException('Invalid group membership reference projection state.');
        }

        $this->store->batch($scope, function () use ($scope, $companyId, $groupId, $userId, $state, $revision): void {
            $this->database->connection('pgsql')->affectingStatement(<<<'SQL'
                INSERT INTO notifications.ntf_group_members_ref
                    (account_id, company_id, group_id, user_id, state, revision, updated_at)
                VALUES (?, ?, ?, ?, ?, ?, pg_catalog.clock_timestamp())
                ON CONFLICT (company_id, group_id, user_id) DO UPDATE
                SET state = EXCLUDED.state,
                    revision = EXCLUDED.revision,
                    updated_at = pg_catalog.clock_timestamp()
                WHERE notifications.ntf_group_members_ref.revision <= EXCLUDED.revision
                SQL, [$scope->accountId, $companyId, $groupId, $userId, $state, $revision]);
        });
    }
}
