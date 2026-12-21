<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Application\Actions;

use FlexCrm\Modules\Commerce\Application\Services\OrderReturnCoordinator;
use FlexCrm\Modules\Commerce\Domain\Problems\CommerceProblems;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Authorizes a return receive request and delegates to OrderReturnCoordinator (F7.3).
 * Supports receiving into inspection (restock=false) or back to available stock (restock=true).
 */
final readonly class ReceiveOrderReturnAction
{
    public function __construct(
        private OrderReturnCoordinator $coordinator,
    ) {}

    public function __invoke(Request $request, string $id, string $returnId): JsonResponse
    {
        $payload = $request->isJson() ? $request->json()->all() : $request->request->all();
        $key = $request->header('Idempotency-Key');

        return new JsonResponse(
            $this->execute(
                orderId: $id,
                returnRequestRef: (string) ($payload['returnRequestRef'] ?? ''),
                returnId: $returnId,
                lines: is_array($payload['lines'] ?? null) ? $payload['lines'] : [],
                clientKey: is_string($key) && $key !== '' ? $key : null,
            ),
            200,
        );
    }

    /**
     * @param list<array{orderLineId: string, quantity: int, restock: bool, locationId?: ?string, reason?: string}> $lines
     * @return array<string, mixed>
     */
    public function execute(
        string $orderId,
        string $returnRequestRef,
        string $returnId,
        array $lines,
        ?string $clientKey = null,
    ): array {
        if ($orderId === '' || $returnRequestRef === '' || $returnId === '' || $lines === []) {
            throw CommerceProblems::invalid();
        }

        $result = $this->coordinator->receive(
            orderId: $orderId,
            returnRequestRef: $returnRequestRef,
            returnId: $returnId,
            lines: $lines,
            clientKey: $clientKey,
        );

        return $result + [
            'goodsStatus' => 'returned',
            'stockStatus' => $result['placement'] === 'restock' ? 'restocked' : 'in_inspection',
        ];
    }
}
