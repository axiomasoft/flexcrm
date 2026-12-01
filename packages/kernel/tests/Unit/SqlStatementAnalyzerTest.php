<?php

declare(strict_types=1);

namespace FlexChassis\Kernel\Tests\Unit;

use FlexChassis\Kernel\Database\DirectStateMutationException;
use FlexChassis\Kernel\Database\Sql\SqlStatementAnalyzer;
use FlexChassis\Kernel\Sql\SqlLexer;
use PHPUnit\Framework\TestCase;

final class SqlStatementAnalyzerTest extends TestCase
{
    public function test_extracts_relations_and_mutations_for_update_upsert_merge_delete_and_joins(): void
    {
        $update = SqlStatementAnalyzer::analyze(
            "UPDATE schema.tbl AS t SET (status, stage_id) = ('won', 2), tags[1] = 'vip' FROM aux.lookup l WHERE t.id = l.id",
        );
        $this->assertSame(['schema.tbl', 'aux.lookup'], array_map(static fn ($r) => $r->qualified(), $update->tableReferences));
        $this->assertSame(['update', 'from'], array_map(static fn ($r) => $r->clause, $update->tableReferences));
        $this->assertCount(1, $update->mutations);
        $this->assertSame('schema.tbl', $update->mutations[0]->qualified());
        $this->assertSame(['status', 'stage_id', 'tags'], $update->mutations[0]->columns);

        $upsert = SqlStatementAnalyzer::analyze(
            'INSERT INTO "s"."t" (id, status) VALUES (1, \'open\') ON CONFLICT (id) DO UPDATE SET "status" = EXCLUDED.status',
        );
        $this->assertCount(1, $upsert->tableReferences);
        $this->assertSame('s.t', $upsert->tableReferences[0]->qualified());
        $this->assertSame('into', $upsert->tableReferences[0]->clause);
        $this->assertCount(1, $upsert->mutations);
        $this->assertSame('s.t', $upsert->mutations[0]->qualified());
        $this->assertSame(['status'], $upsert->mutations[0]->columns);

        $merge = SqlStatementAnalyzer::analyze(
            "MERGE INTO ONLY s.t AS target USING src ON target.id = src.id WHEN MATCHED THEN UPDATE SET state = 'x'",
        );
        $this->assertCount(1, $merge->tableReferences);
        $this->assertSame('s.t', $merge->tableReferences[0]->qualified());
        $this->assertSame('merge', $merge->tableReferences[0]->clause);
        $this->assertCount(1, $merge->mutations);
        $this->assertSame('s.t', $merge->mutations[0]->qualified());
        $this->assertSame(['state'], $merge->mutations[0]->columns);

        $delete = SqlStatementAnalyzer::analyze('DELETE FROM ONLY s.t WHERE id = 1');
        $this->assertCount(1, $delete->tableReferences);
        $this->assertSame('s.t', $delete->tableReferences[0]->qualified());
        $this->assertSame('delete', $delete->tableReferences[0]->clause);
        $this->assertSame([], $delete->mutations);

        $joins = SqlStatementAnalyzer::analyze(
            'SELECT * FROM a, ONLY s.b AS b_alias JOIN LATERAL s.c ON true JOIN unnest(ARRAY[1,2]) AS u ON true JOIN pg_catalog.jsonb_each(b_alias.doc) ON true',
        );
        $this->assertSame(['a', 's.b', 's.c'], array_map(static fn ($r) => $r->qualified(), $joins->tableReferences));
        $this->assertSame(['from', 'from', 'join'], array_map(static fn ($r) => $r->clause, $joins->tableReferences));

        $ddlLike = SqlStatementAnalyzer::analyze('TRUNCATE TABLE ONLY s.archive; LOCK TABLE s.locks IN ACCESS EXCLUSIVE MODE; COPY s.export TO STDOUT');
        $this->assertSame(['s.archive', 's.locks', 's.export'], array_map(static fn ($r) => $r->qualified(), $ddlLike->tableReferences));
        $this->assertSame(['truncate', 'lock', 'copy'], array_map(static fn ($r) => $r->clause, $ddlLike->tableReferences));
    }

