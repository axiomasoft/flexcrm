<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Tests\Unit;

use FlexCrm\Modules\Tasks\Domain\Task\TaskRuleViolation;
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\StoredTaskTemplate;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StoredTaskTemplateTest extends TestCase
{
    /** @param array<string, string> $row */
    #[DataProvider('malformedHeaders')]
    public function test_malformed_header_is_rejected(array $row): void
    {
        $this->expectException(TaskRuleViolation::class);
        $_ = StoredTaskTemplate::header($row);
    }

    /** @return iterable<array{array<string, string>}> */
    public static function malformedHeaders(): iterable
    {
        yield 'DAG object' => [['dag_edges_json' => '{}']];
        yield 'invalid endpoint' => [['dag_edges_json' => '[{"from":"a","to":123}]']];
        yield 'invalid lag' => [['dag_edges_json' => '[{"from":"a","to":"b","lag_work_minutes":null}]']];
        yield 'binding list' => [['role_bindings_json' => '[]']];
        yield 'invalid binding value' => [['role_bindings_json' => '{"reviewer":null}']];
    }

    public function test_preexisting_numeric_role_slots_keep_their_bindings(): void
    {
        $stored = StoredTaskTemplate::header(['role_bindings_json' => '["first-user","second-user"]']);
        self::assertSame(['first-user', 'second-user'], $stored->bindings);
    }

    #[DataProvider('mixedChildren')]
    public function test_mixed_format_is_rejected(string $json, ?bool $previousUsesWorkdayOffsets): void
    {
        $stored = StoredTaskTemplate::header([]);
        $this->expectException(TaskRuleViolation::class);
        $_ = $stored->child($json, $previousUsesWorkdayOffsets);
    }

    /** @return iterable<array{string, ?bool}> */
    public static function mixedChildren(): iterable
    {
        yield 'minute after workday' => ['[]', true];
        yield 'workday after minute' => ['[{"kind":"node_meta"}]', false];
        yield 'workday marker with legacy edge' => ['[{"kind":"node_meta"},{"predecessor_node_key":"a"}]', null];
        yield 'duplicate workday marker' => ['[{"kind":"node_meta"},{"kind":"node_meta"}]', null];
    }

    public function test_minute_offset_child_with_workday_header_is_rejected(): void
    {
        $stored = StoredTaskTemplate::header(['role_bindings_json' => '{"reviewer":"user"}']);
        $this->expectException(TaskRuleViolation::class);
        $_ = $stored->child('[]', null);
    }
}
