<?php

declare(strict_types=1);

namespace FlexCrm\ControlPlane\Tests\Feature\Quotas;

use DateTimeImmutable;
use FlexChassis\Outbox\Intent\UuidV7;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Jcs\JcsDigest;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireOperation;
use FlexCrm\ControlPlane\Tests\Feature\Entitlements\EntitlementsDatabaseFixture;
use FlexCrm\Modules\Entitlements\Application\Quotas\FiniteGrantCoordinator;
use FlexCrm\Modules\Entitlements\Application\Quotas\StorageGaugeRecorder;
use FlexCrm\Modules\Entitlements\Application\TariffCatalogSeeder;
use FlexCrm\Modules\Entitlements\Presentation\Wire\QuotasInternalWireController;
use Illuminate\Events\Dispatcher;
use Illuminate\Routing\Router;
use Illuminate\Database\PostgresConnection;
use InvalidArgumentException;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tariffler\Core\Catalog\CatalogRejection;
use Tariffler\Core\Data\CommandReceipt;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Quotas\Data\GaugeSample;
use Tariffler\Quotas\Data\ReservationReceipt;

require_once dirname(__DIR__, 5).'/modules/control-plane/Entitlements/src/Application/Quotas/StorageGaugeRecorder.php';

#[Group('quota-unit')]
final class ClassDStorageGaugeLegalHoldSplitTest extends TestCase
{
    private const string ACCOUNT = '01940000-0000-7000-8000-000000000001';
    private const string WINDOW = '01940000-0000-7000-8000-000000000002';

    public function test_two_series_preserve_their_own_exact_values_and_partitions(): void
    {
        $call = $this->call();
        [$active, $legal] = StorageGaugeRecorder::samples($call);
        self::assertSame('storage.active_bytes', $active->series->type);
        self::assertSame('storage.legal_hold_bytes', $legal->series->type);
        self::assertSame('2147483648', $active->byteLevel);
        self::assertSame('9663676416', $legal->byteLevel);
        self::assertSame('9007199254740993', $active->position->sequence);
        self::assertNotSame($active->position->partition, $legal->position->partition);
        self::assertSame($active->position->digest, StorageGaugeRecorder::samples($call)[0]->position->digest);

        StorageGaugeRecorder::assertUploadWithinLimit($active->byteLevel, '1073741824', '10');
        StorageGaugeRecorder::assertUploadWithinLimit('9663676416', '1073741824', '10');
        $this->expectExceptionObject(new WireError('quota_exceeded', 402, 'The upload would exceed the active storage limit.'));
        StorageGaugeRecorder::assertUploadWithinLimit('10200547328', '1073741824', '10');
    }

    public function test_bytes_remain_exact_above_the_json_integer_range(): void
    {
        StorageGaugeRecorder::assertUploadWithinLimit('9007199254740991', '1', '8388608');
        $this->expectExceptionCode(402);
        StorageGaugeRecorder::assertUploadWithinLimit('9007199254740992', '1', '8388608');
    }

    #[DataProvider('invalidQuantities')]
    public function test_noncanonical_inputs_fail_at_the_storage_boundary(mixed $bad): void
    {
        $this->expectException(InvalidArgumentException::class);
        StorageGaugeRecorder::assertUploadWithinLimit($bad, '1', null);
    }

    public static function invalidQuantities(): iterable
    {
        yield [1.0];
        yield [1];
        yield ['-1'];
        yield ['01'];
        yield ['1.5'];
        yield ['1e3'];
        yield [str_repeat('9', 39)];
    }

    public function test_schema_rejects_non_string_amounts_and_unknown_fields(): void
    {
        $schema = json_decode(file_get_contents(dirname(__DIR__, 5).'/contracts/control-plane/wire/quotas.schema.json'), flags: JSON_THROW_ON_ERROR);
        $validator = new Validator();
        $body = $this->call()->payload();
        self::assertTrue($validator->validate($body, $schema)->isValid());
        $body->active_bytes_str = 2147483648;
        self::assertFalse($validator->validate($body, $schema)->isValid());
        $body->active_bytes_str = '2147483648';
        $body->storage_total = '11811160064';
        self::assertFalse($validator->validate($body, $schema)->isValid());
    }

