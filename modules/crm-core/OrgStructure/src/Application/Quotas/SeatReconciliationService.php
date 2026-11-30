<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Application\Quotas;

use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgTransactionPort;
use FlexCrm\Modules\OrgStructure\Infrastructure\Persistence\PgConnectionResolver;
use Illuminate\Database\QueryException;

final readonly class SeatReconciliationService
{
    public function __construct(private OrgTransactionPort $transactions, private PgConnectionResolver $connections) {}

    public static function lockKey(string $account): string
    {
        return 'org:member-removal:'.$account;
    }

    public function exchange(string $account, string $freeze, string $activate): int
    {
        if ($freeze === $activate || preg_match(WireContext::UUID_V7, $freeze) !== 1 || preg_match(WireContext::UUID_V7, $activate) !== 1) {
            throw new WireError('validation_failed', 422, 'Select two distinct members for the seat exchange.');
        }

        try {
            return $this->transactions->run(function () use ($account, $freeze, $activate): int {
                $scope = $this->transactions->scope();
                if ($scope->accountId !== $account || !in_array($scope->scopeMode, [ScopeMode::Scoped, ScopeMode::HoldingAll], true)
                    || $scope->activeRoleSlug !== 'company_owner') {
                    throw new WireError('tenant_scope_mismatch', 403, 'Seat exchange requires verified account-owner authority.');
                }

                return (int) $this->connections->connection()->scalar(
                    'SELECT org.exchange_quota_seats_v1(?::uuid, ?::uuid)', [$freeze, $activate], useReadPdo: false,
                );
            });
        } catch (QueryException $error) {
            throw match ($error->errorInfo[0] ?? null) {
                '55P03' => new WireError('command_in_progress', 409, 'Seat reconciliation is already in progress.', true, 1),
                '42501' => new WireError('tenant_scope_mismatch', 403, 'Seat exchange requires an active account owner.'),
                'P0001' => new WireError('invalid_seat_exchange', 409, 'The selected members cannot exchange seats.'),
                default => $error,
            };
        }
    }
}
