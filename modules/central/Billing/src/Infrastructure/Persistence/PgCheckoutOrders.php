<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Infrastructure\Persistence;

use Closure;
use DateTimeImmutable;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Billing\Application\Contracts\CheckoutOrderRepository;
use FlexCrm\Modules\Billing\Domain\ValueObjects\CheckoutOrder;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use LogicException;

final readonly class PgCheckoutOrders implements CheckoutOrderRepository
{
    private const string TABLE = 'billing.cp_checkout_orders';

    public function __construct(private DatabaseManager $database) {}

    public function place(string $owner, string $key, string $inputHash, Closure $create): CheckoutOrder
    {
        return $this->transaction($owner, function (Connection $db) use ($owner, $key, $inputHash, $create): CheckoutOrder {
            $this->lock($db, "checkout:place:$owner:$key");
            $previous = $db->table(self::TABLE)->where('owner_identity_id', $owner)->where('request_key', $key)->first();
            if ($previous !== null) {
                if (!hash_equals($previous->input_hash, $inputHash)) {
                    throw new DomainProblem(ProblemCategory::Conflict, 'billing.order_key_conflict',
                        'The idempotency key already identifies a different order.');
                }

                return self::hydrate($previous);
            }

            $order = $create();
            $db->table(self::TABLE)->insert([
                'id' => $order->id,
                'owner_identity_id' => $owner,
                'request_key' => $key,
                'input_hash' => $inputHash,
                'quote' => json_encode($order->quote, JSON_THROW_ON_ERROR),
                'expires_at' => $order->expiresAt->format(DATE_ATOM),
            ]);

            return $order;
        });
    }

    public function accept(string $owner, string $id, string $quoteHash, string $operationId): CheckoutOrder
    {
        return $this->transaction($owner, function (Connection $db) use ($owner, $id, $quoteHash, $operationId): CheckoutOrder {
            $this->lock($db, "checkout:accept:$id");
            $order = $this->find($db, $owner, $id);
            $now = new DateTimeImmutable($db->scalar('SELECT pg_catalog.clock_timestamp()', [], false));
            $order->assertPayable($quoteHash, $now);
            if ($order->operationId === null) {
                $db->table(self::TABLE)->where('owner_identity_id', $owner)->where('id', $id)
                    ->whereNull('operation_id')->update([
                        'operation_id' => $operationId,
                        'accepted_at' => $now->format('Y-m-d H:i:s.uP'),
                    ]);
            }

            return $this->find($db, $owner, $id);
        });
    }

    public function get(string $owner, string $id): CheckoutOrder
    {
        return $this->transaction($owner, fn (Connection $db): CheckoutOrder => $this->find($db, $owner, $id));
    }

    public function recent(string $owner): array
    {
        return $this->transaction($owner, static fn (Connection $db): array => $db->table(self::TABLE)
            ->where('owner_identity_id', $owner)->orderByDesc('id')->limit(50)->get()->map(self::hydrate(...))->all());
    }

    private function find(Connection $db, string $owner, string $id): CheckoutOrder
    {
        $row = $db->table(self::TABLE)->where('owner_identity_id', $owner)->where('id', $id)->first()
            ?? throw new DomainProblem(ProblemCategory::NotFound, 'billing.order_not_found', 'Order not found.');

        return self::hydrate($row);
    }

    private static function hydrate(object $row): CheckoutOrder
    {
        return new CheckoutOrder(
            $row->id, $row->owner_identity_id, json_decode($row->quote, true, flags: JSON_THROW_ON_ERROR),
            new DateTimeImmutable($row->expires_at), $row->operation_id,
            $row->accepted_at === null ? null : new DateTimeImmutable($row->accepted_at),
        );
    }

    private function lock(Connection $db, string $resource): void
    {
        if (!$db->scalar('SELECT pg_catalog.pg_try_advisory_xact_lock(pg_catalog.hashtextextended(?, 0))', [$resource], false)) {
            throw new DomainProblem(ProblemCategory::Conflict, 'billing.order_in_progress',
                'The order is being processed.', retryable: true, retryAfterSeconds: 1);
        }
    }

    /** @template T
     * @param Closure(Connection): T $work
     * @return T
     */
    private function transaction(string $owner, Closure $work): mixed
    {
        UuidV7::assertValid($owner, 'owner');
        $db = $this->database->connection('control_plane');
        if ($db->transactionLevel() !== 0 || $db->getPdo()->inTransaction()) {
            throw new LogicException('Order changes require a dedicated transaction.');
        }

        return $db->transaction(static function (Connection $db) use ($owner, $work): mixed {
            $db->selectOne("SELECT pg_catalog.set_config('flexcrm.actor_id', ?, true)", [$owner], false);

            return $work($db);
        });
    }
}
