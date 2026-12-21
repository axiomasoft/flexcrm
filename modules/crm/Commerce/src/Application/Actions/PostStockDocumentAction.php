<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Application\Actions;

use App\Operations\CrmOperationIntentRepository;
use FlexCrm\Modules\Commerce\Domain\Problems\CommerceProblems;
use FlexCrm\Modules\Commerce\Infrastructure\Inventory\StockPostOperationWorker;
use FlexCrm\Modules\Commerce\Infrastructure\Repositories\PostStockDocumentRepository;

final readonly class PostStockDocumentAction
{
    public function __construct(
        private PostStockDocumentRepository $repo,
        private CrmOperationIntentRepository $intents,
        private StockPostOperationWorker $worker,
    ) {}

    public function execute(string $id, array $input, string $key = ''): array
    {
        $doc = $this->repo->find($id, true);
        if ((int) $doc['version'] !== (int) ($input['expectedVersion'] ?? 0) || $doc['state'] !== 'draft') {
            throw CommerceProblems::fromCode('version_conflict', 409);
        }
        if ($doc['kind'] === 'count' && array_key_exists('confirmVariance', $input) && $input['confirmVariance'] === false) {
            throw CommerceProblems::conflict('Variance confirmation is required.');
        }

        $key = $key !== '' ? $key : ('post:'.$id.':'.$doc['version']);
        $payload = ['document_id' => $id, 'phase' => 'dispatch'];
        if (isset($input['inventoryRevision']) && is_string($input['inventoryRevision'])) {
            $payload['inventory_revision'] = $input['inventoryRevision'];
        }

        $op = $this->intents->enqueue(
            $this->worker,
            $id,
            $key,
            $payload,
            ['document_id' => $id, 'kind' => 'dispatch'],
            null,
            fn () => $this->repo->markPending($id, 'dispatch'),
        );
        $this->repo->markIntent($id, 'dispatch', $op['operation_id']);

        return ['state' => 'queued', 'operationId' => $op['operation_id']];
    }
}
