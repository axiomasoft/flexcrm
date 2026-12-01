<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering\Tests\Integration;

use Illuminate\Database\PostgresConnection;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Bootstrap\HandleExceptions;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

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

            $records = $db->table('ai_metering.cllm_metering_records');
            foreach (['reserve_denied', 'settled', 'settled_conservative', 'reconciled_overdraft', 'platform_absorbed', 'released'] as $state) {
                $id = $records->insertGetId([
                    'account_id' => (string) Str::uuid7(), 'company_id' => (string) Str::uuid7(), 'incarnation' => 'test',
                    'attempt_key' => 'fsm-'.$state, 'state' => $state,
                ]);
                $this->sqlState('42501', fn () => $db->table('ai_metering.cllm_metering_records')->where('id', $id)
                    ->update(['state' => 'platform_absorbed', 'completion_tokens' => 1]));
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
