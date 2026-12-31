<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Settings\Domain\Services;

use FlexCMS\Kernel\Problem\DomainProblem;
use FlexCMS\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Settings\Domain\Entities\CascadeResolutionStep;
use FlexCrm\Modules\Settings\Domain\Entities\SettingOverride;
use FlexCMS\Sdk\Settings\CascadeEvaluator;
use FlexCMS\Sdk\Settings\CrmSettingsHierarchy;
use FlexCMS\Sdk\Settings\SettingDefinition;
use FlexCMS\Sdk\Settings\SettingOverrideLayer;
use FlexCMS\Sdk\Settings\SettingsScopeHierarchy;
use FlexCMS\Sdk\Settings\SettingsScopeLevel;

final readonly class SettingsCascadeResolver
{
    public const string REDACTED_SECRET = '[REDACTED]';

    public function __construct(
        private CascadeEvaluator $evaluator = new CascadeEvaluator(),
        private SettingsScopeHierarchy $hierarchy = new CrmSettingsHierarchy(),
    ) {}

    public function hierarchy(): SettingsScopeHierarchy
    {
        return $this->hierarchy;
    }

    /**
     * Evaluates the 7-level cascade (`global -> plan_app -> account -> company -> department(ltree) -> active_role -> user`)
     * delegating top-level precedence to `FlexCMS\Sdk\Settings\CascadeEvaluator`.
     *
     * @param list<SettingOverride> $overrides
     * @return array{
     *     value: mixed,
     *     effective_level: SettingsScopeLevel,
     *     effective_scope_ref: string,
     *     locked: bool,
     *     locked_by_level: ?SettingsScopeLevel,
     *     steps: list<CascadeResolutionStep>,
     *     winning_override: ?SettingOverride
     * }
     */
    #[\NoDiscard]
    public function resolve(
        SettingDefinition $definition,
        array $overrides,
        ?string $targetDeptPath = null,
        bool $maskSecrets = true,
    ): array {
        /** @var array<int, list<SettingOverride>> $grouped */
        $grouped = [];
        foreach (SettingsScopeLevel::cases() as $case) {
            $grouped[$case->value] = [];
        }

        foreach ($overrides as $override) {
            if ($override->scopeLevel === SettingsScopeLevel::DEPARTMENT) {
                if ($override->deptPath === null || $override->deptPath === '') {
                    continue;
                }
                if ($targetDeptPath !== null && ! self::isLtreeAncestorOrSelf($override->deptPath, $targetDeptPath)) {
                    continue;
                }
            }
            $grouped[$override->scopeLevel->value][] = $override;
        }

        foreach ($grouped as $levelVal => $bucket) {
            if ($levelVal === SettingsScopeLevel::DEPARTMENT->value) {
                usort($bucket, static function (SettingOverride $a, SettingOverride $b): int {
                    $depthA = self::ltreeDepth($a->deptPath ?? '');
                    $depthB = self::ltreeDepth($b->deptPath ?? '');
                    if ($depthA !== $depthB) {
                        return $depthA <=> $depthB;
                    }

                    return strcmp($a->deptPath ?? '', $b->deptPath ?? '');
                });
                if ($targetDeptPath === null && $bucket !== []) {
                    $linearChain = [];
                    $lastPath = null;
                    foreach ($bucket as $candidate) {
                        $path = $candidate->deptPath ?? '';
                        if ($lastPath === null || self::isLtreeAncestorOrSelf($lastPath, $path)) {
                            $linearChain[] = $candidate;
                            $lastPath = $path;
                        }
                    }
                    $bucket = $linearChain;
                }
            } else {
                usort(
                    $bucket,
                    static fn (SettingOverride $a, SettingOverride $b): int => strcmp($a->scopeRef, $b->scopeRef),
                );
            }
            $grouped[$levelVal] = $bucket;
        }

        // Collapse multi-node department chain + single-node levels into SDK SettingOverrideLayer list
        /** @var list<SettingOverrideLayer> $sdkLayers */
        $sdkLayers = [];
        /** @var array<int, SettingOverride> $winningPerLevel */
        $winningPerLevel = [];

        foreach (SettingsScopeLevel::cases() as $level) {
            $bucket = $grouped[$level->value];
            if ($bucket === []) {
                continue;
            }

            if ($level !== SettingsScopeLevel::DEPARTMENT) {
                $chosen = $bucket[count($bucket) - 1];
                $winningPerLevel[$level->value] = $chosen;
                $sdkLayers[] = new SettingOverrideLayer(
                    level: $level,
                    scopeRef: $chosen->scopeRef,
                    value: $chosen->valueJson,
                    lockedByParent: $chosen->lockedByParent,
                );

                continue;
            }

            // Department ltree root -> leaf: first ancestor with lockedByParent freezes deeper child departments
            $chosenDept = $bucket[0];
            foreach ($bucket as $deptOverride) {
                $chosenDept = $deptOverride;
                if ($deptOverride->lockedByParent) {
                    break;
                }
            }
            $winningPerLevel[$level->value] = $chosenDept;
            $sdkLayers[] = new SettingOverrideLayer(
                level: SettingsScopeLevel::DEPARTMENT,
                scopeRef: $chosenDept->scopeRef,
                value: $chosenDept->valueJson,
                lockedByParent: $chosenDept->lockedByParent,
            );
        }

        $evaluated = $this->evaluator->evaluate($definition, $sdkLayers);
        $effectiveLevel = $evaluated['effective_level'];
        $effectiveScopeRef = $evaluated['effective_scope_ref'];
        $winningOverride = null;

        if (isset($winningPerLevel[$effectiveLevel->value])) {
            $candidateWinner = $winningPerLevel[$effectiveLevel->value];
            if ($candidateWinner->scopeRef === $effectiveScopeRef) {
                $winningOverride = $candidateWinner;
            }
        }

        $steps = $this->buildResolutionSteps(
            definition: $definition,
            grouped: $grouped,
            winningOverride: $winningOverride,
            effectiveLevel: $effectiveLevel,
            maskSecrets: $maskSecrets,
        );

        $outputValue = ($definition->secret && $maskSecrets)
            ? self::REDACTED_SECRET
            : $evaluated['value'];

        return [
            'value' => $outputValue,
            'effective_level' => $effectiveLevel,
            'effective_scope_ref' => $effectiveScopeRef,
            'locked' => $evaluated['locked'],
            'locked_by_level' => $evaluated['locked_by_level'],
            'steps' => $steps,
            'winning_override' => $winningOverride,
        ];
    }

    /**
     * @param list<SettingOverride> $overrides
     * @return list<CascadeResolutionStep>
     */
    #[\NoDiscard]
    public function explain(
        SettingDefinition $definition,
        array $overrides,
        ?string $targetDeptPath = null,
        bool $maskSecrets = true,
    ): array {
        $resolved = $this->resolve($definition, $overrides, $targetDeptPath, $maskSecrets);

        return $resolved['steps'];
    }

    /**
     * Enforces scope range (`minEditableLevel..maxOverrideLevel`) and `locked_by_parent` on all higher levels
     * and strict ancestor `ltree` department nodes before persisting a mutation.
     *
     * @param list<SettingOverride> $existingOverrides
     */
    public function assertOverrideAllowed(
        SettingDefinition $definition,
        SettingsScopeLevel $targetLevel,
        ?string $targetDeptPath,
        array $existingOverrides,
    ): void {
        if (
            $targetLevel->value < $definition->minEditableLevel->value
            || $targetLevel->value > $definition->maxOverrideLevel->value
        ) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'settings.scope_not_allowed',
                detail: sprintf(
                    'Setting "%s" cannot be overridden at scope "%s" (allowed range: %s..%s).',
                    $definition->key,
                    strtolower($targetLevel->name),
                    strtolower($definition->minEditableLevel->name),
                    strtolower($definition->maxOverrideLevel->name),
                ),
                context: [
                    'setting_key' => $definition->key,
                    'requested_scope' => strtolower($targetLevel->name),
                    'min_scope' => strtolower($definition->minEditableLevel->name),
                    'max_scope' => strtolower($definition->maxOverrideLevel->name),
                ],
            );
        }

        if ($targetLevel === SettingsScopeLevel::DEPARTMENT && ($targetDeptPath === null || $targetDeptPath === '')) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'settings.scope_not_allowed',
                detail: sprintf('Department override for "%s" requires a valid ltree department path.', $definition->key),
                context: [
                    'setting_key' => $definition->key,
                    'requested_scope' => 'department',
                ],
            );
        }

        $sorted = $existingOverrides;
        usort($sorted, static function (SettingOverride $a, SettingOverride $b): int {
            if ($a->scopeLevel->value !== $b->scopeLevel->value) {
                return $a->scopeLevel->value <=> $b->scopeLevel->value;
            }

            return self::ltreeDepth($a->deptPath ?? '') <=> self::ltreeDepth($b->deptPath ?? '');
        });

        foreach ($sorted as $existing) {
            if (! $existing->lockedByParent) {
                continue;
            }

            if ($existing->scopeLevel->value > $definition->maxOverrideLevel->value) {
                continue;
            }

            if ($existing->scopeLevel->isHigherThan($targetLevel)) {
                if (
                    $existing->scopeLevel === SettingsScopeLevel::DEPARTMENT
                    && $existing->deptPath !== null
                    && $targetDeptPath !== null
                    && ! self::isLtreeAncestorOrSelf($existing->deptPath, $targetDeptPath)
                ) {
                    continue;
                }

                throw new DomainProblem(
                    category: ProblemCategory::Authorization,
                    errorCode: 'settings.locked_by_parent',
                    detail: sprintf(
                        'Setting "%s" is locked by parent scope "%s" and cannot be modified at "%s".',
                        $definition->key,
                        strtolower($existing->scopeLevel->name),
                        strtolower($targetLevel->name),
                    ),
                    context: [
                        'setting_key' => $definition->key,
                        'locked_by_scope' => strtolower($existing->scopeLevel->name),
                        'requested_scope' => strtolower($targetLevel->name),
                    ],
                );
            }

            if (
                $targetLevel === SettingsScopeLevel::DEPARTMENT
                && $existing->scopeLevel === SettingsScopeLevel::DEPARTMENT
                && $existing->deptPath !== null
                && $targetDeptPath !== null
                && self::isStrictLtreeAncestor($existing->deptPath, $targetDeptPath)
            ) {
                throw new DomainProblem(
                    category: ProblemCategory::Authorization,
                    errorCode: 'settings.locked_by_parent',
                    detail: sprintf(
                        'Setting "%s" is locked by ancestor department "%s" and cannot be overridden on "%s".',
                        $definition->key,
                        $existing->deptPath,
                        $targetDeptPath,
                    ),
                    context: [
                        'setting_key' => $definition->key,
                        'locked_by_scope' => 'department',
                        'locked_by_dept_path' => $existing->deptPath,
                        'requested_scope' => 'department',
                    ],
                );
            }
        }
    }

    public static function isLtreeAncestorOrSelf(string $ancestorPath, string $descendantPath): bool
    {
        if ($ancestorPath === '' || $descendantPath === '') {
            return false;
        }

        return $ancestorPath === $descendantPath || str_starts_with($descendantPath, $ancestorPath.'.');
    }

    public static function isStrictLtreeAncestor(string $ancestorPath, string $descendantPath): bool
    {
        if ($ancestorPath === '' || $descendantPath === '' || $ancestorPath === $descendantPath) {
            return false;
        }

        return str_starts_with($descendantPath, $ancestorPath.'.');
    }

    private static function ltreeDepth(string $path): int
    {
        return $path === '' ? 0 : substr_count($path, '.') + 1;
    }

    /**
     * @param array<int, list<SettingOverride>> $grouped
     * @return list<CascadeResolutionStep>
     */
    private function buildResolutionSteps(
        SettingDefinition $definition,
        array $grouped,
        ?SettingOverride $winningOverride,
        SettingsScopeLevel $effectiveLevel,
        bool $maskSecrets,
    ): array {
        $steps = [];
        $parentLocked = false;

        foreach (SettingsScopeLevel::cases() as $level) {
            $bucket = $grouped[$level->value] ?? [];

            if ($level === SettingsScopeLevel::GLOBAL && $bucket === []) {
                $steps[] = new CascadeResolutionStep(
                    scopeLevel: SettingsScopeLevel::GLOBAL,
                    scopeRef: $this->hierarchy->defaultLevel(),
                    deptPath: null,
                    applied: $winningOverride === null && $effectiveLevel === SettingsScopeLevel::GLOBAL,
                    locked: false,
                    ignoredDueToParentLock: false,
                    rawOrMaskedValue: ($definition->secret && $maskSecrets) ? self::REDACTED_SECRET : $definition->defaultValue,
                );

                continue;
            }

            if ($bucket === []) {
                $steps[] = new CascadeResolutionStep(
                    scopeLevel: $level,
                    scopeRef: 'unset',
                    deptPath: null,
                    applied: false,
                    locked: false,
                    ignoredDueToParentLock: false,
                    rawOrMaskedValue: null,
                );

                continue;
            }

            foreach ($bucket as $item) {
                $withinMax = $level->value <= $definition->maxOverrideLevel->value;
                $ignoredByLock = $parentLocked && $withinMax;
                $isWinner = $winningOverride !== null && $winningOverride->id === $item->id && ! $ignoredByLock;

                $steps[] = new CascadeResolutionStep(
                    scopeLevel: $level,
                    scopeRef: $item->scopeRef,
                    deptPath: $item->deptPath,
                    applied: $isWinner,
                    locked: $item->lockedByParent,
                    ignoredDueToParentLock: $ignoredByLock,
                    rawOrMaskedValue: ($definition->secret && $maskSecrets) ? self::REDACTED_SECRET : $item->valueJson,
                );

                if ($withinMax && ! $parentLocked && $item->lockedByParent) {
                    $parentLocked = true;
                }
            }
        }

        return $steps;
    }
}
