<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Infrastructure\Outbox;

use DateTimeImmutable;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Outbox\Writer\OutboxWriter;
use Illuminate\Database\ConnectionInterface;
use LogicException;

/** Publishes a bounded batch of initial directory intents in the verified CRM worker transaction. */
final readonly class InitialFilesDirectoryPublisher
{
    public const string EVENT = 'org.files_directory.initialized.v1';
    public const string CONSUMER = 'files.initial_directory';

    public function __construct(private OutboxWriter $writer = new OutboxWriter('integration', rejectFloats: true)) {}

    public function publish(ConnectionInterface $db, ScopeContext $scope): int
    {
        if ($db->transactionLevel() !== 1 || $db->scalar('SELECT current_user', [], false) !== 'crm_core_worker'
            || $scope->scopeMode !== ScopeMode::Scoped || $scope->scopeId === null || $scope->binding === null
            || !$scope->verifyBinding || $scope->visibleScopeIds !== [$scope->scopeId]) {
            throw new LogicException('Initial directory publication requires a verified company worker transaction.');
        }
        $intents = $db->table('org.files_directory_intents')
            ->where('account_id', $scope->accountId)->where('company_id', $scope->scopeId)
            ->whereNull('published_at')->whereNull('superseded_at')->orderBy('id')->limit(20)->lock('FOR UPDATE SKIP LOCKED')->get();
        $count = 0;
        foreach ($intents as $intent) {
            if ($intent->incarnation !== $scope->incarnation || $intent->recovery_generation !== $scope->binding->recoveryGeneration) {
                throw new LogicException('Initial directory intent belongs to another tenant generation.');
            }
            $active = $db->selectOne(<<<'SQL'
                SELECT r.id
                  FROM access.acc_user_role_assignments a
                  JOIN access.roles r ON r.id=a.role_id AND r.account_id=?
                  JOIN org.org_company_members m ON m.company_id=a.company_id AND m.user_id=a.principal_id
                  JOIN org.org_users u ON u.id=m.user_id
                  JOIN org.org_companies c ON c.id=m.company_id
                 WHERE a.id=? AND a.company_id=? AND a.principal_type='user' AND a.principal_id=?
                   AND a.role_id=? AND a.revoked_at IS NULL AND (a.expires_at IS NULL OR a.expires_at>clock_timestamp())
                   AND r.slug=? AND r.role_revision=? AND NOT r.is_archived AND r.deleted_at IS NULL
                   AND m.deleted_at IS NULL AND u.status='active' AND u.deleted_at IS NULL
                   AND u.seat_state<>'deactivated' AND c.deleted_at IS NULL
                 FOR SHARE OF a,r,m,u,c NOWAIT
                SQL, [$scope->accountId, $intent->assignment_id, $scope->scopeId, $intent->user_id,
                    $intent->role_id, $intent->role_slug, $intent->role_revision], false);
            if ($active !== null) {
                $event = $this->writer->buildEnvelope(
                    eventId: $intent->id, eventType: self::EVENT, producerCell: 'crm', routingScope: 'intra_account',
                    accountId: $scope->accountId, scopeId: $scope->scopeId, originScopeType: 'company', originScopeId: $scope->scopeId,
                    actorType: 'system', actorId: null, activeRoleId: null,
                    orderingKey: 'files-directory:'.$intent->assignment_id, orderingSeq: 1, revision: (int) $intent->role_revision,
                    traceparent: null, occurredAt: new DateTimeImmutable($intent->occurred_at),
                    payload: ['company_id'=>$intent->company_id, 'user_id'=>$intent->user_id, 'role_id'=>$intent->role_id,
                        'role_slug'=>$intent->role_slug, 'assignment_id'=>$intent->assignment_id, 'role_revision'=>(int) $intent->role_revision,
                        'incarnation'=>$intent->incarnation, 'recovery_generation'=>$intent->recovery_generation],
                );
                $_ = $this->writer->write($db, $event, [self::CONSUMER]);
                ++$count;
            }
            $db->table('org.files_directory_intents')->where('id', $intent->id)->whereNull('published_at')->whereNull('superseded_at')
                ->update([$active === null ? 'superseded_at' : 'published_at' => $db->raw('clock_timestamp()')]);
        }
        return $count;
    }
}