    public function test_inspects_nested_and_chained_cte_bodies_while_excluding_cte_names_from_table_references(): void
    {
        $sql = <<<'SQL'
            WITH RECURSIVE outer_cte (id) AS MATERIALIZED (
                WITH inner_cte AS NOT MATERIALIZED (
                    SELECT id FROM sales.leads WHERE archived_at IS NULL
                )
                UPDATE sales.deals SET status = 'won'
                FROM inner_cte
                WHERE sales.deals.lead_id = inner_cte.id
                RETURNING sales.deals.id
            ),
            second_cte AS (
                INSERT INTO sales.audit_log (id, note) VALUES (1, 'ok')
                ON CONFLICT (id) DO UPDATE SET note = EXCLUDED.note
                RETURNING id
            )
            SELECT * FROM outer_cte JOIN second_cte ON outer_cte.id = second_cte.id
            SQL;

        $analysis = SqlStatementAnalyzer::analyze($sql);

        $this->assertSame(['outer_cte', 'second_cte', 'inner_cte'], $analysis->cteNames);
        $this->assertSame(
            ['sales.leads', 'sales.deals', 'sales.audit_log'],
            array_map(static fn ($r) => $r->qualified(), $analysis->tableReferences),
        );
        $this->assertCount(2, $analysis->mutations);
        $this->assertSame('sales.deals', $analysis->mutations[0]->qualified());
        $this->assertSame(['status'], $analysis->mutations[0]->columns);
        $this->assertSame('sales.audit_log', $analysis->mutations[1]->qualified());
        $this->assertSame(['note'], $analysis->mutations[1]->columns);
    }

    public function test_sql_lexer_facade_delegates_to_single_pass_analyzer(): void
    {
        $sql = "UPDATE sales.deals SET status = 'won', stage_id = '2', status = 'won' WHERE id = '1'";
        $tokens = SqlLexer::tokenize($sql);
        $this->assertSame('update', $tokens[0]);

        $analysis = SqlLexer::analyze($sql);
        $this->assertCount(1, SqlLexer::extractTargetRelations($sql));
        $this->assertSame($analysis->tableReferences, SqlLexer::extractTargetRelations($analysis));
        $this->assertSame(['status', 'stage_id'], SqlLexer::extractMutatedColumns($sql));
        $this->assertSame(['status', 'stage_id'], SqlLexer::extractMutatedColumns($analysis));
    }

    public function test_ignores_function_from_clauses_and_distinct_from_predicates(): void
    {
        $sql = <<<'SQL'
            SELECT
                EXTRACT(EPOCH FROM created_at) AS ts,
                TRIM(BOTH 'x' FROM status) AS trimmed,
                SUBSTRING(COALESCE(title, fallback_title) FROM 1 FOR 4) AS sub,
                OVERLAY(code PLACING 'X' FROM 2 FOR 1) AS ov,
                /* outer /* nested comment FROM fake_table */ still comment */ 1 AS ok
            FROM sales.deals
            WHERE scope_id IS NOT DISTINCT FROM parent_scope_id
            SQL;

        $analysis = SqlStatementAnalyzer::analyze($sql);
        $this->assertCount(1, $analysis->tableReferences);
        $this->assertSame('sales.deals', $analysis->tableReferences[0]->qualified());
        $this->assertSame([], $analysis->mutations);
    }

    public function test_rejects_unicode_escaped_identifiers_and_unterminated_comments_or_dollar_quotes(): void
    {
        $malformed = [
            'UPDATE sales.deals SET U&"status" = \'won\'',
            'SELECT * FROM U&"sales".deals',
            'SELECT * FROM sales.deals /* outer /* inner */',
            'SELECT $$unterminated dollar string FROM sales.deals',
            'SELECT $tag$unterminated tagged string $other$ FROM sales.deals',
        ];

        foreach ($malformed as $sql) {
            try {
                SqlStatementAnalyzer::analyze($sql);
                $this->fail('Expected DirectStateMutationException for SQL: '.$sql);
            } catch (DirectStateMutationException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
