<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Infrastructure\Returns;

use Commerz\Identity\IdempotencyKey;
use Commerz\Sales\Common\Data\LineQuantity;
use Commerz\Sales\Orders\Data\OrderId;
use Commerz\Sales\Orders\Data\OrderLineId;
use Commerz\Sales\Returns\Contracts\Returns;
use Commerz\Sales\Returns\Data\ListReturns;
use Commerz\Sales\Returns\Data\ReceiveReturn;
use Commerz\Sales\Returns\Data\RequestReturn;
use Commerz\Sales\Returns\Data\ReturnId;
use Commerz\Sales\Returns\Enums\ReturnDisposition;
use FlexCrm\Modules\Commerce\Domain\Problems\CommerceProblems;

final readonly class OrderReturnsAdapter
{
    public function __construct(private Returns $returns) {}

    public static function fromContainer(): self
    {
        if (!function_exists('app') || !app()->bound(Returns::class)) {
            throw CommerceProblems::fromCode('commerce_unavailable', 503);
        }

        return new self(app(Returns::class));
    }

    public function list(string $orderId): array
    {
        $page = $this->returns->list(new ListReturns(order: OrderId::fromString($orderId)));
        $items = [];
        foreach ($page->items as $view) {
            $items[] = [
                'returnId' => $view->id->value,
                'orderId' => $view->order->value,
                'status' => $view->status->value,
                'reason' => $view->reason,
                'disposition' => $view->disposition?->value,
            ];
        }

        return $items;
    }

    public function request(string $orderId, array $normalizedLines, string $key): string
    {
        $lineQuantities = [];
        $reasons = [];
        foreach ($normalizedLines as $l) {
            $lineQuantities[] = new LineQuantity(
                lineId: OrderLineId::fromString($l['orderLineId']),
                quantity: $l['quantity'],
            );
            if ($l['reason'] !== '') {
                $reasons[] = $l['reason'];
            }
        }

        $created = $this->returns->request(new RequestReturn(
            order: OrderId::fromString($orderId),
            lines: $lineQuantities,
            reason: $reasons !== [] ? implode('; ', $reasons) : null,
            idempotencyKey: IdempotencyKey::of($key),
        ));

        return $created->id->value;
    }

    public function receive(string $returnId, array $restockLines, ?string $locationCode): string
    {
        $lines = array_map(static fn (array $line): LineQuantity => new LineQuantity(
            lineId: OrderLineId::fromString($line['orderLineId']), quantity: $line['quantity'],
        ), $restockLines);

        return $this->returns->receive(new ReceiveReturn(
            return: ReturnId::fromString($returnId),
            restock: $lines,
            locationCode: $locationCode,
            disposition: $lines !== [] ? ReturnDisposition::Restock : null,
        ))->id->value;
    }
}
