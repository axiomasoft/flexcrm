<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Application\Actions;

use FlexCrm\Modules\Commerce\Domain\Problems\CommerceProblems;
use FlexCrm\Modules\Commerce\Infrastructure\Repositories\PostStockDocumentRepository;

final readonly class SaveStockDocumentAction
{
    public function __construct(private PostStockDocumentRepository $repo) {}

    public function execute(array $store, string $operation, ?string $id, array $input): array
    {
        if ($operation === 'create' && ($input['kind'] ?? '') === 'writeoff') {
            $reason = trim((string) ($input['reason'] ?? ''));
            if ($reason === '') {
                throw CommerceProblems::invalid();
            }
        }

        return $operation === 'create'
            ? $this->repo->create($store, $input)
            : $this->repo->update($id ?? '', $input);
    }
}
