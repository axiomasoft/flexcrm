<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Infrastructure\Inventory;

use Commerz\Identity\IdempotencyKey;
use Commerz\Inventory\Items\Data\StockItemId;
use Commerz\Inventory\Locations\Data\LocationId;
use Commerz\Inventory\Movements\Contracts\Movements;
use Commerz\Inventory\Movements\Data\ListMovements;
use Commerz\Inventory\Stock\Contracts\StockLevels;
use Commerz\Inventory\Stock\Data\AdjustStock;
use Commerz\Inventory\Stock\Data\ReceiveStock;
use Commerz\Inventory\Transfers\Contracts\Transfers;
use Commerz\Inventory\Transfers\Data\CreateTransfer;
use Commerz\Inventory\Transfers\Data\DispatchTransfer;
use Commerz\Inventory\Transfers\Data\ReceiveTransfer;
use Commerz\Inventory\Transfers\Data\TransferId;
use Commerz\Inventory\Transfers\Data\TransferLine;
use Commerz\Inventory\Transfers\Data\TransferReceipt;
use FlexCrm\Modules\Commerce\Domain\Problems\CommerceProblems;
use FlexCrm\Modules\Commerce\Infrastructure\Repositories\PostStockDocumentRepository;

final readonly class CommerzStockDocuments
{
    public function __construct(private PostStockDocumentRepository $documents) {}

    public function read(string $id): array
    {
        return $this->documents->find($id);
    }

    /** Apply one immutable document using exact integer units and a stable reference. */
    public function apply(array $document, string $phase): array
    {
        $lines = $document['lines'] ?? [];
        $refs = [];
        $reference = 'crm-stock:'.$document['id'];

        if ($document['kind'] === 'receipt') {
            /** @var StockLevels $levels */
            $levels = $this->resolve(StockLevels::class);
            foreach ($lines as $line) {
                $lineRef = $reference.':'.$line['line_no'];
                if ($phase === 'reverse') {
                    $this->reverseLine($line, $lineRef, (string) ($document['reversal_reason'] ?? 'reversal'), $refs);
                    continue;
                }
                $levels->receive(new ReceiveStock(
                    item: StockItemId::fromString((string) $line['item_id']),
                    location: LocationId::fromString((string) $line['to_location_id']),
                    quantity: (int) $line['quantity_units'],
                    reference: $lineRef,
                    idempotencyKey: IdempotencyKey::of($lineRef),
                ));
                $refs[$line['line_no']] = $lineRef;
            }

            return ['refs' => $refs];
        }

        /** @var Transfers $transfers */
        $transfers = $this->resolve(Transfers::class);
        foreach ($lines as $line) {
            $lineRef = $reference.':'.$line['line_no'];
            if ($phase === 'dispatch') {
                $created = $transfers->create(new CreateTransfer(
                    from: LocationId::fromString((string) $line['from_location_id']),
                    to: LocationId::fromString((string) $line['to_location_id']),
                    lines: [new TransferLine(
                        item: StockItemId::fromString((string) $line['item_id']),
                        quantity: (int) $line['quantity_units'],
                    )],
                    reference: $lineRef,
                    idempotencyKey: IdempotencyKey::of($lineRef.':create'),
                ));
                $transfers->dispatch(new DispatchTransfer(transfer: $created->id));
                $refs[$line['line_no']] = $created->id->value;
            } elseif ($phase === 'receive') {
                $transferId = $line['transfer_id'] ?? null;
                if (! is_string($transferId) || $transferId === '') {
                    throw CommerceProblems::conflict('Transfer id is required for receipt.');
                }
                $tid = TransferId::fromString($transferId);
                $transfers->find($tid);
                $transfers->receive(new ReceiveTransfer(
                    transfer: $tid,
                    lines: [new TransferReceipt(
                        item: StockItemId::fromString((string) $line['item_id']),
                        received: (int) $line['quantity_units'],
                    )],
                    idempotencyKey: IdempotencyKey::of($lineRef.':receive'),
                ));
                $refs[$line['line_no']] = $transferId;
            } else {
                $this->reverseLine($line, $lineRef, (string) ($document['reversal_reason'] ?? 'reversal'), $refs);
            }
        }

        return ['refs' => $refs];
    }

    private function reverseLine(array $line, string $lineRef, string $reason, array &$refs): void
    {
        /** @var Movements $movements */
        $movements = $this->resolve(Movements::class);
        $page = $movements->list(new ListMovements(reference: $lineRef));
        $first = $page->items[0] ?? null;
        $refs[$line['line_no']] = $first !== null ? (string) $first->id : $lineRef;

        /** @var StockLevels $levels */
        $levels = $this->resolve(StockLevels::class);
        $locationId = (string) ($line['to_location_id'] ?? $line['from_location_id']);
        $levels->adjust(new AdjustStock(
            item: StockItemId::fromString((string) $line['item_id']),
            location: LocationId::fromString($locationId),
            delta: -(int) $line['quantity_units'],
            reason: trim($reason) !== '' ? $reason : 'reversal',
            reference: $lineRef.':reverse',
            idempotencyKey: IdempotencyKey::of($lineRef.':reverse'),
        ));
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
