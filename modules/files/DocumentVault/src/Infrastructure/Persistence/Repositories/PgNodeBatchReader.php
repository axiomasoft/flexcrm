<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Repositories;

use FlexChassis\Kernel\Scope\ScopeContext;
use Vaulter\Configuration\IdsOptions;
use Vaulter\Drive\Configuration\DriveOptions;
use Vaulter\Drive\Models\Node;
use Vaulter\Drive\Tenancy\TenancyBoundary;
use Vaulter\Support\Identity;

/**
 * One primary-key read for a wire node batch. The predicate is the same one
 * NodeReadRepository::find() applies, plus the caller's live-row and company checks.
 */
final readonly class PgNodeBatchReader
{
    public function __construct(
        private DriveOptions $drives,
        private TenancyBoundary $tenancy,
        private IdsOptions $ids,
    ) {}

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

        $modelClass = $this->drives->model('node');
        $probe = new $modelClass();
        $eligible = [];
        foreach ($ids as $id) {
            if (Identity::fitsKey($probe, $id)) {
                $eligible[] = $id;
            }
        }
        if ($eligible === []) {
            return [];
        }

        $rows = $this->tenancy->constrain($modelClass::query())
            ->where($probe->qualifyColumn('tenant_id'), $company)
            ->whereNull($probe->qualifyColumn('trashed_at'))
            ->whereKey($eligible)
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
