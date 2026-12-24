<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Infrastructure\Inventory;

use Commerz\Identity\IdempotencyKey;
use Commerz\Inventory\Items\Contracts\StockItems;
use Commerz\Inventory\Items\Data\ListLinks;
use Commerz\Ports\Stock\Data\ReserveLine;
use Commerz\Inventory\Items\Data\StockItemId;
use Commerz\Inventory\Locations\Data\LocationId;
use Commerz\Inventory\Reservations\Contracts\Reservations;
use Commerz\Inventory\Stock\Contracts\StockLevels;
use Commerz\Ports\Stock\Data\ReserveStock;
use Commerz\Sales\Common\Data\LineQuantity;
use Commerz\Sales\Fulfillments\Contracts\Fulfillments;
use Commerz\Sales\Fulfillments\Data\CreateFulfillment;
use Commerz\Sales\Fulfillments\Data\FulfillmentId;
use Commerz\Sales\Fulfillments\Data\ShipFulfillment;
use Commerz\Sales\Orders\Contracts\Orders;
use Commerz\Sales\Orders\Data\CancelOrderLines;
use Commerz\Sales\Orders\Data\OrderId;
use Commerz\Sales\Orders\Data\OrderLineId;
use Commerz\Sales\Orders\Enums\CancelReason;
use Commerz\Stores\Data\ChannelId;
use DateTimeImmutable;
use FlexCrm\Modules\Commerce\Application\Dtos\ReconcileStockOrderInput;
use FlexCrm\Modules\Commerce\Domain\Problems\CommerceProblems;

