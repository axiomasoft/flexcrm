<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\SavedViews\Domain\Contracts\CursorPage;
use FlexCrm\Modules\SavedViews\Domain\Contracts\EntityFieldDefinition;
use FlexCrm\Modules\SavedViews\Domain\Contracts\FilterQuerySpec;
use FlexCrm\Modules\SavedViews\Domain\Contracts\SanitizedViewQuery;
use FlexCrm\Modules\SavedViews\Infrastructure\Persistence\InMemoryEntityFieldCatalog;
use FlexCrm\Modules\SavedViews\Infrastructure\Sql\PgFilterAstCompiler;
use FlexCrm\Sdk\Entity\EntityTypeKey;
use PHPUnit\Framework\TestCase;

final class PgFilterAstCompilerTest extends TestCase
{
    public function test_compiles_ast_with_parameter_bindings_and_cursor_pagination(): void
    {
        $dealType = EntityTypeKey::fromString('sales.deal');
        $catalog = new InMemoryEntityFieldCatalog();
        $catalog->registerEntity(
            $dealType,
            'sales.deals',
            [
                new EntityFieldDefinition('title', 'title', 'text'),
                new EntityFieldDefinition('stage_code', 'stage_code', 'text'),
                new EntityFieldDefinition('amount_minor', 'amount_minor', 'bigint', conditionalFlsSql: 'r.owner_user_id = current_user_id()'),
                new EntityFieldDefinition('created_at', 'created_at', 'timestamptz'),
            ],
        );

        $compiler = new PgFilterAstCompiler($catalog);

        $spec = FilterQuerySpec::fromArrays(
            filterAst: [
                'combinator' => 'and',
                'items' => [
                    ['field' => 'title', 'op' => 'contains', 'value' => 'Alpha_100%'],
                    ['field' => 'stage_code', 'op' => 'in', 'value' => ['qualified', 'proposal']],
                    ['field' => 'amount_minor', 'op' => 'between', 'value' => [1000, 50000]],
                    ['field' => 'created_at', 'op' => 'eq', 'value' => 'today'],
                ],
            ],
            sortSpec: [
                ['field' => 'amount_minor', 'direction' => 'desc'],
            ],
            displayFields: ['title', 'amount_minor'],
            creatorTimezone: 'Europe/Moscow',
        );

        $sanitized = new SanitizedViewQuery($spec);
        $cursorId = '0194f3a0-1000-7000-8000-000000000042';
        $companyId = '0194f3a0-2000-7000-8000-0000000000aa';
        $page = new CursorPage(limit: 25, afterId: $cursorId, sortValues: [25000]);

        // 2026-06-15 22:30 UTC == 2026-06-16 01:30 Europe/Moscow (+03:00)
        $clock = new DateTimeImmutable('2026-06-15T22:30:00Z', new DateTimeZone('UTC'));
        $compiled = $compiler->compile($dealType, $sanitized, $page, $clock, companyIds: [
            strtoupper($companyId),
            $companyId,
            'not-a-uuid',
        ]);

        self::assertStringContainsString('FROM "sales"."deals" r', $compiled->sql);
        self::assertStringContainsString('ILIKE $1::text', $compiled->sql);
        self::assertStringContainsString('IN ($2::text, $3::text)', $compiled->sql);
        self::assertStringContainsString('BETWEEN $4::bigint AND $5::bigint', $compiled->sql);
        self::assertStringContainsString('CASE WHEN r.owner_user_id = current_user_id() THEN r."amount_minor" ELSE NULL END', $compiled->sql);
        self::assertStringContainsString('ORDER BY (CASE WHEN r.owner_user_id = current_user_id() THEN r."amount_minor" ELSE NULL END) DESC NULLS LAST, r."id" ASC', $compiled->sql);
        self::assertStringContainsString('LIMIT $12', $compiled->sql);
        self::assertStringContainsString('r."company_id" = $13::uuid', $compiled->sql);
        self::assertStringNotContainsString('company_id = ANY', $compiled->sql);

        // Verify exact Moscow midnight bounds converted to UTC ('2026-06-15T21:00:00.000000Z' .. '2026-06-16T21:00:00.000000Z')
        self::assertSame('%Alpha\\_100\\%%', $compiled->bindings[0]);
        self::assertSame('qualified', $compiled->bindings[1]);
        self::assertSame('proposal', $compiled->bindings[2]);
        self::assertSame(1000, $compiled->bindings[3]);
        self::assertSame(50000, $compiled->bindings[4]);
        self::assertSame('2026-06-15T21:00:00.000000Z', $compiled->bindings[5]);
        self::assertSame('2026-06-16T21:00:00.000000Z', $compiled->bindings[6]);
        self::assertSame(25000, $compiled->bindings[7]);
        self::assertSame(25000, $compiled->bindings[8]);
        self::assertSame($cursorId, $compiled->bindings[9]);
        self::assertSame($cursorId, $compiled->bindings[10]);
        self::assertSame(25, $compiled->bindings[11]);
        self::assertSame($companyId, $compiled->bindings[12]);
    }

