<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Infrastructure\AzGuard;

use AzGuard\Context\AssignmentScopeRuntime;
use AzGuard\Contracts\Scopes\AssignmentScopeDefinition;
use AzGuard\Contracts\Scopes\QueryableAssignmentScopeDefinition;
use AzGuard\Contracts\Scopes\QueryableAssignmentScopeEvaluator;
use AzGuard\Contracts\Scopes\ResolvedAssignmentScope;
use AzGuard\Exceptions\Definitions\DefinitionException;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Live `AzGuard\Contracts\Scopes\QueryableAssignmentScopeEvaluator` for org structure (`account`,
 * `company`, `department_subtree`, `department`) with adaptive PG 19 SQL narrowing (`S05 §2.1`, `S05 §3.5`):
 * - `count($departmentIds) <= 128`: `department_id = ANY(?::uuid[])` (B-tree Bitmap Index Scan)
 * - `count($departmentIds) > 128`: `dept_path <@ ?::ext.ltree` (GiST `gist_ltree_ops(siglen=128)`)
 *
 * Always returns `true` from `eligibleContexts()` to prevent `VisibilityNotSupportedException 'scope_query'`
 * and the 1000-runtime budget ceiling.
 */
final readonly class OrgLtreeAssignmentScopeEvaluator implements QueryableAssignmentScopeEvaluator
{
    public const int ADAPTIVE_ID_THRESHOLD = 128;

    /** @var list<string> */
    public const array SUPPORTED_SCOPE_TYPES = [
        'account',
        'company',
        'department_subtree',
        'department',
    ];

    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';
    private const string LTREE_PATTERN = '/\A[A-Za-z0-9_]+(?:\.[A-Za-z0-9_]+)*\z/';

    /**
     * @param ?Closure(AssignmentScopeRuntime): array{department_ids?: list<string>, ltree_roots?: list<string>, company_ids?: list<string>, scope_kind?: string} $scopeDataResolver
     */
    public function __construct(
        private ?Closure $scopeDataResolver = null,
    ) {}

    public function validate(AssignmentScopeDefinition $definition, ?AssignmentScopeDefinition $registered): void
    {
        if (!in_array($definition->type(), self::SUPPORTED_SCOPE_TYPES, true)) {
            throw new DefinitionException(sprintf(
                'OrgLtreeAssignmentScopeEvaluator does not support scope type "%s".',
                $definition->type(),
            ));
        }

        if ($registered !== null && $registered->model() !== $definition->model()) {
            throw new DefinitionException(sprintf(
                'Conflicting model binding for org scope alias "%s".',
                $definition->type(),
            ));
        }
    }

    public function allows(AssignmentScopeRuntime $runtime, ResolvedAssignmentScope $resolved): bool
    {
        if (!$runtime->scope->tenant->equals($resolved->tenant)) {
            return false;
        }

        $data = $this->resolveScopeData($runtime);
        $scopeKind = $data['scope_kind'];

        if ($scopeKind === 'account') {
            return true;
        }

        if ($scopeKind === 'company') {
            $companyId = $this->extractCompanyId($resolved);

            return $companyId !== null && in_array($companyId, $data['company_ids'], true);
        }

        if ($scopeKind === 'department_subtree' || $scopeKind === 'department') {
            $deptId = $this->extractDepartmentId($resolved);
            if ($deptId !== null && in_array($deptId, $data['department_ids'], true)) {
                return true;
            }

            $candidatePath = $this->extractDeptPath($resolved);
            if ($candidatePath !== null && $data['ltree_roots'] !== []) {
                foreach ($data['ltree_roots'] as $rootPath) {
                    if (self::isLtreeDescendantOrEqual($candidatePath, $rootPath)) {
                        return true;
                    }
                }
            }

            return false;
        }

        return false;
    }

    public function allowsMany(array $checks): array
    {
        $results = [];
        foreach ($checks as [$runtime, $resolved]) {
            $results[] = $this->allows($runtime, $resolved);
        }

        return $results;
    }

    /**
     * @param Builder<Model> $contexts
     */
    public function eligibleContexts(
        AssignmentScopeRuntime $runtime,
        QueryableAssignmentScopeDefinition $definition,
        Builder $contexts,
    ): bool {
        $data = $this->resolveScopeData($runtime);
        $scopeKind = $data['scope_kind'];

        if ($scopeKind === 'account') {
            return true;
        }

        if ($scopeKind === 'company') {
            $companyIds = self::validUuids($data['company_ids']);
            if ($companyIds === []) {
                $contexts->whereRaw('1 = 0');

                return true;
            }

            $contexts->whereRaw('company_id = ANY(?::uuid[])', [self::pgUuidArrayLiteral($companyIds)]);

            return true;
        }

        $departmentIds = self::validUuids($data['department_ids']);
        $ltreeRoots = self::validLtrees($data['ltree_roots']);

        if ($departmentIds !== [] && count($departmentIds) <= self::ADAPTIVE_ID_THRESHOLD) {
            $contexts->whereRaw('department_id = ANY(?::uuid[])', [self::pgUuidArrayLiteral($departmentIds)]);

            return true;
        }

        if ($ltreeRoots !== []) {
            $contexts->where(static function (Builder $query) use ($ltreeRoots): void {
                foreach ($ltreeRoots as $root) {
                    $query->orWhereRaw('dept_path <@ ?::ext.ltree', [$root]);
                }
            });

            return true;
        }

        if ($departmentIds !== []) {
            $contexts->whereRaw('department_id = ANY(?::uuid[])', [self::pgUuidArrayLiteral($departmentIds)]);

            return true;
        }

        $contexts->whereRaw('1 = 0');

        return true;
    }

    /**
     * Pure-PHP ltree `<@` semantics: true when `$candidate` equals `$ancestor` or is a strict descendant.
     */
    public static function isLtreeDescendantOrEqual(string $candidate, string $ancestor): bool
    {
        if (preg_match(self::LTREE_PATTERN, $candidate) !== 1 || preg_match(self::LTREE_PATTERN, $ancestor) !== 1) {
            return false;
        }

        return $candidate === $ancestor || str_starts_with($candidate, $ancestor.'.');
    }

    /**
     * @return array{department_ids: list<string>, ltree_roots: list<string>, company_ids: list<string>, scope_kind: string}
     */
    private function resolveScopeData(AssignmentScopeRuntime $runtime): array
    {
        if ($this->scopeDataResolver !== null) {
            $custom = ($this->scopeDataResolver)($runtime);

            return [
                'department_ids' => array_values($custom['department_ids'] ?? []),
                'ltree_roots' => array_values($custom['ltree_roots'] ?? []),
                'company_ids' => array_values($custom['company_ids'] ?? []),
                'scope_kind' => (string) ($custom['scope_kind'] ?? 'department_subtree'),
            ];
        }

        $fields = $runtime->grant?->fields() ?? [];
        $proposed = $runtime->proposed;
        $merged = array_merge($fields, $proposed);

        $scopeKind = is_string($merged['scope_kind'] ?? null) ? $merged['scope_kind'] : 'department_subtree';

        $departmentIds = [];
        if (is_array($merged['department_ids'] ?? null)) {
            foreach ($merged['department_ids'] as $id) {
                if (is_string($id) && $id !== '') {
                    $departmentIds[] = $id;
                }
            }
        }

        $ltreeRoots = [];
        if (is_string($merged['scope_ltree'] ?? null) && $merged['scope_ltree'] !== '') {
            $ltreeRoots[] = $merged['scope_ltree'];
        }
        if (is_array($merged['ltree_roots'] ?? null)) {
            foreach ($merged['ltree_roots'] as $path) {
                if (is_string($path) && $path !== '') {
                    $ltreeRoots[] = $path;
                }
            }
        }

        $companyIds = [];
        if (is_string($merged['scope_company_id'] ?? null) && $merged['scope_company_id'] !== '') {
            $companyIds[] = $merged['scope_company_id'];
        }
        if (is_array($merged['company_ids'] ?? null)) {
            foreach ($merged['company_ids'] as $cid) {
                if (is_string($cid) && $cid !== '') {
                    $companyIds[] = $cid;
                }
            }
        }

        return [
            'department_ids' => array_values(array_unique($departmentIds)),
            'ltree_roots' => array_values(array_unique($ltreeRoots)),
            'company_ids' => array_values(array_unique($companyIds)),
            'scope_kind' => $scopeKind,
        ];
    }

    private function extractCompanyId(ResolvedAssignmentScope $resolved): ?string
    {
        if ($resolved->ref->type() === 'company') {
            return $resolved->ref->id();
        }
        $attr = $resolved->record?->getAttribute('company_id');

        return is_string($attr) && $attr !== '' ? $attr : null;
    }

    private function extractDepartmentId(ResolvedAssignmentScope $resolved): ?string
    {
        if ($resolved->ref->type() === 'department') {
            return $resolved->ref->id();
        }
        $attr = $resolved->record?->getAttribute('department_id') ?? $resolved->record?->getAttribute('id');

        return is_string($attr) && $attr !== '' ? $attr : null;
    }

    private function extractDeptPath(ResolvedAssignmentScope $resolved): ?string
    {
        if ($resolved->ref->type() === 'department_subtree' && $resolved->ref->id() !== null) {
            return $resolved->ref->id();
        }
        foreach (['dept_path', 'org_path', 'path'] as $col) {
            $value = $resolved->record?->getAttribute($col);
            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return null;
    }

    /**
     * @param list<string> $candidates
     * @return list<string>
     */
    private static function validUuids(array $candidates): array
    {
        $valid = [];
        foreach ($candidates as $candidate) {
            if (preg_match(self::UUID_PATTERN, $candidate) === 1) {
                $valid[] = strtolower($candidate);
            }
        }

        return array_values(array_unique($valid));
    }

    /**
     * @param list<string> $candidates
     * @return list<string>
     */
    private static function validLtrees(array $candidates): array
    {
        $valid = [];
        foreach ($candidates as $candidate) {
            if (preg_match(self::LTREE_PATTERN, $candidate) === 1) {
                $valid[] = $candidate;
            }
        }

        return array_values(array_unique($valid));
    }

    /**
     * @param list<string> $uuids
     */
    private static function pgUuidArrayLiteral(array $uuids): string
    {
        return '{'.implode(',', $uuids).'}';
    }
}
