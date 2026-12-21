<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Application\Actions;

use App\Operations\CrmOperationIntentRepository;
use FlexCrm\Modules\Commerce\Domain\Problems\CommerceProblems;
use FlexCrm\Modules\Commerce\Infrastructure\Inventory\StockReverseOperationWorker;
use FlexCrm\Modules\Commerce\Infrastructure\Repositories\PostStockDocumentRepository;

final readonly class ReverseStockDocumentAction
{
    public function __construct(
        private PostStockDocumentRepository $repo,
        private CrmOperationIntentRepository $intents,
        private StockReverseOperationWorker $worker,
    ) {}

    public function execute(string $id, array $input, string $key = ''): array
    {
        $doc = $this->repo->find($id, true);
        if (! in_array($doc['state'], ['posted', 'in_transit'], true) || trim((string) ($input['reason'] ?? '')) === '') {
            throw CommerceProblems::conflict();
        }
        if ((int) $doc['version'] !== (int) ($input['expectedVersion'] ?? 0)) {
            throw CommerceProblems::fromCode('version_conflict', 409);
        }

        $key = $key !== '' ? $key : ('reverse:'.$id.':'.$doc['version']);
        $op = $this->intents->enqueue(
            $this->worker,
            $id,
            $key,
            [
                'document_id' => $id,
                'reversed_document_id' => $id,
                'phase' => 'reverse',
                'reason' => trim((string) $input['reason']),
            ],
            ['document_id' => $id, 'kind' => 'reverse'],
            null,
            fn () => $this->repo->find($id, true),
        );

        return ['state' => 'queued', 'kind' => 'counter_movement', 'operationId' => $op['operation_id']];
    }
}