    public function test_dispatch_requires_a_fresh_tariffler_receipt_and_local_cas(): void
    {
        require_once dirname(__DIR__, 5).'/modules/control-plane/Entitlements/src/Application/Quotas/FiniteGrantCoordinator.php';
        $receipt = static fn (bool $replayed): ReservationReceipt => new ReservationReceipt(new CommandReceipt(
            self::ACCOUNT, new Ref('flexcrm', 'service', 'ai-gateway'), 'authorize_dispatch', 'dispatch-key',
            str_repeat('1', 64), CommandResultCode::Succeeded, $replayed, self::WINDOW, ['state' => 'dispatching'], new DateTimeImmutable(),
        ), committedDispatch: true);

        self::assertTrue(FiniteGrantCoordinator::mayDispatch($receipt(false), true));
        self::assertFalse(FiniteGrantCoordinator::mayDispatch($receipt(false), false));
        self::assertFalse(FiniteGrantCoordinator::mayDispatch($receipt(true), true));
    }

    public function test_quota_routes_match_the_wire_contract(): void
    {
        require_once dirname(__DIR__, 5).'/modules/control-plane/Entitlements/src/Presentation/Wire/QuotasInternalWireController.php';
        $schema = json_decode(file_get_contents(dirname(__DIR__, 5).'/contracts/control-plane/wire/quotas.schema.json'), true, flags: JSON_THROW_ON_ERROR);
        $router = new Router(new Dispatcher());
        QuotasInternalWireController::routes($router);
        $router->getRoutes()->refreshNameLookups();
        self::assertCount(5, $router->getRoutes());
        foreach ($schema['x-operations'] as $name => $operation) {
            $route = $router->getRoutes()->getByName($name);
            self::assertSame(ltrim($operation['path'], '/'), $route?->uri());
            self::assertSame([$operation['method']], $route?->methods());
            self::assertTrue($operation['idempotencyRequired']);
        }
    }

    #[Group('pg-integration')]
    public function test_interrupted_pair_is_repaired_by_replay_with_the_original_payload(): void
    {
        require_once dirname(__DIR__).'/Entitlements/TarifflerSchemaAndS21Test.php';
        $fixture = new EntitlementsDatabaseFixture();
        try {
            [$app, $db] = $fixture->boot();
            $app->make(TariffCatalogSeeder::class)->seed();
            $space = new Ref('tariffler', 'space', $app['config']->get('tariffler.space_id'));
            $call = $this->call();
            [$active, $legal] = StorageGaugeRecorder::samples($call);
            $source = new Ref('flexcrm', 'storage_sampler', self::ACCOUNT);
            $this->seedWindow($db, $space, $source, $active, $legal);
            $recorder = $app->make(StorageGaugeRecorder::class);

            try {
                $recorder->record($space, $this->call());
                self::fail('Recording succeeded without the legal-hold series binding.');
            } catch (CatalogRejection $error) {
                self::assertSame('gauge_series_unavailable', $error->getMessage());
            }
            self::assertSame(1, $db->table('entitlements.trf_gauge_samples')->count());
            try {
                $recorder->record($space, $this->call('9663676417'));
                self::fail('A different sample reused the original pair key.');
            } catch (WireError $error) {
                self::assertSame('idempotency_payload_mismatch', $error->errorCode);
            }

            $this->bind($db, $space, $source, $legal);
            self::assertFalse($recorder->record($space, $this->call()));
            self::assertTrue($recorder->record($space, $this->call()));
            $values = $db->table('entitlements.trf_gauge_samples')->pluck('byte_level', 'series_ref');
            self::assertCount(2, $values);
            self::assertSame('2147483648', (string) $values->get($active->series->key()));
            self::assertSame('9663676416', (string) $values->get($legal->series->key()));
        } finally {
            $fixture->close();
        }
    }

