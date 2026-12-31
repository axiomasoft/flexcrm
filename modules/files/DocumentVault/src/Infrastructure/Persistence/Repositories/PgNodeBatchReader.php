<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Repositories;

use FlexCMS\Kernel\Scope\ScopeContext;
use Vaulter\Configuration\IdsOptions;
use Vaulter\Drive\Configuration\DriveOptions;
use Vaulter\Drive\Models\Node;

/** Keep input order and the caller's original keys in the wire response. */
final readonly class PgNodeBatchReader
{
    public function __construct(private DriveOptions $vaulterConfig, private IdsOptions $ids) {}

    /**
     * @param list<string> $ids
     * @return array<string, Node>
     */
    public function findVisible(ScopeContext $scope, array $ids): array
    {
        $company = $scope->scopeId;
        if (!is_string($company) || !$this->fitsKeyFormat($company) || $ids === []) {
            return [];
        }

        $validIds = [];
        $seen = [];
        foreach ($ids as $id) {
            if ($id === '' || !$this->fitsKeyFormat($id)) {
                continue;
            }
            $norm = strtolower($id);
            if (!isset($seen[$norm])) {
                $seen[$norm] = true;
                $validIds[] = $id;
            }
        }
        if ($validIds === []) {
            return [];
        }

        /** @var class-string<Node> $model */
        $model = $this->vaulterConfig->model('node');
        $rows = $model::query()
            ->whereIn('id', $validIds)
            ->whereNull('trashed_at')
            ->where('tenant_id', $company)
            ->get();

        $byId = [];
        foreach ($rows as $node) {
            if ($node instanceof Node) {
                $byId[strtolower((string) $node->getKey())] = $node;
            }
        }

        $visible = [];
        foreach ($ids as $id) {
            $node = $byId[strtolower($id)] ?? null;
            if ($node instanceof Node && $node->tenant_id === $company && $node->trashed_at === null) {
                $visible[$id] = $node;
            }
        }

        return $visible;
    }

    private function fitsKeyFormat(string $value): bool
    {
        return match ($this->ids->hostKeys) {
            'uuid' => preg_match('/\A[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}\z/D', $value) === 1,
            'ulid' => preg_match('/\A[0-9A-HJKMNP-TV-Z]{26}\z/', $value) === 1,
            'bigint' => preg_match('/\A[0-9]+\z/D', $value) === 1,
            default => true,
        };
    }
}
