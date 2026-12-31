<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering\Infrastructure\Repositories;

use Closure;
use Brick\Math\BigInteger;
use FlexCMS\Kernel\Database\StateMachineSqlGuard;
use FlexCMS\Kernel\Identifiers\UuidV7;
use FlexCMS\Outbox\Writer\OutboxWriter;
use FlexCMS\Wire\Client\WireDeadlineBudget;
use FlexCrm\Modules\AiMetering\Application\Ports\MeteringLedger;
use FlexCrm\Modules\AiMetering\Domain\Problems\AiMeteringProblems;
use FlexCrm\Modules\AiMetering\Domain\MeteringRequest;
use FlexCrm\Modules\AiMetering\Domain\MeteringScope;
use FlexCrm\Modules\AiMetering\Domain\ProviderReceipt;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\Query\Builder;
use stdClass;

final readonly class PostgresMeteringLedger implements MeteringLedger
{
    private const array UNRESOLVED = ['unknown', 'abandoned_unknown', 'settle_pending', 'overdraft_pending'];

    public function __construct(
        private MeteringDatabase $database,
        private StateMachineSqlGuard $guard,
    ) {}

    public function assertOutsideTransaction(): void
    {
        $this->database->assertOutsideTransaction();
    }

    public function assertBinding(MeteringScope $scope): void
    {
        $db = $this->database->connection();
        $query = $db->table('provisioning.cp_control_routes as r')->useWritePdo()
            ->join('provisioning.cp_accounts as a', 'a.id', '=', 'r.account_id')
            ->where('r.account_id', $scope->account)->where('r.incarnation', $scope->incarnation)
            ->where('r.route_state', 'active')->whereNull('a.deleted_at');
        if ($db->transactionLevel() > 0) {
            $query->lock('for share of r nowait');
        }
        if ($query->first(['a.id']) === null) {
            throw AiMeteringProblems::invalidTenantBinding();
        }
    }

    public function transaction(MeteringScope $scope, string $attempt, ?WireDeadlineBudget $deadline, Closure $work): mixed
    {
        $this->database->assertOutsideTransaction();
        $db = $this->database->connection();

        return $db->transaction(function () use ($db, $scope, $attempt, $deadline, $work): mixed {
            $ms = min(2000, $deadline?->statementTimeoutMs() ?? 2000);
            $db->selectOne("SELECT pg_catalog.set_config('lock_timeout', ?, true),
                pg_catalog.set_config('statement_timeout', ?, true)", [$ms.'ms', ($deadline?->statementTimeoutMs() ?? 5000).'ms'], false);
            if ($db->scalar('SELECT pg_catalog.pg_try_advisory_xact_lock(pg_catalog.hashtextextended(?, 73141))', [$attempt], false) !== true) {
                throw AiMeteringProblems::commandInProgress('The AI metering attempt is in progress.');
            }
            if ($deadline !== null) {
                $this->assertBinding($scope);
            }
            $this->policy($scope);
            $result = $work();
            $deadline?->statementTimeoutMs();

            return $result;
        });
    }

    public function record(MeteringScope $scope, string $attempt, ?string $reservation = null): ?stdClass
    {
        $query = $this->table('cllm_metering_records')->where([
            'attempt_key' => $attempt, 'account_id' => $scope->account,
            'company_id' => $scope->company, 'incarnation' => $scope->incarnation,
        ]);
        if ($reservation !== null) {
            $query->where('tariffler_reservation_id', $reservation);
        }
        $row = $query->first();
        if ($row === null && $reservation === null) {
            return null;
        }
        if ($row === null) {
            throw AiMeteringProblems::reservationUnavailable();
        }

        return $row;
    }

    public function start(MeteringScope $scope, string $attempt): stdClass
    {
        $inserted = $this->table('cllm_metering_records')->insertOrIgnore([
            'account_id' => $scope->account, 'company_id' => $scope->company, 'incarnation' => $scope->incarnation,
            'attempt_key' => $attempt, 'state' => 'reserve_pending',
        ]);

        if ($inserted !== 1) {
            throw AiMeteringProblems::conflict();
        }

        return $this->record($scope, $attempt) ?? throw AiMeteringProblems::unavailable();
    }

    public function update(stdClass $record, string $state, array $fields = []): void
    {
        $db = $this->writeTransaction();
        $builder = $db->table('ai_metering.cllm_metering_records')->useWritePdo()->where([
            'id' => $record->id, 'state' => $record->state, 'dispatch_fence' => $record->dispatch_fence,
            'account_id' => $record->account_id, 'company_id' => $record->company_id, 'incarnation' => $record->incarnation,
            'attempt_key' => $record->attempt_key, 'tariffler_reservation_id' => $record->tariffler_reservation_id,
        ]);
        $changes = ['state' => $state, 'updated_at' => $db->raw('pg_catalog.clock_timestamp()')] + $fields;
        $changed = $this->guard->runGuarded(
            'ai_metering.record', ['ai_metering.cllm_metering_records'],
            static fn () => $builder->update($changes), $db,
        );
        if ($changed !== 1) {
            throw AiMeteringProblems::conflict();
        }
        $delta = (int) in_array($state, self::UNRESOLVED, true) - (int) in_array($record->state, self::UNRESOLVED, true);
        if ($delta !== 0) {
            $counted = $db->table('ai_metering.cllm_policy_accounts')->useWritePdo()->where('account_id', $record->account_id)
                ->increment('open_unknown_count', $delta);
            if ($counted !== 1) {
                throw AiMeteringProblems::conflict();
            }
        }
    }

    public function policy(MeteringScope $scope): stdClass
    {
        $policies = $this->table('cllm_policy_accounts')->where('account_id', $scope->account);
        if ($this->database->connection()->transactionLevel() === 0) {
            return $policies->first() ?? (object) ['overdraft_enabled' => false, 'open_unknown_count' => 0, 'max_unknown_in_flight' => 5];
        }
        $this->table('cllm_policy_accounts')->insertOrIgnore(['account_id' => $scope->account]);

        return $policies->lockForUpdate()->first() ?? throw AiMeteringProblems::unavailable();
    }

    public function route(MeteringScope $scope): stdClass
    {
        $row = $this->table('cp_ai_budget_routes')->where('account_id', $scope->account)
            ->where(fn (Builder $q) => $q->where('company_id', $scope->company)->orWhereNull('company_id'))
            ->orderByRaw('company_id IS NULL')->first();
        if ($row === null || $row->is_active !== true) {
            throw AiMeteringProblems::exhausted();
        }

        return $row;
    }

    public function monthlyUsage(string $route, ?string $exclude = null, ?string $admittedAt = null): array
    {
        $db = $this->database->connection();
        $row = $db->selectOne(self::monthlyUsageSql(), [$route, $admittedAt, $admittedAt, $exclude], false);

        return ['committed' => $row->committed, 'held' => $row->held];
    }

    public static function monthlyUsageSql(): string
    {
        $committed = self::sqlStateList(['settled', 'settled_conservative', 'reconciled_overdraft']);
        $held = self::sqlStateList([
            'reserve_pending', 'reserved', 'dispatching', 'settle_pending', 'overdraft_pending',
            'release_pending', 'refund_pending', 'unknown', 'abandoned_unknown',
        ]);

        return <<<SQL
            SELECT COALESCE(sum(CASE WHEN m.state IN ({$committed})
                THEN COALESCE((refund.result_json->>'billable_credits_minor')::numeric, m.billable_credits_minor)
                ELSE 0 END), 0)::text AS committed,
                COALESCE(sum(CASE WHEN m.state IN ({$held}) THEN r.pending_credits_minor
                    ELSE 0 END), 0)::text AS held
            FROM ai_metering.cllm_external_effect_intents AS r
            JOIN ai_metering.cllm_metering_records AS m ON m.id = r.metering_record_id
            LEFT JOIN ai_metering.cllm_external_effect_intents AS refund
                ON refund.metering_record_id = m.id AND refund.effect_kind = 'refund' AND refund.state = 'succeeded'
            WHERE r.effect_kind = 'reserve' AND r.request_json->>'route_id' = ?
                AND m.created_at >= pg_catalog.date_trunc('month', COALESCE(?::timestamptz, pg_catalog.statement_timestamp()), 'UTC')
                AND m.created_at < ((pg_catalog.date_trunc('month', COALESCE(?::timestamptz, pg_catalog.statement_timestamp()), 'UTC')
                    AT TIME ZONE 'UTC') + interval '1 month') AT TIME ZONE 'UTC'
                AND m.id IS DISTINCT FROM ?::uuid
            SQL;
    }

    /** @param list<string> $states */
    private static function sqlStateList(array $states): string
    {
        return "'".implode("', '", $states)."'";
    }

    public function publishCreditThresholds(stdClass $record, string $route, string $cap, string $credits): void
    {
        $prior = BigInteger::of($this->monthlyUsage($route, $record->id, $record->created_at)['committed'])->multipliedBy(100);
        $next = $prior->plus(BigInteger::of($credits)->multipliedBy(100));
        $capAmount = BigInteger::of($cap);
        $writer = new OutboxWriter(schema: 'cp_integration');
        $sequence = 0;
        foreach ([80 => 'threshold_80', 95 => 'threshold_95', 100 => 'exhausted'] as $percent => $suffix) {
            $threshold = $capAmount->multipliedBy($percent);
            if ($prior->isLessThan($threshold) && $next->isGreaterThanOrEqualTo($threshold)) {
                $event = $writer->buildEnvelope(
                    eventId: UuidV7::generate(), eventType: 'metering.credits.'.$suffix, producerCell: 'central',
                    routingScope: 'cross_plane', accountId: $record->account_id, scopeId: null, originScopeType: 'control_plane',
                    originScopeId: $record->id, actorType: 'system', actorId: null, activeRoleId: null,
                    orderingKey: 'ai-metering:'.$record->id, orderingSeq: ++$sequence, revision: 1, traceparent: null,
                    payload: [
                        'budget_route_id' => $route, 'company_id' => $record->company_id, 'monthly_credit_cap' => $cap,
                        'consumed_credits_minor' => (string) $next->quotient(100),
                    ],
                );
                $published = $writer->write($this->database->connection(), $event);
                if ($published->eventId !== $event->eventId) {
                    throw AiMeteringProblems::unavailable();
                }
            }
        }
    }

    public function intent(stdClass $record, string $kind, ?MeteringRequest $request = null): ?stdClass
    {
        $query = $this->table('cllm_external_effect_intents')->where('metering_record_id', $record->id)->where('effect_kind', $kind);
        if ($kind === 'renew') {
            $query->where('wire_effect_key', $this->wireEffectKey($request, $kind) ?? throw AiMeteringProblems::conflict());
        }
        $row = $query->first();
        if ($row !== null) {
            $row->request = json_decode($row->request_json, true, flags: JSON_THROW_ON_ERROR);
            $row->result = $row->result_json === null ? null : json_decode($row->result_json, true, flags: JSON_THROW_ON_ERROR);
        }

        return $row;
    }

    public function prepare(stdClass $record, MeteringRequest $request, string $kind, array $data = [], string $credits = '0'): stdClass
    {
        $wireKey = $this->wireEffectKey($request, $kind);
        $intent = $this->intent($record, $kind, $request);
        if ($intent === null) {
            $this->table('cllm_external_effect_intents')->insertOrIgnore([
                'metering_record_id' => $record->id, 'effect_kind' => $kind,
                'external_effect_key' => $kind === 'renew' ? $wireKey : $request->scope->effectKey($record->attempt_key, $kind),
                'wire_effect_key' => $wireKey,
                'pending_credits_minor' => $credits, 'state' => 'pending', 'request_sha256' => $request->digest,
                'request_json' => json_encode((object) $data, JSON_THROW_ON_ERROR),
            ]);
            $intent = $this->intent($record, $kind, $request) ?? throw AiMeteringProblems::conflict();
        }
        if (!hash_equals($intent->request_sha256, $request->digest) || $intent->wire_effect_key !== $wireKey) {
            throw AiMeteringProblems::conflict();
        }

        return $intent;
    }

    private function wireEffectKey(?MeteringRequest $request, string $kind): ?string
    {
        return $request?->idempotencyKey === null ? null : $request->scope->effectKey($request->idempotencyKey, 'wire:'.$kind);
    }

    public function finish(stdClass $intent, array $result, bool $succeeded = true): void
    {
        $db = $this->writeTransaction();
        $builder = $db->table('ai_metering.cllm_external_effect_intents')->useWritePdo()->where([
            'id' => $intent->id, 'state' => 'pending', 'metering_record_id' => $intent->metering_record_id,
            'effect_kind' => $intent->effect_kind, 'external_effect_key' => $intent->external_effect_key,
            'wire_effect_key' => $intent->wire_effect_key, 'request_sha256' => $intent->request_sha256,
        ]);
        $changes = [
            'state' => $succeeded ? 'succeeded' : 'failed', 'result_json' => json_encode($result, JSON_THROW_ON_ERROR),
            'updated_at' => $db->raw('pg_catalog.clock_timestamp()'),
        ];
        $changed = $this->guard->runGuarded(
            'ai_metering.intent', ['ai_metering.cllm_external_effect_intents'],
            static fn () => $builder->update($changes), $db,
        );
        if ($changed !== 1) {
            throw AiMeteringProblems::conflict();
        }
    }

    public function pinReceipt(stdClass $record, ProviderReceipt $receipt): void
    {
        $receipts = $this->table('cllm_usage_receipts');
        $receipts->insertOrIgnore([
            'metering_record_id' => $record->id, 'physical_call_id' => $receipt->physicalCall,
            'receipt_sha256' => $receipt->digest, 'payload_json' => $receipt->canonical,
        ]);
        $stored = $receipts->where('metering_record_id', $record->id)->first();
        if ($stored === null || $stored->physical_call_id !== $receipt->physicalCall || $stored->receipt_sha256 !== $receipt->digest) {
            throw AiMeteringProblems::conflict();
        }
    }

    public function expired(int $limit): array
    {
        return $this->table('cllm_metering_records as m')
            ->join('entitlements.trf_reservations as r', 'r.id', '=', 'm.tariffler_reservation_id')
            ->where(function (Builder $query): void {
                $query->where(function (Builder $q): void {
                    $q->whereIn('m.state', ['reserved', 'dispatching', 'unknown', 'release_pending'])
                        ->where(function (Builder $q): void {
                            $q->whereIn('r.state', ['pending_reconciliation', 'released', 'expired'])
                                ->orWhere(fn (Builder $q) => $q->whereIn('r.state', ['held', 'dispatching'])
                                    ->whereRaw('r.lease_until <= pg_catalog.statement_timestamp()'));
                        })->whereRaw("NOT (m.state IN ('unknown', 'release_pending') AND r.state = 'pending_reconciliation')");
                })->orWhere(fn (Builder $q) => $q->whereIn('m.state', ['settle_pending', 'overdraft_pending'])
                    ->where('r.state', 'dispatching')->whereRaw('r.lease_until <= pg_catalog.statement_timestamp()'));
            })
            ->orderBy('r.lease_until')->orderBy('r.id')->limit($limit)->get(['m.*'])->all();
    }

    private function writeTransaction(): PostgresConnection
    {
        $db = $this->database->connection();
        if ($db->transactionLevel() < 1) {
            throw AiMeteringProblems::unavailable();
        }

        return $db;
    }

    private function table(string $name): Builder
    {
        return $this->database->connection()->table('ai_metering.'.$name)->useWritePdo();
    }
}
