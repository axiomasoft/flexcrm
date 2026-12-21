<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Application\Actions;

use FlexCrm\Modules\Commerce\Domain\Problems\CommerceProblems;
use FlexCrm\Modules\Commerce\Infrastructure\Inventory\CommerzStockDocuments;
use FlexCrm\Modules\Commerce\Infrastructure\Repositories\PostStockDocumentRepository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final readonly class PreviewStockVarianceAction
{
    public function __construct(
        private PostStockDocumentRepository $repo,
        private CommerzStockDocuments $commerz,
    ) {}

    public function __invoke(Request $request, string $id): JsonResponse
    {
        $input = $request->isJson() ? $request->json()->all() : $request->request->all();

        return new JsonResponse($this->execute($id, $input), 200);
    }

    public function execute(string $id, array $input): array
    {
        $doc = $this->repo->find($id);
        if ($doc['kind'] !== 'count') {
            throw CommerceProblems::invalid();
        }
        if ((int) $doc['version'] !== (int) ($input['expectedVersion'] ?? 0)) {
            throw CommerceProblems::fromCode('version_conflict', 409);
        }

        $discrepancies = [];
        $revisionParts = [];
        foreach ($doc['lines'] ?? [] as $line) {
            $locationId = (string) ($line['to_location_id'] ?? $doc['source_location_id']);
            $level = $this->commerz->level((string) $line['item_id'], $locationId);
            $counted = (int) $line['quantity_units'];
            $delta = $counted - $level->onHand;
            $affectedReserved = $counted < $level->reserved ? ($level->reserved - $counted) : 0;

            $discrepancies[] = [
                'lineNo' => (int) $line['line_no'],
                'variantId' => (string) $line['item_id'],
                'unit' => (string) $line['unit'],
                'expectedOnHand' => $level->onHand,
                'counted' => $counted,
                'delta' => $delta,
                'reserved' => $level->reserved,
                'available' => $level->available,
                'affectedReserved' => $affectedReserved,
                'hasMovement' => $delta !== 0,
                'stockVersion' => $level->version,
            ];
            $revisionParts[] = [
                'lineNo' => (int) $line['line_no'],
                'itemId' => (string) $line['item_id'],
                'onHand' => $level->onHand,
                'reserved' => $level->reserved,
                'version' => $level->version,
            ];
        }

        $inventoryRevision = 'rev:'.substr(hash('sha256', json_encode($revisionParts, JSON_THROW_ON_ERROR)), 0, 24);

        return [
            'documentId' => $doc['id'],
            'version' => (int) $doc['version'],
            'inventoryRevision' => $inventoryRevision,
            'discrepancies' => $discrepancies,
        ];
    }
}
