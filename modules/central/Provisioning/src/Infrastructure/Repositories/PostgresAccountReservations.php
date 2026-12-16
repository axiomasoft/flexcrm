<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Infrastructure\Repositories;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\Modules\Provisioning\Contracts\AccountReservations;
use FlexCrm\Modules\Provisioning\Contracts\ProvisionAccountCommand;
use FlexCrm\Modules\Provisioning\Contracts\ReservedAccount;
use Illuminate\Database\DatabaseManager;
use LogicException;

final readonly class PostgresAccountReservations implements AccountReservations
{
    public function __construct(private DatabaseManager $database) {}

    #[\NoDiscard]
    public function reserve(string $orderId, string $orderLineId, string $ownerIdentityId): ReservedAccount
    {
        UuidV7::assertValid($orderId, 'orderId');
        UuidV7::assertValid($orderLineId, 'orderLineId');
        UuidV7::assertValid($ownerIdentityId, 'ownerIdentityId');

        $db = $this->database->connection('control_plane');
        if ($db->transactionLevel() < 1 || !$db->getPdo()->inTransaction()) {
            throw new LogicException('Account reservation requires the order transaction.');
        }

        $lock = $db->selectOne(
            'SELECT pg_catalog.pg_try_advisory_xact_lock(pg_catalog.hashtextextended(?, 0)) AS acquired',
            ['provisioning:reservation:'.$orderLineId], false,
        );
        if ($lock->acquired !== true) {
            throw ProvisionAccountCommand::problem('command_in_progress', 409, 'Account reservation is in progress.', true, 1);
        }

        $row = $db->table('provisioning.cp_account_reservations')->useWritePdo()
            ->where('order_line_id', $orderLineId)->first();
        if ($row === null) {
            // Database roles may insert order references, but cannot supply or update account_id.
            $row = $db->selectOne(<<<'SQL'
                INSERT INTO provisioning.cp_account_reservations (order_id, order_line_id, owner_identity_id)
                VALUES (?, ?, ?)
                RETURNING order_id, owner_identity_id, account_id
                SQL, [$orderId, $orderLineId, $ownerIdentityId], false);
        }
        if ($row === null || $row->order_id !== $orderId || $row->owner_identity_id !== $ownerIdentityId) {
            throw ProvisionAccountCommand::problem('reservation_conflict', 409, 'Order line already belongs to a different order or owner.');
        }

        return new ReservedAccount($orderId, $orderLineId, $ownerIdentityId, $row->account_id);
    }
}
