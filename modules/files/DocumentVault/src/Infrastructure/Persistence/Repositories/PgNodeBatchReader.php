<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Repositories;

use FlexChassis\Kernel\Scope\ScopeContext;
use Vaulter\Configuration\IdsOptions;
use Vaulter\Drive\Models\Node;
use Vaulter\Drive\Repositories\NodeReadRepository;

/** Keep input order and the caller's original keys in the wire response. */
final readonly class PgNodeBatchReader
{
    public function __construct(private NodeReadRepository $nodes, private IdsOptions $ids) {}

    /**
     * @param list<string> $ids
     * @return array<string, Node>
     */
    public function findVisible(ScopeContext $scope, array $ids): array
    {
        $company = $scope->scopeId;
        if (!is_string($company) || !$this->companyFits($company) || $ids === []) {
            return [];
        }

        $rows = $this->nodes->liveByIds($ids)->where('tenant_id', $company)->get();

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

    private function companyFits(string $company): bool
    {
        return match ($this->ids->hostKeys) {
            'uuid' => preg_match('/\A[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}\z/D', $company) === 1,
            'ulid' => preg_match('/\A[0-9A-HJKMNP-TV-Z]{26}\z/', $company) === 1,
            'bigint' => preg_match('/\A[0-9]+\z/D', $company) === 1,
            default => true,
        };
    }
}
