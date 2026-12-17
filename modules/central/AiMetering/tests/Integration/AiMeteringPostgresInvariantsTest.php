<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering\Tests\Integration;

use FlexChassis\Kernel\Database\DirectStateMutationException;
use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexCrm\Modules\AiMetering\Domain\MeteringRequest;
use FlexCrm\Modules\AiMetering\Domain\MeteringScope;
use FlexCrm\Modules\AiMetering\Domain\Problems\AiMeteringProblems;
use FlexCrm\Modules\AiMetering\Infrastructure\Repositories\PostgresMeteringLedger;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Bootstrap\HandleExceptions;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use stdClass;

#[Group('pg-integration')]
final class AiMeteringPostgresInvariantsTest extends TestCase
{
    public function test_host_migration_owns_six_tables_and_enforces_rate_windows_and_terminal_states(): void
    {
        require_once __DIR__.'/AiMeteringPostgresFixture.php';
        $fixture = new AiMeteringPostgresFixture();
        try {
            [$app, $db] = $fixture->boot();
            self::assertEqualsCanonicalizing([
                'cllm_rate_cards', 'cllm_metering_records', 'cllm_external_effect_intents',
                'cllm_policy_accounts', 'cllm_usage_receipts', 'cp_ai_budget_routes',
            ], $db->table('pg_catalog.pg_tables')->where('schemaname', 'ai_metering')->pluck('tablename')->all());

            $guard = $app->make(StateMachineSqlGuard::class);
            self::assertSame('cp_worker', $db->scalar('SELECT session_user', [], false));
            $records = $db->table('ai_metering.cllm_metering_records');
            foreach (['reserve_denied', 'settled', 'settled_conservative', 'reconciled_overdraft', 'platform_absorbed', 'released'] as $state) {
                $id = $records->insertGetId([
                    'account_id' => (string) Str::uuid7(), 'company_id' => (string) Str::uuid7(), 'incarnation' => 'test',
                    'attempt_key' => 'fsm-'.$state, 'state' => $state,
                ]);
                $write = static fn () => $db->table('ai_metering.cllm_metering_records')->where('id', $id)
                    ->update(['state' => 'platform_absorbed', 'completion_tokens' => 1]);
                try {
                    $write();
                    self::fail('A direct state change reached PostgreSQL.');
                } catch (DirectStateMutationException $failure) {
                    self::assertStringContainsString('cllm_metering_records.state', $failure->getMessage());
                }
                $this->sqlState('42501', static fn () => $db->transaction(static fn () => $guard->runGuarded(
                    'ai_metering.terminal_test', ['ai_metering.cllm_metering_records'], $write, $db,
                )));
                self::assertFalse($db->getPdo()->inTransaction());
                self::assertFalse($guard->isActive($db));
                self::assertSame('', (string) $db->scalar("SELECT current_setting('chassis.fsm_guard_token', true)", [], false));
                self::assertSame($state, $db->table('ai_metering.cllm_metering_records')->where('id', $id)->value('state'));
            }

            $this->assertRateWindows($app->make('db')->connection('control_plane'));
        } finally {
            try {
                $fixture->close();
            } finally {
                HandleExceptions::flushState($this);
            }
        }
    }

