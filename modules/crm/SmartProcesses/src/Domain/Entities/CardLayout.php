<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Domain\Entities;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

/**
 * Deterministic CardLayout profile (`smart_process.card_layouts`) defining tabs,
 * kanban previews, quick-create fields, and guest-safe fields per `(company_id, entity_type, pipeline_id, active_role_id)`.
 */
final readonly class CardLayout
{
    private const string ENTITY_TYPE_PATTERN = '/\A[a-z][a-z0-9_]{1,31}\.[a-z][a-z0-9_]{1,47}\z/';

    /**
     * @param list<array<string, mixed>> $tabsSchema
     * @param list<string> $kanbanPreviewFields
     * @param list<string> $quickCreateFields
     * @param list<string> $guestSafeFields
     */
    public function __construct(
        public string $id,
        public string $companyId,
        public string $entityType,
        public ?string $pipelineId,
        public ?string $activeRoleId,
        public array $tabsSchema = [],
        public array $kanbanPreviewFields = [],
        public array $quickCreateFields = [],
        public array $guestSafeFields = [],
        public string $updatedAt = '',
    ) {
        if (preg_match(self::ENTITY_TYPE_PATTERN, $entityType) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'smart_process.invalid_entity_type_key',
                detail: sprintf('CardLayout entity_type "%s" is malformed.', $entityType),
            );
        }

        foreach ($tabsSchema as $tab) {
            if (! is_string($tab['key'] ?? null) || trim($tab['key']) === '') {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'smart_process.invalid_card_layout',
                    detail: 'Every tab in tabs_schema must declare a non-empty string "key".',
                );
            }
            if (! is_string($tab['title'] ?? null) || trim($tab['title']) === '') {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'smart_process.invalid_card_layout',
                    detail: 'Every tab in tabs_schema must declare a non-empty string "title".',
                );
            }
            $sections = $tab['sections'] ?? null;
            if ($sections !== null && ! is_array($sections)) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'smart_process.invalid_card_layout',
                    detail: 'Tab "sections" must be an array when present.',
                );
            }
        }
    }

    /**
     * Deterministically selects the most specific CardLayout matching `(pipelineId, activeRoleId)`:
     * 1. Exact `(pipelineId, activeRoleId)`
     * 2. Pipeline default `(pipelineId, null)`
     * 3. Role default `(null, activeRoleId)`
     * 4. Global default `(null, null)`
     *
     * @param list<self> $layouts
     */
    #[\NoDiscard]
    public static function selectBest(array $layouts, ?string $pipelineId, ?string $activeRoleId): ?self
    {
        $candidates = [
            0 => null,
            1 => null,
            2 => null,
            3 => null,
        ];

        foreach ($layouts as $layout) {
            if ($pipelineId !== null && $activeRoleId !== null
                && $layout->pipelineId === $pipelineId && $layout->activeRoleId === $activeRoleId) {
                $candidates[0] ??= $layout;
            } elseif ($pipelineId !== null && $layout->pipelineId === $pipelineId && $layout->activeRoleId === null) {
                $candidates[1] ??= $layout;
            } elseif ($activeRoleId !== null && $layout->pipelineId === null && $layout->activeRoleId === $activeRoleId) {
                $candidates[2] ??= $layout;
            } elseif ($layout->pipelineId === null && $layout->activeRoleId === null) {
                $candidates[3] ??= $layout;
            }
        }

        foreach ($candidates as $match) {
            if ($match instanceof self) {
                return $match;
            }
        }

        return null;
    }

    /**
     * Recursively projects custom_fields under 4-contour FLS rules:
     * - `hidden` fields are stripped completely (including inside nested tabs/sections)
     * - `masked` fields are masked deterministically and recorded in `_fls_masked_fields`
     * - Guests only see fields explicitly listed in `guestSafeFields`
     *
     * @param array<string, mixed> $customFields
     * @param array<string, array{read_access: string, write_access: string, query_access: string, export_mcp_rag_access: string, mask_strategy?: ?string}> $flsByFieldUid
     * @return array{
     *     fields: array<string, mixed>,
     *     tabs: list<array<string, mixed>>,
     *     kanban_preview_fields: list<string>,
     *     quick_create_fields: list<string>,
     *     guest_safe_fields: list<string>,
     *     _fls_masked_fields: list<string>
     * }
     */
    #[\NoDiscard]
    public function projectFieldsWithFls(
        array $customFields,
        array $flsByFieldUid,
        bool $isGuest = false,
        bool $isExportOrMcp = false,
    ): array {
        $projected = [];
        $maskedFields = [];
        $hiddenFields = [];

        $guestLookup = array_fill_keys($this->guestSafeFields, true);

        foreach ($customFields as $fieldUid => $rawValue) {
            $uid = (string) $fieldUid;

            if ($isGuest && ! isset($guestLookup[$uid])) {
                $hiddenFields[$uid] = true;

                continue;
            }

            $policy = $flsByFieldUid[$uid] ?? null;
            $effectiveMode = $policy !== null
                ? ($isExportOrMcp ? $policy['export_mcp_rag_access'] : $policy['read_access'])
                : 'visible';

            if ($effectiveMode === 'hidden') {
                $hiddenFields[$uid] = true;

                continue;
            }

            if ($effectiveMode === 'masked') {
                $strategy = $policy['mask_strategy'] ?? 'full';
                $projected[$uid] = self::maskValue($rawValue, is_string($strategy) ? $strategy : 'full');
                $maskedFields[] = $uid;

                continue;
            }

            $projected[$uid] = $rawValue;
        }

        foreach ($flsByFieldUid as $uid => $policy) {
            $mode = $isExportOrMcp ? $policy['export_mcp_rag_access'] : $policy['read_access'];
            if ($mode === 'hidden') {
                $hiddenFields[$uid] = true;
            }
        }

        sort($maskedFields, SORT_STRING);
        $maskedFields = array_values(array_unique($maskedFields));

        $filterFieldList = static function (array $uids) use ($hiddenFields, $isGuest, $guestLookup): array {
            $result = [];
            foreach ($uids as $uid) {
                if (! is_string($uid) || isset($hiddenFields[$uid])) {
                    continue;
                }
                if ($isGuest && ! isset($guestLookup[$uid])) {
                    continue;
                }
                $result[] = $uid;
            }

            return $result;
        };

        $projectedTabs = [];
        foreach ($this->tabsSchema as $tab) {
            $projectedTabs[] = self::filterLayoutNode($tab, $filterFieldList);
        }

        return [
            'fields' => $projected,
            'tabs' => $projectedTabs,
            'kanban_preview_fields' => $filterFieldList($this->kanbanPreviewFields),
            'quick_create_fields' => $filterFieldList($this->quickCreateFields),
            'guest_safe_fields' => $filterFieldList($this->guestSafeFields),
            '_fls_masked_fields' => $maskedFields,
        ];
    }

    /**
     * @param array{id: string, company_id: string, entity_type: string, pipeline_id: ?string, active_role_id: ?string, tabs_schema: list<array<string, mixed>>, kanban_preview_fields: list<string>, quick_create_fields: list<string>, guest_safe_fields: list<string>, updated_at: string} $row
     */
    #[\NoDiscard]
    public static function fromRow(array $row): self
    {
        return new self(
            id: $row['id'],
            companyId: $row['company_id'],
            entityType: $row['entity_type'],
            pipelineId: $row['pipeline_id'],
            activeRoleId: $row['active_role_id'],
            tabsSchema: $row['tabs_schema'],
            kanbanPreviewFields: $row['kanban_preview_fields'],
            quickCreateFields: $row['quick_create_fields'],
            guestSafeFields: $row['guest_safe_fields'],
            updatedAt: $row['updated_at'],
        );
    }

    /**
     * @return array{id: string, company_id: string, entity_type: string, pipeline_id: ?string, active_role_id: ?string, tabs_schema: list<array<string, mixed>>, kanban_preview_fields: list<string>, quick_create_fields: list<string>, guest_safe_fields: list<string>, updated_at: string}
     */
    #[\NoDiscard]
    public function toRow(): array
    {
        return [
            'id' => $this->id,
            'company_id' => $this->companyId,
            'entity_type' => $this->entityType,
            'pipeline_id' => $this->pipelineId,
            'active_role_id' => $this->activeRoleId,
            'tabs_schema' => $this->tabsSchema,
            'kanban_preview_fields' => $this->kanbanPreviewFields,
            'quick_create_fields' => $this->quickCreateFields,
            'guest_safe_fields' => $this->guestSafeFields,
            'updated_at' => $this->updatedAt,
        ];
    }

    private static function maskValue(mixed $value, string $strategy): ?string
    {
        if ($value === null) {
            return null;
        }

        if (! is_string($value)) {
            return '***';
        }

        if ($strategy === 'email_domain') {
            return preg_match('/\A[^@\s]+@([a-z0-9.-]+)\z/i', $value, $parts) === 1
                ? '***@'.strtolower($parts[1])
                : '***';
        }

        if ($strategy === 'phone_last4' || $strategy === 'inn_tail') {
            $digits = (string) preg_replace('/[^0-9]/', '', $value);
            $tail = $strategy === 'phone_last4' ? 4 : 3;

            return strlen($digits) > $tail ? '***'.substr($digits, -$tail) : '***';
        }

        return '***';
    }

    /**
     * @param array<string, mixed> $node
     * @param Closure(array<array-key, mixed>): list<string> $filterFieldList
     * @return array<string, mixed>
     */
    private static function filterLayoutNode(array $node, Closure $filterFieldList): array
    {
        $projectedNode = $node;
        if (isset($node['fields']) && is_array($node['fields'])) {
            $projectedNode['fields'] = $filterFieldList($node['fields']);
        }
        if (isset($node['sections']) && is_array($node['sections'])) {
            $projectedSections = [];
            foreach ($node['sections'] as $section) {
                if (! is_array($section)) {
                    continue;
                }
                /** @var array<string, mixed> $section */
                $projectedSections[] = self::filterLayoutNode($section, $filterFieldList);
            }
            $projectedNode['sections'] = $projectedSections;
        }

        return $projectedNode;
    }
}