    public function test_several_companies_use_any_and_a_proof_without_a_uuid_is_refused(): void
    {
        $dealType = EntityTypeKey::fromString('sales.deal');
        $catalog = new InMemoryEntityFieldCatalog();
        $catalog->registerEntity($dealType, 'sales.deals', [
            new EntityFieldDefinition('title', 'title', 'text'),
        ]);
        $compiler = new PgFilterAstCompiler($catalog);
        $spec = new SanitizedViewQuery(FilterQuerySpec::fromArrays(
            filterAst: ['combinator' => 'and', 'items' => [['field' => 'title', 'op' => 'eq', 'value' => 'x']]],
        ));
        $first = '0194f3a0-2000-7000-8000-0000000000aa';
        $second = '0194f3a0-2000-7000-8000-0000000000bb';

        $compiled = $compiler->compile($dealType, $spec, companyIds: [$second, $first]);

        self::assertStringContainsString('r."company_id" = ANY($3::uuid[])', $compiled->sql);
        self::assertSame('{'.$second.','.$first.'}', $compiled->bindings[2]);

        try {
            $ignored = $compiler->compile($dealType, $spec, companyIds: ['not-a-uuid']);
            unset($ignored);
            self::fail('Expected a missing company proof to be refused.');
        } catch (DomainProblem $problem) {
            self::assertSame('views.company_context_required', $problem->errorCode);
        }
    }

    public function test_rejects_unknown_operator_and_unregistered_field_identifier(): void
    {
        $dealType = EntityTypeKey::fromString('sales.deal');
        $catalog = new InMemoryEntityFieldCatalog();
        $catalog->registerEntity(
            $dealType,
            'sales.deals',
            [
                new EntityFieldDefinition('title', 'title', 'text'),
            ],
        );
        $compiler = new PgFilterAstCompiler($catalog);

        // 1. Reject unknown operator
        $unknownOpSpec = FilterQuerySpec::fromArrays(
            filterAst: [
                'combinator' => 'and',
                'items' => [
                    ['field' => 'title', 'op' => 'raw_sql_eval', 'value' => '1=1'],
                ],
            ],
        );

        try {
            $ignored = $compiler->compile($dealType, new SanitizedViewQuery($unknownOpSpec));
            unset($ignored);
            self::fail('Expected DomainProblem on unknown filter operator.');
        } catch (DomainProblem $problem) {
            self::assertSame('views.invalid_filter_operator', $problem->errorCode);
        }

        // 2. Reject SQL injection attempt in field identifier ("title; DROP TABLE")
        $injectionSpec = FilterQuerySpec::fromArrays(
            filterAst: [
                'combinator' => 'and',
                'items' => [
                    ['field' => 'title; DROP TABLE sales.deals--', 'op' => 'eq', 'value' => 'x'],
                ],
            ],
        );

        try {
            $ignored = $compiler->compile($dealType, new SanitizedViewQuery($injectionSpec));
            unset($ignored);
            self::fail('Expected DomainProblem on unregistered/malicious field identifier.');
        } catch (DomainProblem $problem) {
            self::assertSame('views.unregistered_field', $problem->errorCode);
        }
    }

    public function test_masked_projection_uses_placeholder_and_sort_never_emits_case_when_true(): void
    {
        $dealType = EntityTypeKey::fromString('sales.deal');
        $catalog = new InMemoryEntityFieldCatalog();
        $catalog->registerEntity(
            $dealType,
            'sales.deals',
            [
                new EntityFieldDefinition('title', 'title', 'text'),
                new EntityFieldDefinition('phone', 'phone', 'text'),
            ],
        );
        $compiler = new PgFilterAstCompiler($catalog);

        $spec = FilterQuerySpec::fromArrays(
            filterAst: ['combinator' => 'and', 'items' => []],
            sortSpec: [['field' => 'phone', 'direction' => 'asc']],
            displayFields: ['title', 'phone'],
        );

        $compiled = $compiler->compile($dealType, new SanitizedViewQuery($spec, maskedFields: ['phone']));
        self::assertStringContainsString("'***'::text AS \"phone\"", $compiled->sql);
        self::assertStringNotContainsString('CASE WHEN TRUE', $compiled->sql);
        self::assertStringContainsString('ORDER BY NULL ASC NULLS LAST, r."id" ASC', $compiled->sql);
    }
}
