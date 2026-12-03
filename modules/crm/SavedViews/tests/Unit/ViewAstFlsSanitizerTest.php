<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Tests\Unit;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\SavedViews\Domain\Contracts\FilterQuerySpec;
use FlexCrm\Modules\SavedViews\Domain\Services\ViewAstFlsSanitizer;
use FlexCrm\Modules\SavedViews\Domain\ValueObjects\FlsQuerySanitizeMode;
use FlexCrm\Sdk\Access\FieldAccessMode;
use PHPUnit\Framework\TestCase;

final class ViewAstFlsSanitizerTest extends TestCase
{
    public function test_shared_view_sanitizes_hidden_sort_and_reports_masked_fields(): void
    {
        $sanitizer = new ViewAstFlsSanitizer();

        $spec = FilterQuerySpec::fromArrays(
            filterAst: [
                'combinator' => 'and',
                'items' => [
                    ['field' => 'status', 'op' => 'eq', 'value' => 'open'],
                    ['field' => 'margin_pct', 'op' => 'gt', 'value' => 15],
                ],
            ],
            sortSpec: [
                ['field' => 'margin_pct', 'direction' => 'desc'],
                ['field' => 'title', 'direction' => 'asc'],
            ],
            displayFields: ['title', 'status', 'phone', 'margin_pct'],
            creatorTimezone: 'Europe/Moscow',
        );

        $fieldModes = [
            'status' => FieldAccessMode::READ_ONLY,
            'title' => FieldAccessMode::EDITABLE,
            'phone' => FieldAccessMode::MASKED,
            'margin_pct' => FieldAccessMode::HIDDEN,
        ];

        $result = $sanitizer->sanitize($spec, $fieldModes, FlsQuerySanitizeMode::SanitizeForSharedView);

        // Hidden predicate & hidden sort & hidden display column are stripped without 403
        self::assertSame(['margin_pct'], $result->strippedHiddenFields);
        self::assertSame(['phone'], $result->maskedFields);
        self::assertSame(['title', 'status', 'phone'], $result->spec->displayFields);
        self::assertCount(1, $result->spec->sortSpec);
        self::assertSame('title', $result->spec->sortSpec[0]->field);

        $compiledFilter = $result->spec->filter->toArray();
        self::assertCount(1, $compiledFilter['items']);
        self::assertSame('status', $compiledFilter['items'][0]['field']);
    }

    public function test_direct_query_on_hidden_field_rejects_403_anti_oracle(): void
    {
        $sanitizer = new ViewAstFlsSanitizer();

        // 1. Hidden field inside filter predicate -> 403 views.fls_hidden_field_forbidden
        $filterSpec = FilterQuerySpec::fromArrays(
            filterAst: [
                'combinator' => 'and',
                'items' => [
                    ['field' => 'salary', 'op' => 'gte', 'value' => 100000],
                ],
            ],
            displayFields: ['title'],
        );

        $modes = [
            'title' => FieldAccessMode::READ_ONLY,
            'salary' => FieldAccessMode::HIDDEN,
        ];

        try {
            $ignored = $sanitizer->sanitize($filterSpec, $modes, FlsQuerySanitizeMode::DirectReject403);
            unset($ignored);
            self::fail('Expected 403 DomainProblem on hidden filter field.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('views.fls_hidden_field_forbidden', $problem->errorCode);
        }

        // 2. Hidden field inside ORDER BY -> 403 views.fls_hidden_field_forbidden
        $sortSpec = FilterQuerySpec::fromArrays(
            filterAst: ['combinator' => 'and', 'items' => []],
            sortSpec: [['field' => 'salary', 'direction' => 'desc']],
            displayFields: ['title'],
        );

        try {
            $ignored = $sanitizer->sanitize($sortSpec, $modes, FlsQuerySanitizeMode::DirectReject403);
            unset($ignored);
            self::fail('Expected 403 DomainProblem on hidden sort field.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('views.fls_hidden_field_forbidden', $problem->errorCode);
        }

        // 3. Masked field inside direct filter or ORDER BY -> 403 views.fls_masked_field_forbidden (anti-oracle)
        $maskedModes = [
            'title' => FieldAccessMode::READ_ONLY,
            'phone' => FieldAccessMode::MASKED,
        ];
        $maskedFilter = FilterQuerySpec::fromArrays(
            filterAst: [
                'combinator' => 'and',
                'items' => [['field' => 'phone', 'op' => 'contains', 'value' => '999']],
            ],
            displayFields: ['title', 'phone'],
        );

        try {
            $ignored = $sanitizer->sanitize($maskedFilter, $maskedModes, FlsQuerySanitizeMode::DirectReject403);
            unset($ignored);
            self::fail('Expected 403 DomainProblem on masked filter field.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('views.fls_masked_field_forbidden', $problem->errorCode);
        }

        $maskedSort = FilterQuerySpec::fromArrays(
            filterAst: ['combinator' => 'and', 'items' => []],
            sortSpec: [['field' => 'phone', 'direction' => 'asc']],
            displayFields: ['title', 'phone'],
        );

        try {
            $ignored = $sanitizer->sanitize($maskedSort, $maskedModes, FlsQuerySanitizeMode::DirectReject403);
            unset($ignored);
            self::fail('Expected 403 DomainProblem on masked sort field.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('views.fls_masked_field_forbidden', $problem->errorCode);
        }
    }
}
