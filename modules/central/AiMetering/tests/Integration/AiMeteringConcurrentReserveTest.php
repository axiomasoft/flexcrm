<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering\Tests\Integration;

use ControLLM\Catalog\Ed25519SnapshotSigner;
use ControLLM\Contracts\Data\RateCardEntry;
use ControLLM\Contracts\Data\RateCardSnapshot;
use ControLLM\Tariffler\AiCreditsMeterDefinition;
use DateTimeImmutable;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\Entitlements\Application\TariffCatalogSeeder;
use Illuminate\Database\PostgresConnection;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\HandleExceptions;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tariffler\Core\Catalog\AssignPlan;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Core\Enums\FundingMode;
use Tariffler\Core\Storage\CommandJournal;
use Tariffler\Quotas\Enums\PoolMode;
use Tariffler\Quotas\Funding\ConfigureFunding;
use Tariffler\Quotas\Funding\FundingCalendar;
use Tariffler\Quotas\Funding\GrantLedger;

#[Group('pg-integration')]
final class AiMeteringConcurrentReserveTest extends TestCase
{
    public function test_twenty_independent_runtime_sessions_reserve_without_a_deadlock(): void
    {
        require_once __DIR__.'/AiMeteringPostgresFixture.php';
        $fixture = new AiMeteringPostgresFixture();
        try {
            [$app, $db] = $fixture->boot();
            $funding = $this->seedFunding($app, $db);
            $key = $this->seedRateCard($app->make('db')->connection('control_plane'));
            $workers = [];
            try {
                for ($number = 0; $number < 20; $number++) {
                    $process = proc_open([PHP_BINARY, __DIR__.'/reserve-worker.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
                    self::assertIsResource($process);
                    $workers[] = [$process, $pipes];
                }
                foreach ($workers as $number => [$process, $pipes]) {
                    fwrite($pipes[0], json_encode([
                        'database' => $db->getDatabaseName(), 'account' => $funding['account'], 'company' => $funding['company'],
                        'meter' => $funding['meter'], 'rate_card_key' => $key, 'attempt' => 'p71-concurrent-'.$number,
                    ], JSON_THROW_ON_ERROR));
                    fclose($pipes[0]);
                }
                $reservations = $sessionIds = [];
                foreach ($workers as [$process, $pipes]) {
                    stream_set_timeout($pipes[1], 45);
                    $output = stream_get_contents($pipes[1]);
                    $error = stream_get_contents($pipes[2]);
                    $result = json_decode($output, true);
                    self::assertIsArray($result, $error);
                    self::assertArrayNotHasKey('failure', $result, $output);
                    $sessionIds[] = $result['pid'];
                    $reservations[] = $result['reservation_id'];
                }
            } finally {
                foreach ($workers as [$process, $pipes]) {
                    foreach ($pipes as $pipe) {
                        if (is_resource($pipe)) {
                            fclose($pipe);
                        }
                    }
                    proc_close($process);
                }
            }
            self::assertCount(20, array_unique($sessionIds));
            self::assertCount(20, array_unique($reservations));
            self::assertSame(20, $db->table('ai_metering.cllm_metering_records')->where('state', 'reserved')->count());
            self::assertSame('4000', (string) $db->table('entitlements.trf_pool_balances')->where('pool_id', $funding['pool'])->value('held'));
        } finally {
            try {
                $fixture->close();
            } finally {
                HandleExceptions::flushState($this);
            }
        }
    }

    /** @return array{account: string, company: string, meter: string, pool: string} */
    private function seedFunding(Application $app, PostgresConnection $db): array
    {
        $versions = $app->make(TariffCatalogSeeder::class)->seed();
        $space = $app['config']->get('tariffler.space_id');
        $account = new Ref('flexcrm', 'account', (string) Str::uuid7());
        $company = (string) Str::uuid7();
        $service = new Ref('flexcrm', 'service', 'provisioning');
        $evidence = new Ref('flexcrm', 'evidence', 'p71-concurrency');
        $basis = new Ref('flexcrm', 'billing_basis', 'p71-included');
        $from = CommandJournal::now($db)->modify('-1 hour');
        $proof = static function (string $action, string $resource, string $key, array $input) use ($service, $space): AdminProof {
            $digest = AdminProof::digest($service, $service, $space, $action, $resource, $key, 0, $input);

            return new AdminProof($service, $service, $space, $action, $resource, $key, $digest, new DateTimeImmutable('+2 minutes'));
        };
        $assignment = $app->make(AssignPlan::class)->assign(
            $space, 'base:plan', $versions['solo'], $account, $from, null, 0, 'p71-plan',
            $proof(AssignPlan::ACTION, 'base:plan', 'p71-plan', AssignPlan::input($versions['solo'], $account, $from, null, $evidence,
                slot: 'base:plan', fundingMode: FundingMode::Direct, includedBasis: $basis)),
            $evidence, slot: 'base:plan', fundingMode: FundingMode::Direct, includedBasis: $basis,
        );
        self::assertSame(CommandResultCode::Succeeded, $assignment->resultCode);

        $funding = $app->make(ConfigureFunding::class);
        $definition = $app->make(AiCreditsMeterDefinition::class);
        $meter = $funding->registerMeter(
            $proof(ConfigureFunding::REGISTER_METER, 'ai.credits', 'p71-meter', ConfigureFunding::meterInput('1', $definition)),
            '1', $definition,
        );
        self::assertSame(CommandResultCode::Succeeded, $meter->resultCode);
        $args = [$account, $meter->resultRef, PoolMode::FiniteGrants, new FundingCalendar(new Ref('flexcrm', 'calendar', 'p71-utc'), '1', 'UTC')];
        $pool = $funding->registerPool($proof(ConfigureFunding::REGISTER_POOL, 'p71-pool', 'p71-pool', ConfigureFunding::poolInput(...$args)), ...$args);
        self::assertSame(CommandResultCode::Succeeded, $pool->resultCode);
        $issue = ['initial', $account, '1', '100000', $from, null, $evidence];
        $grant = $app->make(GrantLedger::class)->issueGrant(
            $proof(GrantLedger::ISSUE_GRANT, $pool->resultRef, 'p71-issue', GrantLedger::issueInput(...$issue)), ...$issue,
        );
        self::assertSame(CommandResultCode::Succeeded, $grant->resultCode);
        $args = [$assignment->resultRef, $basis, 'direct', $account, $meter->resultRef, $pool->resultRef, $from];
        $binding = $funding->bindPool($proof(ConfigureFunding::BIND_POOL, 'p71-binding', 'p71-bind', ConfigureFunding::bindingInput(...$args)), 0, ...$args);
        self::assertSame(CommandResultCode::Succeeded, $binding->resultCode);
        $db->table('entitlements.trf_stream_windows')->insert([
            'space_id' => $space, 'id' => (string) Str::uuid7(), 'export_partition' => 'p71',
            'period_ref' => 'p71-month', 'starts_at' => $from, 'ends_at' => $from->modify('+1 day'),
            'basis_refs' => CanonicalJson::encode([$basis]),
        ]);
        $head = [
            'space_id' => $space, 'authority_ref' => (new Ref('flexcrm', 'authority', 'global_identity'))->key(),
            'stream_scope_ref' => $account->key(), 'epoch' => 1, 'observed_through' => 1,
            'stream_gap' => false, 'blocked' => false, 'proof_policy_version' => '1',
        ];
        $app['db']->connection('p71_maintenance')->table('entitlements.trf_authority_heads')->insert([
            $head + ['head_kind' => 'stream', 'scope_key' => '*'],
            $head + ['head_kind' => 'subject', 'scope_key' => $service->key()],
        ]);
        $db->table('provisioning.cp_accounts')->insert([
            'id' => $account->externalId, 'slug' => 'p71-test', 'signup_key' => 'p71-test', 'tenant_resource_ref' => 'p71-test',
            'owner_identity_id' => (string) Str::uuid7(), 'org_mode' => 'single', 'base_plan_version' => $versions['solo'], 'status' => 'active',
        ]);
        $db->table('provisioning.cp_control_routes')->insert([
            'account_id' => $account->externalId, 'cluster_id' => (string) Str::uuid7(), 'database_name' => 'acc_'.bin2hex(random_bytes(8)),
            'incarnation' => 'p71', 'route_revision' => '1', 'recovery_generation' => bin2hex(random_bytes(16)), 'route_state' => 'active',
            'pooler_dsn_ref' => 'p71-test', 'direct_dsn_ref' => 'p71-test',
        ]);
        $app['db']->connection('control_plane')->transaction(function (PostgresConnection $owner) use ($account, $company, $pool): void {
            $owner->statement('SET LOCAL ROLE cp_owner');
            $owner->table('ai_metering.cp_ai_budget_routes')->insert([
                'account_id' => $account->externalId, 'company_id' => $company, 'tariffler_pool_id' => $pool->resultRef,
            ]);
        });

        return ['account' => $account->externalId, 'company' => $company, 'meter' => $meter->resultRef, 'pool' => $pool->resultRef];
    }

    private function seedRateCard(PostgresConnection $db): string
    {
        $now = CommandJournal::now($db);
        $keys = sodium_crypto_sign_keypair();
        $card = (new Ed25519SnapshotSigner())->sign(new RateCardSnapshot(
            'p71-card', 'central', 'p71-key', $now->modify('-1 hour'), $now->modify('+1 hour'),
            [new RateCardEntry('provider', 'model', textInputMicrosPerMillion: 1_000_000, textOutputMicrosPerMillion: 1_000_000)],
        ), base64_encode(sodium_crypto_sign_secretkey($keys)));
        $db->transaction(function () use ($db, $card): void {
            $db->statement('SET LOCAL ROLE cp_owner');
            $db->table('ai_metering.cllm_rate_cards')->insert([
                'provider_model_key' => 'provider:model',
                'valid_period' => '['.$card->validFrom->format('Y-m-d H:i:s.uP').','.$card->validUntil->format('Y-m-d H:i:s.uP').')',
                'input_micros_per_1m' => 1_000_000, 'output_micros_per_1m' => 1_000_000, 'reasoning_micros_per_1m' => 0,
                'payload_jcs' => (new JcsCanonicalizer())->canonicalize(json_encode($card->unsignedPayload(), JSON_THROW_ON_ERROR), true),
                'ed25519_sig' => bin2hex(base64_decode($card->signature, true)), 'signing_key_id' => $card->keyId,
            ]);
        });

        return base64_encode(sodium_crypto_sign_publickey($keys));
    }
}
