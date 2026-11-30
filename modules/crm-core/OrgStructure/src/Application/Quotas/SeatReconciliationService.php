<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Application\Quotas;

use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgTransactionPort;
use FlexCrm\Modules\OrgStructure\Infrastructure\Persistence\PgConnectionResolver;

final readonly class SeatReconciliationService
{
    public function __construct(private OrgTransactionPort $transactions, private PgConnectionResolver $connections) {}

    public static function lockKey(string $account): string
    {
        return 'org:member-removal:'.$account;
    }

    public function exchange(string $account, string $freeze, string $activate): void
    {
        if ($freeze === $activate || preg_match(WireContext::UUID_V7, $freeze) !== 1 || preg_match(WireContext::UUID_V7, $activate) !== 1) {
            throw new WireError('validation_failed', 422, 'Select two distinct members for the seat exchange.');
        }
        $this->transactions->run(function () use ($account, $freeze, $activate): void {
            $scope = $this->transactions->scope();
            $db = $this->connections->connection();
            if ($scope->accountId !== $account || $scope->scopeMode !== ScopeMode::HoldingAll || $scope->activeRoleSlug !== 'company_owner'
                || $db->getConfig('username') !== 'crm_core_worker') {
                throw new WireError('tenant_scope_mismatch', 403, 'Seat exchange requires verified account-owner authority.');
            }
            if (!$this->transactions->acquireAdvisoryXactLock(self::lockKey($account))) {
                throw new WireError('command_in_progress', 409, 'Seat reconciliation is already in progress.', true, 1);
            }
            if ($scope->actorId === null || !$db->table('org.org_users')->useWritePdo()
                ->where('id', $scope->actorId)->where('status', 'active')->where('is_company_owner', true)
                ->whereNull('deleted_at')->exists()) {
                throw new WireError('tenant_scope_mismatch', 403, 'Seat exchange requires an active account owner.');
            }
            $members = $db->table('org.org_users')->whereIn('id', [$freeze, $activate])
                ->where('status', 'active')->whereNull('deleted_at')->orderBy('id')
                ->lock('for no key update nowait')->get(['id', 'seat_state', 'is_company_owner'])->keyBy('id');
            $current = $members->get($freeze);
            $next = $members->get($activate);
            if ($current === null || $next === null || $current->is_company_owner) {
                throw new WireError('invalid_seat_exchange', 409, 'The selected members cannot exchange seats.');
            }
            if ($current->seat_state === 'frozen_over_quota' && $next->seat_state === 'active') {
                return;
            }
            if ($current->seat_state !== 'active' || $next->seat_state !== 'frozen_over_quota') {
                throw new WireError('invalid_seat_exchange', 409, 'The selected members no longer have the required seat states.');
            }
            $affected = $db->update(<<<'SQL'
                UPDATE org.org_users
                SET seat_state = CASE WHEN id = ?::uuid THEN 'frozen_over_quota' ELSE 'active' END,
                    seat_frozen_at = CASE WHEN id = ?::uuid THEN pg_catalog.clock_timestamp() ELSE NULL END,
                    updated_at = pg_catalog.clock_timestamp(), revocation_epoch = revocation_epoch + 1
                WHERE id IN (?::uuid, ?::uuid)
                SQL, [$freeze, $freeze, $freeze, $activate]);
            if ($affected !== 2) {
                throw new WireError('invalid_seat_exchange', 409, 'Both seat transitions must commit together.');
            }
        });
    }
}
