<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Tests\Unit;

use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Provisioning\Contracts\ReservedAccount;
use FlexCrm\Modules\Provisioning\Infrastructure\ProvisioningWireCodec;
use FlexCrm\Modules\Provisioning\Infrastructure\Repositories\PostgresAccountReservations;
use FlexCrm\Modules\Provisioning\Infrastructure\Repositories\PostgresProvisioningConnection;
use FlexCrm\Modules\Provisioning\Infrastructure\Repositories\PostgresSagaAdmissionRepository;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use LogicException;
use PHPUnit\Framework\TestCase;

final class ReservedAccountTest extends TestCase
{
    public function test_reservation_requires_the_order_transaction(): void
    {
        $manager = $this->createStub(DatabaseManager::class);
        $manager->method('connection')->willReturn($this->createStub(Connection::class));
        $this->expectException(LogicException::class);
        $_ = (new PostgresAccountReservations($manager))->reserve(UuidV7::generate(), UuidV7::generate(), UuidV7::generate());
    }

    public function test_legacy_wire_has_no_account_id_input_and_cannot_admit_a_checkout_key(): void
    {
        $body = $this->example();
        $legacy = ProvisioningWireCodec::fromCanonical(ProvisioningWireCodec::canonical(json_encode($body, JSON_THROW_ON_ERROR)));
        self::assertFalse(ReservedAccount::isReservedKey($legacy->signupKey));
        foreach (['account_id', 'account'] as $field) {
            $attempt = $body;
            if ($field === 'account') {
                $attempt['account']['account_id'] = UuidV7::generate();
            } else {
                $attempt['account_id'] = UuidV7::generate();
            }
            try {
                $_ = ProvisioningWireCodec::fromCanonical(ProvisioningWireCodec::canonical(json_encode($attempt, JSON_THROW_ON_ERROR)));
                self::fail('Wire accepted a caller-selected account ID.');
            } catch (DomainProblem $failure) {
                self::assertSame('provisioning.validation_failed', $failure->errorCode);
            }
        }

        $body['signup_key'] = 'checkout:'.UuidV7::generate();
        $command = ProvisioningWireCodec::fromCanonical(ProvisioningWireCodec::canonical(json_encode($body, JSON_THROW_ON_ERROR)));
        $manager = $this->createMock(DatabaseManager::class);
        $manager->expects(self::never())->method('connection');
        $this->expectException(DomainProblem::class);
        $this->expectExceptionCode(403);
        $connection = new PostgresProvisioningConnection($manager, new StateMachineSqlGuard());
        $_ = (new PostgresSagaAdmissionRepository($connection))->admit($command, '');
    }

    public function test_reserved_command_requires_matching_owner_order_line_and_paid_funding_mode(): void
    {
        $reservation = new ReservedAccount(UuidV7::generate(), UuidV7::generate(), UuidV7::generate(), UuidV7::generate());
        $body = $this->example();
        $body['owner']['identity_id'] = $reservation->ownerIdentityId;
        $body['signup_key'] = $reservation->signupKey;
        $body['scenario_preset'] = null;
        $body['entitlements']['funding_mode'] = 'billium_ar';
        $reservation->assertMatches(ProvisioningWireCodec::fromCanonical(ProvisioningWireCodec::canonical(json_encode($body, JSON_THROW_ON_ERROR))));
        foreach ([
            ['owner' => ['identity_id' => UuidV7::generate()]],
            ['signup_key' => 'checkout:'.UuidV7::generate()],
            ['entitlements' => ['funding_mode' => 'pre_billing_stub']],
            ['scenario_preset' => 'smb_pro'],
            ['is_sim_resource' => true],
        ] as $change) {
            $json = json_encode(array_replace_recursive($body, $change), JSON_THROW_ON_ERROR);
            $command = ProvisioningWireCodec::fromCanonical(ProvisioningWireCodec::canonical($json));
            try {
                $reservation->assertMatches($command);
                self::fail('A different order line, owner or funding mode must not consume this reservation.');
            } catch (DomainProblem $failure) {
                self::assertSame('provisioning.reservation_conflict', $failure->errorCode);
            }
        }
    }

    private function example(): array
    {
        $path = dirname(__DIR__, 5).'/contracts/central/wire/provisioning.schema.json';
        $schema = json_decode(file_get_contents($path), flags: JSON_THROW_ON_ERROR);
        $body = (array) $schema->{'$defs'}->ProvisionAccountCommand->examples[0];
        foreach (['account', 'owner', 'entitlements'] as $field) {
            $body[$field] = (array) $body[$field];
        }

        return $body;
    }
}
