<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Application\Queries;

use Commerz\Sales\Orders\Data\OrderId;
use Commerz\Sales\Returns\Contracts\Returns;
use Commerz\Sales\Returns\Data\ListReturns;
use FlexCrm\Modules\Commerce\Infrastructure\Repositories\ReturnOrderLinesRepository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Lists order returns and computes remaining returnable quantity per line
 * alongside separate statuses for goods, money, and stock.
 */
final readonly class ListOrderReturnsQuery
{
    public function __construct(
        private Returns $returns,
        private ReturnOrderLinesRepository $repository,
    ) {}

    public function __invoke(Request $request, string $id): JsonResponse
    {
        return new JsonResponse($this->execute($id), 200);
    }

    /**
     * @param array<string, int> $shippedByLine orderLineId => shipped quantity
     * @return array<string, mixed>
     */
    public function execute(string $orderId, array $shippedByLine = []): array
    {
        $orderId = strtolower($orderId);
        $page = $this->returns->list(new ListReturns(order: OrderId::fromString($orderId)));
        $openByLine = $this->repository->openReturnedQuantitiesByLine($orderId);
        $openRefundMinor = $this->repository->openRefundAmountMinor($orderId);

        $remainingByLine = [];
        foreach ($shippedByLine as $lineId => $shippedQty) {
            $norm = strtolower($lineId);
            $remainingByLine[$norm] = max(0, $shippedQty - ($openByLine[$norm] ?? 0));
        }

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

        return [
            'orderId' => $orderId,
            'returns' => $items,
            'remainingReturnableByLine' => $remainingByLine,
            'openRefundAmountMinor' => $openRefundMinor,
        ];
    }
}
