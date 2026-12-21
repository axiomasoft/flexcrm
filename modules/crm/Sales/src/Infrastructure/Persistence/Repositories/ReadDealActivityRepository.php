<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories;

use FlexCrm\Modules\Sales\Domain\Timeline\TimelineCursor;
use FlexCrm\Modules\Sales\Domain\Timeline\TimelineTarget;
use Illuminate\Database\Connection;

final readonly class ReadDealActivityRepository
{
    /**
     * @param list<TimelineTarget> $targets
     * @param list<string> $scopes
     * @param array<string, list<string>> $targetScopes
     * @return list<array<string, mixed>>
     */
    public function page(
        Connection $db,
        string $companyId,
        array $targets,
        string $actorId,
        array $scopes,
        ?TimelineCursor $after,
        array $targetScopes = [],
        ?bool $actionable = null,
        ?string $source = null,
        int $limit = 50,
    ): array {
        $bindings = [$companyId, $companyId];
        $targetPredicates = [];
        foreach ($targets as $target) {
            $key = $target->type.':'.$target->id;
            $allowed = $targetScopes[$key] ?? $scopes;
            $bindings[] = $target->type;
            $bindings[] = $target->id;
            $scopeClauses = [];
            if ($allowed !== []) {
                $allowedValues = array_map(
                    static fn (mixed $s): string => $s instanceof \BackedEnum ? (string) $s->value : (string) $s,
                    $allowed,
                );
                $placeholders = implode(', ', array_fill(0, count($allowedValues), '?'));
                $scopeClauses[] = "t.visibility_scope IN ({$placeholders})";
                array_push($bindings, ...$allowedValues);
            }
            $scopeClauses[] = "(t.visibility_scope = 'private_author' AND t.author_id = ?)";
            $bindings[] = $actorId;

            $targetPredicates[] = '(tt.entity_type = ? AND tt.entity_id = ? AND ('.implode(' OR ', $scopeClauses).'))';
        }

        $where = [
            'tt.company_id = ?',
            't.company_id = ?',
            'tt.is_hidden = false',
            't.hidden_at IS NULL',
            '('.implode(' OR ', $targetPredicates).')',
        ];

        if ($after !== null) {
            $where[] = '(t.occurred_at, t.id) < (?, ?)';
            $bindings[] = $after->timestamp();
            $bindings[] = $after->id;
        }

        if ($source !== null) {
            $where[] = '(t.source_module = ? OR t.source_ref_type = ?)';
            $bindings[] = $source;
            $bindings[] = $source;
        }

        if ($actionable === true) {
            $where[] = "(t.source_ref_type IN ('activity', 'task') OR t.entry_type LIKE 'activity.%')";
        } elseif ($actionable === false) {
            $where[] = "(COALESCE(t.source_ref_type, '') NOT IN ('activity', 'task') AND t.entry_type NOT LIKE 'activity.%')";
        }

        $bindings[] = max(1, min(100, $limit)) + 1;

        $sql = 'SELECT DISTINCT ON (t.occurred_at, t.id) '
            .'t.id, t.occurred_at, t.entry_type, t.visibility_scope, t.source_module, '
            .'t.author_id, t.source_ref_type, t.source_ref_id, t.title, t.body '
            .'FROM sales.timeline t '
            .'INNER JOIN sales.timeline_targets tt '
            .'ON tt.company_id = t.company_id AND tt.timeline_id = t.id AND tt.occurred_at = t.occurred_at '
            .'WHERE '.implode(' AND ', $where).' '
            .'ORDER BY t.occurred_at DESC, t.id DESC '
            .'LIMIT ?';

        return array_map(static fn (object $row): array => (array) $row, $db->select($sql, $bindings));
    }
}
