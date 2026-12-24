<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Application\Actions;

use FlexCrm\Modules\Commerce\Infrastructure\Inventory\StockOrderAdapter;
use App\Operations\CrmOperationIntentHandler;
use App\Operations\CrmOperationIntentRepository;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Commerce\Application\Dtos\ReconcileStockOrderInput;
use FlexCrm\Modules\Commerce\Domain\Problems\CommerceProblems;
use FlexCrm\Modules\Commerce\Infrastructure\Repositories\ReconcileStockOrderRepository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final readonly class ReconcileStockOrderAction implements CrmOperationIntentHandler
{
    public function __construct(
        private ReconcileStockOrderRepository $repository,
        private ?CrmOperationIntentRepository $intents = null,
        private ?JcsCanonicalizer $jcs = null,
        private StockOrderAdapter $stock = new StockOrderAdapter(),
    ) {}

    public function kind(): string
    {
        return 'commerce.order.inventory';
    }

    public function maxReconciliationAttempts(): int
    {
        return 8;
    }

    public function authorize(ScopeContext $scope, string $actorId, string $subjectId, string $action): void
    {
        if ($scope->scopeId === null || $scope->actorId !== $actorId || $subjectId === '') {
            throw CommerceProblems::denied();
        }
    }

    public function submit(array $command, int $deadlineNs): array
    {
        return ['state' => 'uncertain', 'error_code' => 'operation.unconfirmed'];
    }

    public function reconcile(array $command, int $deadlineNs): ?array
    {
        return null;
    }

    public function project(array $command, array $outcome): void {}

    public function __invoke(Request $request, string $id): JsonResponse
    {
        $payload = $request->isJson() ? $request->json()->all() : $request->request->all();
        $key = $request->header('Idempotency-Key');
        $input = ReconcileStockOrderInput::fromArray($id, $payload, is_string($key) && $key !== '' ? $key : null);

        return new JsonResponse($this->execute($input), 200);
    }

    /**
     * Executes stock/order reconciliation, reservation, fulfillment, shipping, or release_remaining.
     *
     * @return array<string, mixed>
     */
    public function execute(ReconcileStockOrderInput $input, ?string $channelId = null): array
    {
        $this->repository->scope();

        return $this->stock->execute($input, $channelId);
    }
}
