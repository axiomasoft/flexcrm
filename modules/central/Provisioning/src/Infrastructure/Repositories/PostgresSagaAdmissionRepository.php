<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Infrastructure\Repositories;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Entitlements\Contracts\ProvisioningPayment;
use FlexCrm\Modules\Provisioning\Application\Ports\ProvisionAccountStore;
use FlexCrm\Modules\Provisioning\Contracts\ProvisionAccountCommand;
use FlexCrm\Modules\Provisioning\Contracts\ProvisionedAccountReceipt;
use FlexCrm\Modules\Provisioning\Contracts\ReservedAccount;
use FlexCrm\Modules\Provisioning\Contracts\ReservedAccountAdmission;
use FlexCrm\Modules\Provisioning\Domain\Problems\ProvisioningProblems;
use FlexCrm\Modules\Provisioning\Domain\SagaState;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use RuntimeException;

final readonly class PostgresSagaAdmissionRepository implements ProvisionAccountStore, ReservedAccountAdmission
{
    public function __construct(
        private PostgresProvisioningConnection $connection,
        private ?ProvisioningPayment $payment = null,
    ) {}

    public function admit(ProvisionAccountCommand $command, string $traceparent): ProvisionedAccountReceipt
    {
        if (ReservedAccount::isReservedKey($command->signupKey)) {
            throw ProvisionAccountCommand::problem('reserved_signup_key', 403, 'Checkout signup keys require internal order admission.');
        }
        if ($command->entitlements->funding_mode === 'billium_ar') {
            throw ProvisionAccountCommand::problem('funding_mode_unavailable', 422, 'Paid provisioning requires a confirmed order line.');
        }

        return $this->admitCommand($command, $traceparent, null);
    }

    #[\NoDiscard]
    public function admitReserved(ReservedAccount $reserved, ProvisionAccountCommand $command, string $traceparent): ProvisionedAccountReceipt
    {
        $reserved->assertMatches($command);

        return $this->admitCommand($command, $traceparent, $reserved);
    }

    private function admitCommand(ProvisionAccountCommand $command, string $traceparent, ?ReservedAccount $reserved): ProvisionedAccountReceipt
    {
        $deadline = hrtime(true) + 200_000_000;
        $db = $this->connection->catalog();
        try {
            return $db->transaction(function () use ($db, $command, $traceparent, $deadline, $reserved): ProvisionedAccountReceipt {
                $remaining = self::remainingAdmissionTime($deadline).'ms';
                $db->selectOne(<<<'SQL'
                    SELECT pg_catalog.set_config('transaction_timeout', ?, true),
                           pg_catalog.set_config('statement_timeout', ?, true),
                           pg_catalog.set_config('lock_timeout', '75ms', true)
                    SQL, [$remaining, $remaining], false);
                $lock = $db->selectOne(
                    'SELECT pg_catalog.pg_try_advisory_xact_lock(pg_catalog.hashtextextended(?, 0)) AS acquired',
                    ['provisioning:signup:'.$command->signupKey], false,
                );
                if ($lock->acquired !== true) {
                    throw ProvisionAccountCommand::problem('command_in_progress', 409, 'Provisioning admission is in progress.', true, 1);
                }
                if ($reserved !== null && !$db->table('provisioning.cp_account_reservations')->useWritePdo()
                    ->where('order_line_id', $reserved->orderLineId)->where('order_id', $reserved->orderId)
                    ->where('owner_identity_id', $reserved->ownerIdentityId)->where('account_id', $reserved->accountId)->exists()) {
                    throw ProvisionAccountCommand::problem('reservation_conflict', 409, 'The reserved order line could not be verified.');
                }
                $hash = substr($command->inputHash, strlen('jcs-sha256-v1:'));
                $existing = $db->table(PostgresProvisioningConnection::SAGAS)->useWritePdo()
                    ->where('signup_key', $command->signupKey)
                    ->selectRaw("*, pg_catalog.encode(input_hash, 'hex') AS hash_hex")->first();
                if ($existing !== null) {
                    $prior = json_decode(json_decode($existing->payload_json, true, flags: JSON_THROW_ON_ERROR)['command'],
                        true, flags: JSON_THROW_ON_ERROR);
                    if (!hash_equals($existing->hash_hex, $hash)
                        || ($reserved !== null && $existing->account_id !== $reserved->accountId)
                        || $prior['scenario_preset'] !== $command->scenarioPreset
                        || ($prior['is_sim_resource'] ?? false) !== $command->isSimResource) {
                        throw ProvisionAccountCommand::problem('signup_key_conflict', 409, 'This signup key already identifies a different command.');
                    }
                    self::assertAdmissionTime($deadline);

                    return new ProvisionedAccountReceipt($existing, replayed: true);
                }

                if ($reserved !== null && $this->payment?->confirmed($reserved->accountId, $command->signupKey, $command->inputHash) !== true) {
                    throw ProvisionAccountCommand::problem('payment_unconfirmed', 409, 'No confirmed payment for the reserved account and plan.');
                }

                $owner = $this->resolveOwner($db, $command);
                $accountId = $reserved?->accountId ?? UuidV7::generate();
                $sagaId = UuidV7::generate();
                $resourceRef = 'account:'.$accountId;
                $db->table(PostgresProvisioningConnection::ACCOUNTS)->insert([
                    'id' => $accountId, 'slug' => $command->account->slug, 'signup_key' => $command->signupKey,
                    'tenant_resource_ref' => $resourceRef, 'owner_identity_id' => $owner['id'],
                    'org_mode' => $command->account->org_mode, 'base_plan_version' => $command->entitlements->base_plan_version,
                    'is_sim_resource' => $command->isSimResource, 'status' => 'provisioning',
                ]);
                $payloadJson = PostgresProvisioningConnection::json([
                    'command' => $command->canonicalJson, 'input_hash' => $command->inputHash,
                    'traceparent' => $traceparent, 'owner' => $owner,
                ]);
                $inserted = $db->selectOne(<<<'SQL'
                    INSERT INTO provisioning.cp_provisioning_sagas (
                        id, operation_id, account_id, signup_key, resource_ref, state,
                        input_hash, payload_json, lease_expires_at
                    ) VALUES (?, ?, ?, ?, ?, ?, pg_catalog.decode(?, 'hex'), ?::jsonb, pg_catalog.now())
                    RETURNING id, operation_id, account_id, signup_key, resource_ref, state,
                              payload_json::text AS payload_json, attempt_count, last_error_code,
                              lease_expires_at::text AS lease_expires_at
                    SQL, [
                    $sagaId, $command->operationId, $accountId, $command->signupKey,
                    $resourceRef, SagaState::Received->value, $hash, $payloadJson,
                ], false);
                if ($inserted === null) {
                    throw new RuntimeException('Provisioning saga admission row was not returned.');
                }
                $inserted->capacity_released = false;
                self::assertAdmissionTime($deadline);

                return new ProvisionedAccountReceipt($inserted);
            });
        } catch (QueryException $failure) {
            $sqlstate = $failure->errorInfo[0] ?? null;
            if (in_array($sqlstate, ['57014', '55P03', '25P04'], true)) {
                throw self::admissionTimeout();
            }
            if ($sqlstate === '23505') {
                throw ProvisionAccountCommand::problem('provisioning_conflict', 409, 'A provisioning identifier or owner email is already in use.');
            }
            throw $failure;
        }
    }

    public function status(string $id): ProvisionedAccountReceipt
    {
        $row = $this->connection->catalog()->table(PostgresProvisioningConnection::SAGAS.' as saga')->useWritePdo()
            ->leftJoin(PostgresProvisioningConnection::RESOURCES.' as resource', 'resource.resource_ref', '=', 'saga.resource_ref')
            ->where('saga.id', $id)->first(['saga.*', 'resource.capacity_released']);
        if ($row === null) {
            throw ProvisionAccountCommand::problem('saga_not_found', 404, 'Provisioning saga was not found.');
        }

        return new ProvisionedAccountReceipt($row);
    }

    /** @return array<string, mixed> */
    private function resolveOwner(Connection $db, ProvisionAccountCommand $command): array
    {
        $owner = $command->owner;
        $row = [
            'id' => $owner->identity_id ?? UuidV7::generate(), 'primary_email' => $owner->email,
            'phone' => $owner->phone ?? null, 'full_name' => $owner->full_name, 'default_locale' => $owner->locale ?? 'ru-RU',
        ];
        if (isset($owner->identity_id)) {
            $identity = $db->table('identity.cp_identities')->where('id', $owner->identity_id)->where('status', 'active')
                ->whereNull('deleted_at')->whereRaw('email_normalized = pg_catalog.lower(pg_catalog.btrim(?))', [$owner->email])
                ->sharedLock()->first(array_keys($row));
            if ($identity === null) {
                throw ProvisionAccountCommand::problem('owner_identity_unavailable', 409, 'The requested owner identity could not be verified.');
            }
            $row = (array) $identity;
        } else {
            // The email unique index rejects collisions. Only an explicit identity can link an account.
            $db->table('identity.cp_identities')->insert($row);
        }
        $row['timezone'] = $owner->timezone ?? 'Europe/Moscow';

        return $row;
    }

    private static function remainingAdmissionTime(int $deadline): int
    {
        $milliseconds = intdiv($deadline - hrtime(true), 1_000_000);
        if ($milliseconds <= 0) {
            throw self::admissionTimeout();
        }

        return $milliseconds;
    }

    private static function assertAdmissionTime(int $deadline): void
    {
        if ($deadline <= hrtime(true)) {
            throw self::admissionTimeout();
        }
    }

    private static function admissionTimeout(): DomainProblem
    {
        return ProvisioningProblems::admissionTimeout();
    }
}