    private function seedWindow(PostgresConnection $db, Ref $space, Ref $source, GaugeSample ...$samples): void
    {
        $basis = new Ref('flexcrm', 'billing_basis', 'storage-test');
        $sources = [];
        foreach ($samples as $sample) {
            $sources[$sample->position->partition] = json_decode($source->key(), flags: JSON_THROW_ON_ERROR);
        }
        $db->table('entitlements.trf_stream_windows')->insert([
            'space_id' => $space->externalId, 'id' => self::WINDOW, 'export_partition' => 'storage',
            'period_ref' => '2026-11', 'starts_at' => '2026-11-01T00:00:00Z', 'ends_at' => '2026-12-01T00:00:00Z',
            'basis_refs' => json_encode([$basis->key()], JSON_THROW_ON_ERROR), 'required_inputs' => json_encode($sources, JSON_THROW_ON_ERROR),
        ]);
        foreach ($samples as $sample) {
            $db->table('entitlements.trf_window_sources')->insert([
                'space_id' => $space->externalId, 'window_id' => self::WINDOW,
                'input_partition' => $sample->position->partition, 'source_ref' => $source->key(),
            ]);
        }
        $this->bind($db, $space, $source, $samples[0]);
    }

    private function bind(PostgresConnection $db, Ref $space, Ref $source, GaugeSample $sample): void
    {
        $meter = UuidV7::generate();
        $db->table('entitlements.trf_meters')->insert([
            'space_id' => $space->externalId, 'id' => $meter, 'meter_key' => $sample->series->type, 'version' => '1',
            'unit' => 'byte', 'scale' => 0, 'aggregation' => 'storage_gauge', 'dimension_schema' => '{}',
            'handler_id' => 'storage-gauge', 'handler_version' => '1', 'digest' => str_repeat('0', 64),
        ]);
        $db->table('entitlements.trf_window_series')->insert([
            'space_id' => $space->externalId, 'window_id' => self::WINDOW, 'series_ref' => $sample->series->key(),
            'meter_id' => $meter, 'source_ref' => $source->key(), 'basis_ref' => (new Ref('flexcrm', 'billing_basis', 'storage-test'))->key(),
            'metric' => 'latest',
        ]);
    }

    private function call(string $legalBytes = '9663676416'): WireCall
    {
        $body = [
            'account_id' => self::ACCOUNT, 'sampled_at' => '2026-11-30T12:34:56.123456Z',
            'source_seq' => '9007199254740993', 'active_window_id' => self::WINDOW, 'legal_hold_window_id' => self::WINDOW,
            'active_bytes_str' => '2147483648', 'legal_hold_bytes_str' => $legalBytes,
        ];
        $context = WireContext::fromClaims([
            'account_id' => self::ACCOUNT, 'incarnation' => 'inc-1', 'company_id' => null, 'company_mode' => 'system',
            'actor_id' => self::ACCOUNT, 'active_role_id' => null, 'active_role_slug' => null,
            'role_revision' => 0, 'policy_epoch' => 1, 'access_epoch' => 0, 'org_epoch' => 0,
            'issuer_cell' => 'office-files', 'audience_cell' => 'control-plane',
            'issued_at_unix_ms' => 0, 'nonce' => str_repeat('0', 32), 'hop_count' => 0,
        ], new WireHeaderConfig('FlexCrm', 'control-plane'), accountLevel: true);
        $canonical = (new JcsCanonicalizer())->canonicalize(json_encode($body, JSON_THROW_ON_ERROR), zeroFloat: true);

        return new WireCall(
            new WireOperation('cp.entitlements.record_storage_sample', 'POST', '/internal/v1/entitlements/record-storage-sample', accountLevel: true),
            self::ACCOUNT, 'sample-1', $context, JcsDigest::ofCanonical($canonical), 1000, WireDeadlineBudget::start(1000),
            '00-'.str_repeat('1', 32).'-'.str_repeat('2', 16).'-01', str_repeat('0', 64), $canonical,
        );
    }
}
