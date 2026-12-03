<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Domain\Services;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\SavedViews\Domain\Contracts\FilterNode;
use FlexCrm\Modules\SavedViews\Domain\Contracts\FilterQuerySpec;
use FlexCrm\Modules\SavedViews\Domain\Contracts\SanitizedViewQuery;
use FlexCrm\Modules\SavedViews\Domain\Contracts\SortSpecItem;
use FlexCrm\Modules\SavedViews\Domain\ValueObjects\FlsQuerySanitizeMode;
use FlexCrm\Sdk\Access\FieldAccessMode;

/**
 * Anti-oracle FLS query AST sanitizer (`ADR-N19`, `domains/03` §3.3).
 *
 * - `DirectReject403`: rejects any filter or sort referencing a `HIDDEN` field with HTTP 403 (`views.fls_hidden_field_forbidden`).
 * - `SanitizeForSharedView`: strips `HIDDEN` filter predicates, sort keys, and display columns,
 *   and records `MASKED` fields for response masking without leaking hidden distribution.
 */
final readonly class ViewAstFlsSanitizer
{
    /**
     * Collects all field keys referenced anywhere in the query specification.
     *
     * @return list<string>
     */
    #[\NoDiscard]
    public function collectReferencedFields(FilterQuerySpec $spec): array
    {
        $fields = [];
        $this->collectFromNode($spec->filter, $fields);

        foreach ($spec->sortSpec as $sort) {
            $fields[$sort->field] = true;
        }

        foreach ($spec->displayFields as $field) {
            $fields[$field] = true;
        }

        $result = array_keys($fields);
        sort($result, SORT_STRING);

        return $result;
    }

    /**
     * @param array<string, FieldAccessMode> $fieldModes Map of field key -> FLS mode (missing defaults fail-closed to HIDDEN)
     */
    #[\NoDiscard]
    public function sanitize(
        FilterQuerySpec $spec,
        array $fieldModes,
        FlsQuerySanitizeMode $mode,
    ): SanitizedViewQuery {
        /** @var array<string, true> $masked */
        $masked = [];
        /** @var array<string, true> $strippedHidden */
        $strippedHidden = [];

        $sanitizedFilter = $this->sanitizeNode($spec->filter, $fieldModes, $mode, $masked, $strippedHidden)
            ?? FilterNode::group('and', []);

        /** @var list<SortSpecItem> $sanitizedSorts */
        $sanitizedSorts = [];
        foreach ($spec->sortSpec as $sort) {
            $access = $fieldModes[$sort->field] ?? FieldAccessMode::HIDDEN;
            if ($access === FieldAccessMode::HIDDEN) {
                if ($mode === FlsQuerySanitizeMode::DirectReject403) {
                    throw new DomainProblem(
                        category: ProblemCategory::Authorization,
                        errorCode: 'views.fls_hidden_field_forbidden',
                        detail: sprintf('Sort field "%s" is forbidden by field-level security policy.', $sort->field),
                        context: ['field' => $sort->field, 'clause' => 'sort'],
                    );
                }
                $strippedHidden[$sort->field] = true;

                continue;
            }

            if ($access === FieldAccessMode::MASKED) {
                $masked[$sort->field] = true;
                if ($mode === FlsQuerySanitizeMode::DirectReject403) {
                    throw new DomainProblem(
                        category: ProblemCategory::Authorization,
                        errorCode: 'views.fls_masked_field_forbidden',
                        detail: sprintf('Sort field "%s" is masked by field-level security policy and cannot be used for sorting.', $sort->field),
                        context: ['field' => $sort->field, 'clause' => 'sort'],
                    );
                }

                // Prevent ordering inference on masked fields in shared views
                continue;
            }

            $sanitizedSorts[] = $sort;
        }

        /** @var list<string> $sanitizedDisplay */
        $sanitizedDisplay = [];
        foreach ($spec->displayFields as $field) {
            $access = $fieldModes[$field] ?? FieldAccessMode::HIDDEN;
            if ($access === FieldAccessMode::HIDDEN) {
                $strippedHidden[$field] = true;

                continue;
            }
            if ($access === FieldAccessMode::MASKED) {
                $masked[$field] = true;
            }
            $sanitizedDisplay[] = $field;
        }

        $maskedList = array_keys($masked);
        sort($maskedList, SORT_STRING);

        $strippedList = array_keys($strippedHidden);
        sort($strippedList, SORT_STRING);

        return new SanitizedViewQuery(
            spec: new FilterQuerySpec(
                filter: $sanitizedFilter,
                sortSpec: $sanitizedSorts,
                displayFields: $sanitizedDisplay,
                creatorTimezone: $spec->creatorTimezone,
            ),
            maskedFields: $maskedList,
            strippedHiddenFields: $strippedList,
        );
    }

    /**
     * @param array<string, true> $fields
     */
    private function collectFromNode(FilterNode $node, array &$fields): void
    {
        if ($node->isGroup()) {
            foreach ($node->items as $child) {
                $this->collectFromNode($child, $fields);
            }

            return;
        }

        if ($node->field !== null && $node->field !== '') {
            $fields[$node->field] = true;
        }
    }

    /**
     * @param array<string, FieldAccessMode> $fieldModes
     * @param array<string, true> $masked
     * @param array<string, true> $strippedHidden
     */
    private function sanitizeNode(
        FilterNode $node,
        array $fieldModes,
        FlsQuerySanitizeMode $mode,
        array &$masked,
        array &$strippedHidden,
    ): ?FilterNode {
        if ($node->isGroup()) {
            if ($node->items === []) {
                return $node;
            }

            $kept = [];
            foreach ($node->items as $child) {
                $sanitizedChild = $this->sanitizeNode($child, $fieldModes, $mode, $masked, $strippedHidden);
                if ($sanitizedChild !== null) {
                    $kept[] = $sanitizedChild;
                }
            }

            if ($kept === []) {
                return null;
            }

            return FilterNode::group($node->combinator ?? 'and', $kept);
        }

        $field = $node->field ?? '';
        $access = $fieldModes[$field] ?? FieldAccessMode::HIDDEN;

        if ($access === FieldAccessMode::HIDDEN) {
            if ($mode === FlsQuerySanitizeMode::DirectReject403) {
                throw new DomainProblem(
                    category: ProblemCategory::Authorization,
                    errorCode: 'views.fls_hidden_field_forbidden',
                    detail: sprintf('Filter field "%s" is forbidden by field-level security policy.', $field),
                    context: ['field' => $field, 'clause' => 'filter'],
                );
            }
            $strippedHidden[$field] = true;

            return null;
        }

        if ($access === FieldAccessMode::MASKED) {
            $masked[$field] = true;
            if ($mode === FlsQuerySanitizeMode::DirectReject403) {
                throw new DomainProblem(
                    category: ProblemCategory::Authorization,
                    errorCode: 'views.fls_masked_field_forbidden',
                    detail: sprintf('Filter field "%s" is masked by field-level security policy and cannot be queried.', $field),
                    context: ['field' => $field, 'clause' => 'filter'],
                );
            }

            // Strip predicates on masked fields on shared views so hidden distribution cannot be probed
            return null;
        }

        return $node;
    }
}