final readonly class StockOrderAdapter
{
    private const string DEFAULT_CHANNEL_ID = '00000000-0000-7000-8000-000000000001';

    public function execute(ReconcileStockOrderInput $input, ?string $channelId): array
    {
        $demand = 'order:'.$input->orderId;
        /** @var StockLevels $stockLevels */
        $stockLevels = $this->resolve(StockLevels::class);
        /** @var Reservations $reservations */
        $reservations = $this->resolve(Reservations::class);

        $existingReservation = $this->findOrderReservation($reservations, $demand);
        $stockSnapshot = $this->buildStockSnapshot($stockLevels, $input->warehouseId, $input->lines, $existingReservation);

        if ($input->action === 'reconcile') {
            return [
                'orderId' => $input->orderId,
                'warehouseId' => $input->warehouseId,
                'demand' => $demand,
                'action' => 'reconcile',
                'stock' => $stockSnapshot,
                'reservation' => $existingReservation,
                'movementsCreated' => 0,
                'state' => 'reconciled',
            ];
        }

        if ($input->action === 'reserve') {
            return $this->handleReserve($input, $demand, $channelId ?? self::DEFAULT_CHANNEL_ID, $stockLevels, $reservations, $existingReservation);
        }

        if ($input->action === 'fulfill') {
            return $this->handleFulfill($input, $demand, $stockLevels, $reservations);
        }

        if ($input->action === 'ship') {
            return $this->handleShip($input);
        }

        return $this->handleReleaseRemaining($input, $demand, $stockLevels, $reservations);
    }

    /** @param array<string, int> $quantities @return list<ReserveLine> */
    private function reservationLines(array $quantities): array
    {
        /** @var StockItems $items */
        $items = $this->resolve(StockItems::class);
        $lines = [];
        foreach ($quantities as $id => $quantity) {
            // A shelf item is not a sellable. Never guess between products sharing an item,
            // or reserve a whole bundle when the caller supplied only one component.
            $links = $items->links(new ListLinks(item: StockItemId::fromString($id), first: 2));
            $link = $links->items[0] ?? null;
            if (count($links->items) !== 1 || $links->hasMore() || $link?->item->value !== $id
                || $link->quantityPerUnit < 1 || $quantity % $link->quantityPerUnit !== 0) {
                throw CommerceProblems::conflict();
            }
            $components = $items->links(new ListLinks(sellable: $link->sellable, first: 2));
            if (count($components->items) !== 1 || $components->hasMore() || ($components->items[0]->id ?? null) !== $link->id) {
                throw CommerceProblems::conflict();
            }
            $lines[] = new ReserveLine($link->sellable, intdiv($quantity, $link->quantityPerUnit));
        }

        return $lines;
    }

    private function handleReserve(
        ReconcileStockOrderInput $input,
        string $demand,
        string $channelId,
        StockLevels $stockLevels,
        Reservations $reservations,
        ?array $existingReservation,
    ): array {
        $results = [];
        $toReserve = [];
        $expiresAt = null;

        foreach ($input->lines as $line) {
            if ($line['isService']) {
                $results[] = [
                    'orderLineRef' => $line['orderLineRef'],
                    'itemId' => $line['itemId'],
                    'status' => 'service_no_movement',
                    'reserved' => 0,
                ];
                continue;
            }

            // Do not double-reserve an order already covered by a checkout reservation (no automatic TTL).
            $existingForItem = $this->sumActiveReservedForItem($existingReservation, $line['itemId'], $input->warehouseId);
            if ($existingForItem >= $line['quantity']) {
                $results[] = [
                    'orderLineRef' => $line['orderLineRef'],
                    'itemId' => $line['itemId'],
                    'status' => 'already_reserved',
                    'reserved' => $existingForItem,
                ];
                continue;
            }

            $needed = $line['quantity'] - $existingForItem;
            if ($line['expiresAt'] !== null && $expiresAt === null) {
                $expiresAt = new DateTimeImmutable($line['expiresAt']);
            }
            $toReserve[$line['itemId']] = ($toReserve[$line['itemId']] ?? 0) + $needed;
            $results[] = [
                'orderLineRef' => $line['orderLineRef'],
                'itemId' => $line['itemId'],
                'status' => 'reserved',
                'reserved' => $needed,
                'expiresAt' => $line['expiresAt'],
                'plannedFulfillmentAt' => $line['plannedFulfillmentAt'],
                'hasAutomaticTtl' => $line['expiresAt'] !== null,
            ];
        }

        $createdCount = 0;
        if ($toReserve !== []) {
            $reservations->reserve(new ReserveStock(
                demand: $demand,
                channel: ChannelId::fromString($channelId),
                lines: $this->reservationLines($toReserve),
                expiresAt: $expiresAt,
            ));
            $createdCount = count($toReserve);
        }

        $updatedReservation = $this->findOrderReservation($reservations, $demand);

        return [
            'orderId' => $input->orderId,
            'warehouseId' => $input->warehouseId,
            'demand' => $demand,
            'action' => 'reserve',
            'results' => $results,
            'movementsCreated' => $createdCount,
            'stock' => $this->buildStockSnapshot($stockLevels, $input->warehouseId, $input->lines, $updatedReservation),
            'reservation' => $updatedReservation,
            'state' => 'succeeded',
        ];
    }

    private function handleFulfill(
        ReconcileStockOrderInput $input,
        string $demand,
        StockLevels $stockLevels,
        Reservations $reservations,
    ): array {
        $physicalLines = [];
        $serviceLines = [];
        foreach ($input->lines as $line) {
            if ($line['isService']) {
                $serviceLines[] = [
                    'orderLineRef' => $line['orderLineRef'],
                    'itemId' => $line['itemId'],
                    'quantity' => $line['quantity'],
                    'status' => 'fulfilled_without_movement',
                ];
            } else {
                $physicalLines[] = new LineQuantity(
                    lineId: OrderLineId::fromString($line['orderLineRef']),
                    quantity: $line['quantity'],
                );
            }
        }

        $fulfillmentId = null;
        if ($physicalLines !== []) {
            /** @var Fulfillments $fulfillments */
            $fulfillments = $this->resolve(Fulfillments::class);
            $key = $input->idempotencyKey ?? 'fulfill:'.$input->orderId.':'.$input->expectedVersion;
            $created = $fulfillments->create(new CreateFulfillment(
                order: OrderId::fromString($input->orderId),
                lines: $physicalLines,
                locationCode: $input->warehouseId,
                idempotencyKey: IdempotencyKey::of($key),
            ));
            $fulfillmentId = $created->id->value;
        }

        $updatedReservation = $this->findOrderReservation($reservations, $demand);

        return [
            'orderId' => $input->orderId,
            'warehouseId' => $input->warehouseId,
            'demand' => $demand,
            'action' => 'fulfill',
            'fulfillmentId' => $fulfillmentId,
            'serviceLines' => $serviceLines,
            'movementsCreated' => $physicalLines !== [] ? count($physicalLines) : 0,
            'stock' => $this->buildStockSnapshot($stockLevels, $input->warehouseId, $input->lines, $updatedReservation),
            'state' => 'succeeded',
        ];
    }

    private function handleShip(ReconcileStockOrderInput $input): array
    {
        if ($input->fulfillmentId === null || $input->fulfillmentId === '') {
            throw CommerceProblems::invalid();
        }
        /** @var Fulfillments $fulfillments */
        $fulfillments = $this->resolve(Fulfillments::class);
        $shipped = $fulfillments->ship(new ShipFulfillment(
            fulfillment: FulfillmentId::fromString($input->fulfillmentId),
            carrier: $input->carrier,
            tracking: $input->trackingNumber,
        ));

        return [
            'orderId' => $input->orderId,
            'warehouseId' => $input->warehouseId,
            'action' => 'ship',
            'fulfillmentId' => $shipped->id->value,
            'status' => $shipped->status->value,
            'state' => 'succeeded',
        ];
    }

    private function handleReleaseRemaining(
        ReconcileStockOrderInput $input,
        string $demand,
        StockLevels $stockLevels,
        Reservations $reservations,
    ): array {
        /** @var Orders $orders */
        $orders = $this->resolve(Orders::class);
        $orderId = OrderId::fromString($input->orderId);
        $order = $orders->find($orderId);

        if ($order->version !== $input->expectedVersion) {
            throw CommerceProblems::fromCode('version_conflict', 409, 'Order version changed before releasing remaining reservation.');
        }

        $cancelLines = [];
        foreach ($input->lines as $line) {
            if ($line['quantity'] > 0) {
                $cancelLines[] = new LineQuantity(
                    lineId: OrderLineId::fromString($line['orderLineRef']),
                    quantity: $line['quantity'],
                );
            }
        }

        if ($cancelLines === []) {
            throw CommerceProblems::invalid();
        }

        // CancelOrderLines in Commerz does not accept an idempotency key K;
        // if an uncertain/lost response occurs, preserve 'uncertain' state for operator reconciliation.
        try {
            $updated = $orders->cancelLines(new CancelOrderLines(
                order: $orderId,
                lines: $cancelLines,
                reason: CancelReason::Operator,
            ));
        } catch (\Throwable) {
            return [
                'orderId' => $input->orderId,
                'warehouseId' => $input->warehouseId,
                'demand' => $demand,
                'action' => 'release_remaining',
                'state' => 'uncertain',
                'errorCode' => 'operation.unconfirmed',
            ];
        }

        $updatedReservation = $this->findOrderReservation($reservations, $demand);

        return [
            'orderId' => $input->orderId,
            'warehouseId' => $input->warehouseId,
            'demand' => $demand,
            'action' => 'release_remaining',
            'orderVersion' => $updated->version,
            'orderStatus' => $updated->state->value,
            'stock' => $this->buildStockSnapshot($stockLevels, $input->warehouseId, $input->lines, $updatedReservation),
            'state' => 'succeeded',
        ];
    }

    /**
     * @return null|array<string, mixed>
     */
    private function findOrderReservation(Reservations $reservations, string $demand): ?array
    {
        try {
            $view = $reservations->find($demand);
        } catch (\Throwable) {
            return null;
        }

        $lines = [];
        foreach ($view->lines as $line) {
            $lines[] = [
                'itemId' => $line->item->value,
                'locationId' => $line->location->value,
                'quantity' => $line->outstanding,
            ];
        }

        return [
            'id' => $view->id->value,
            'demand' => $view->demand,
            'state' => $view->state->value,
            'generation' => $view->generation,
            'expiresAt' => $view->expiresAt?->format(DATE_ATOM),
            'hasAutomaticTtl' => $view->expiresAt !== null,
            'lines' => $lines,
        ];
    }

    /**
     * @param list<array<string, mixed>> $lines
     * @param null|array<string, mixed> $reservation
     * @return list<array<string, mixed>>
     */
    private function buildStockSnapshot(
        StockLevels $stockLevels,
        string $warehouseId,
        array $lines,
        ?array $reservation,
    ): array {
        $seen = [];
        $snapshot = [];
        foreach ($lines as $line) {
            $itemId = $line['itemId'];
            if ($itemId === '' || isset($seen[$itemId])) {
                continue;
            }
            $seen[$itemId] = true;
            $level = $stockLevels->level(
                StockItemId::fromString($itemId),
                LocationId::fromString($warehouseId),
            );
            $snapshot[] = [
                'itemId' => $itemId,
                'warehouseId' => $warehouseId,
                'onHand' => $level->onHand,
                'available' => $level->available,
                'reserved' => $level->reserved,
                'incoming' => (int) ($line['incoming'] ?? 0),
                'orderReserved' => $this->sumActiveReservedForItem($reservation, $itemId, $warehouseId),
                'plannedFulfillmentAt' => $line['plannedFulfillmentAt'] ?? null,
            ];
        }

        return $snapshot;
    }

    /**
     * @param null|array<string, mixed> $reservation
     */
    private function sumActiveReservedForItem(?array $reservation, string $itemId, string $warehouseId): int
    {
        if ($reservation === null || ! in_array($reservation['state'] ?? '', ['active', 'reserved'], true)) {
            return 0;
        }
        $sum = 0;
        foreach ($reservation['lines'] ?? [] as $line) {
            if (($line['itemId'] ?? '') === $itemId && ($line['locationId'] ?? '') === $warehouseId) {
                $sum += (int) ($line['quantity'] ?? 0);
            }
        }

        return $sum;
    }

    private function resolve(string $class): object
    {
        if (! function_exists('app') || ! app()->bound($class)) {
            throw CommerceProblems::fromCode('commerce_unavailable', 503);
        }
        $driver = app($class);
        if (! is_object($driver)) {
            throw CommerceProblems::fromCode('commerce_unavailable', 503);
        }

        return $driver;
    }
}