    public function test_record_and_intent_guards_are_separate_and_conflicts_rollback_the_counter(): void
    {
        require_once __DIR__.'/AiMeteringPostgresFixture.php';
        $fixture = new AiMeteringPostgresFixture();
        try {
            [$app] = $fixture->boot();
            $db = $fixture->useWorkerConnection($app);
            $ledger = $app->make(PostgresMeteringLedger::class);
            $guard = $app->make(StateMachineSqlGuard::class);
            $scope = new MeteringScope((string) Str::uuid7(), (string) Str::uuid7(), 'p71');
            $attempt = 'capture-cas';
            $request = new MeteringRequest($scope, hash('sha256', $attempt), WireDeadlineBudget::start(5_000), [], $attempt);
            $db->table('ai_metering.cllm_metering_records')->insert([
                'account_id' => $scope->account, 'company_id' => $scope->company, 'incarnation' => $scope->incarnation,
                'attempt_key' => $attempt, 'state' => 'dispatching',
            ]);
            $record = $ledger->record($scope, $attempt);
            $intent = $db->transaction(static function () use ($ledger, $record, $request, $scope): stdClass {
                $ledger->policy($scope);

                return $ledger->prepare($record, $request, 'capture');
            });

            $db->beforeExecuting(static function (string $sql) use ($db, $guard): void {
                if (str_starts_with($sql, 'update "ai_metering"."cllm_policy_accounts"')) {
                    self::assertFalse($guard->isActive($db));
                }
                if (str_contains($sql, 'where false')
                    || !preg_match('/^update "ai_metering"\."(cllm_metering_records|cllm_external_effect_intents)" set "state"/', $sql, $match)) {
                    return;
                }
                self::assertTrue($guard->isActive($db));
                self::assertSame($guard->currentToken($db), $db->scalar("SELECT current_setting('chassis.fsm_guard_token')", [], false));
                $other = $match[1] === 'cllm_metering_records' ? 'cllm_external_effect_intents' : 'cllm_metering_records';
                try {
                    $db->table('ai_metering.'.$other)->whereRaw('false')->update(['state' => 'failed']);
                    self::fail('A transition authorized an unrelated state change.');
                } catch (DirectStateMutationException $failure) {
                    self::assertStringContainsString($other.'.state', $failure->getMessage());
                }
            });
            $reject = static function (callable $work, string $code) use ($db, $guard): void {
                try {
                    $work();
                    self::fail('An invalid ledger transition succeeded.');
                } catch (DomainProblem $failure) {
                    self::assertSame($code, $failure->errorCode);
                }
                self::assertFalse($db->getPdo()->inTransaction());
                self::assertFalse($guard->isActive($db));
                self::assertSame('', (string) $db->scalar("SELECT current_setting('chassis.fsm_guard_token', true)", [], false));
            };
            $reject(fn () => $ledger->update($record, 'settle_pending'), AiMeteringProblems::unavailable()->errorCode);
            $reject(fn () => $ledger->finish($intent, []), AiMeteringProblems::unavailable()->errorCode);

            $conflict = AiMeteringProblems::conflict()->errorCode;
            foreach (['dispatch_fence' => 2, 'company_id' => (string) Str::uuid7()] as $column => $value) {
                $stale = clone $record;
                $stale->{$column} = $value;
                $reject(fn () => $db->transaction(fn () => $ledger->update($stale, 'settle_pending')), $conflict);
            }
            $capture = static function (stdClass $effect) use ($db, $ledger, $record): void {
                $db->transaction(static function () use ($ledger, $record, $effect): void {
                    $ledger->update($record, 'settle_pending');
                    $ledger->finish($effect, ['accepted' => true]);
                });
            };
            foreach (['request_sha256', 'wire_effect_key', 'external_effect_key'] as $column) {
                $changed = clone $intent;
                $changed->{$column} = hash('sha256', 'other');
                $reject(fn () => $capture($changed), $conflict);
            }
            self::assertSame('dispatching', $ledger->record($scope, $attempt)->state);
            self::assertSame('pending', $ledger->intent($record, 'capture')->state);
            self::assertSame(0, $ledger->policy($scope)->open_unknown_count);

            $capture($intent);
            $reject(fn () => $capture($intent), $conflict);
            $reject(fn () => $db->transaction(fn () => $ledger->finish($intent, [])), $conflict);
            self::assertSame('settle_pending', $ledger->record($scope, $attempt)->state);
            self::assertSame(['accepted' => true], $ledger->prepare($record, $request, 'capture')->result);
            self::assertSame(1, $ledger->policy($scope)->open_unknown_count);
        } finally {
            try {
                $fixture->close();
            } finally {
                HandleExceptions::flushState($this);
            }
        }
    }

    private function assertRateWindows(PostgresConnection $db): void
    {
        $db->transaction(function () use ($db): void {
            $db->statement('SET LOCAL ROLE cp_owner');
            $cards = $db->table('ai_metering.cllm_rate_cards');
            $base = [
                'provider_model_key' => 'provider:model', 'input_micros_per_1m' => 1, 'output_micros_per_1m' => 2,
                'reasoning_micros_per_1m' => 3, 'payload_jcs' => '{}', 'ed25519_sig' => str_repeat('0', 128), 'signing_key_id' => 'test',
            ];
            $cards->insert($base + ['valid_period' => '[2026-07-01 00:00:00+00,2026-07-02 00:00:00+00)']);
            $cards->insert($base + ['valid_period' => '[2026-07-02 00:00:00+00,2026-07-03 00:00:00+00)']);
            $this->sqlState('23P01', fn () => $db->transaction(fn () => $cards->insert(
                $base + ['valid_period' => '[2026-07-01 12:00:00+00,2026-07-02 12:00:00+00)'],
            )));
        });
    }

    private function sqlState(string $expected, callable $operation): void
    {
        try {
            $operation();
            self::fail('PostgreSQL accepted an invalid metering write.');
        } catch (QueryException $failure) {
            self::assertSame($expected, $failure->errorInfo[0] ?? null);
        }
    }
}
