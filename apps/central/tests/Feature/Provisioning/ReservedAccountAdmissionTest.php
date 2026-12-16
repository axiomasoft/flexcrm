<?php

declare(strict_types=1);

namespace FlexCrm\ControlPlane\Tests\Feature\Provisioning;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Entitlements\Contracts\ProvisioningPayment;
use FlexCrm\Modules\Provisioning\Contracts\AccountReservations;
use FlexCrm\Modules\Provisioning\Contracts\ReservedAccount;
use FlexCrm\Modules\Provisioning\Contracts\ReservedAccountAdmission;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/ProvisionSagaIdempotencyTest.php';

#[Group('provisioning_pg')]
final class ReservedAccountAdmissionTest extends TestCase
{
    private const string TRACE = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01';

    public function test_order_reservation_is_immutable_and_admission_requires_a_matching_settlement(): void
    {
        $fixture = ProvisioningPgFixture::open();
        try {
            $db = $fixture->db;
            $orders = $fixture->app->make(AccountReservations::class);
            $order = UuidV7::generate();
            $line = UuidV7::generate();
            $owner = UuidV7::generate();
            $body = ProvisioningTestInput::payload();
            $db->table('identity.cp_identities')->insert([
                'id' => $owner, 'primary_email' => $body['owner']['email'], 'full_name' => $body['owner']['full_name'],
            ]);

            $reserve = static fn (string $order, string $line, string $owner): ReservedAccount =>
                $db->transaction(static fn (): ReservedAccount => $orders->reserve($order, $line, $owner));
            $reserved = $reserve($order, $line, $owner);
            self::assertEquals($reserved, $reserve($order, $line, $owner));
            self::assertNotSame($reserved->accountId, $reserve($order, UuidV7::generate(), $owner)->accountId);
            foreach ([[UuidV7::generate(), $owner], [$order, UuidV7::generate()]] as [$otherOrder, $otherOwner]) {
                try {
                    $_ = $reserve($otherOrder, $line, $otherOwner);
                    self::fail('Order and owner must remain bound to the line.');
                } catch (DomainProblem $failure) {
                    self::assertSame('provisioning.reservation_conflict', $failure->errorCode);
                }
            }

            $body['signup_key'] = $reserved->signupKey;
            $body['owner']['identity_id'] = $owner;
            $body['entitlements']['funding_mode'] = 'billium_ar';
            $command = ProvisioningTestInput::decode(ProvisioningTestInput::json($body));
            $admission = $fixture->app->make(ReservedAccountAdmission::class);
            try {
                $_ = $admission->admitReserved($reserved, $command, self::TRACE);
                self::fail('The reservation is not proof of settlement.');
            } catch (DomainProblem $failure) {
                self::assertSame('provisioning.payment_unconfirmed', $failure->errorCode);
            }
            self::assertFalse($db->table('provisioning.cp_accounts')->where('id', $reserved->accountId)->exists());

            $payment = $this->createMock(ProvisioningPayment::class);
            $payment->expects(self::once())->method('confirmed')
                ->with($reserved->accountId, $reserved->signupKey, $command->inputHash)->willReturn(true);
            $fixture->app->instance(ProvisioningPayment::class, $payment);
            $admission = $fixture->app->make(ReservedAccountAdmission::class);
            $forged = new ReservedAccount($order, $line, $owner, UuidV7::generate());
            try {
                $_ = $admission->admitReserved($forged, $command, self::TRACE);
                self::fail('A forged account ID cannot be admitted.');
            } catch (DomainProblem $failure) {
                self::assertSame('provisioning.reservation_conflict', $failure->errorCode);
            }

            $receipt = $admission->admitReserved($reserved, $command, self::TRACE)->toArray();
            $body['operation_id'] = UuidV7::generate();
            $retry = ProvisioningTestInput::decode(ProvisioningTestInput::json($body));
            $replayed = $admission->admitReserved($reserved, $retry, self::TRACE)->toArray();
            self::assertTrue($replayed['replayed']);
            self::assertSame($receipt['saga_id'], $replayed['saga_id']);
            self::assertSame([$reserved->accountId], $db->table('provisioning.cp_provisioning_sagas')
                ->where('signup_key', $reserved->signupKey)->pluck('account_id')->all());

            $body['account']['display_name'] = 'Another order';
            $changed = ProvisioningTestInput::decode(ProvisioningTestInput::json($body));
            try {
                $_ = $admission->admitReserved($reserved, $changed, self::TRACE);
                self::fail('Reusing the reservation for different terms must fail.');
            } catch (DomainProblem $failure) {
                self::assertSame('provisioning.signup_key_conflict', $failure->errorCode);
            }
        } finally {
            $fixture->close();
        }
    }
}
