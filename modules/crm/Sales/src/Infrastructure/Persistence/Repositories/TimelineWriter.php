<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories;

use DateTimeImmutable;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use FlexCrm\Modules\Sales\Contracts\TimelineEntryDto;
use FlexCrm\Modules\Sales\Contracts\TimelineWriter as TimelineWriterApi;
use FlexCrm\Modules\Sales\Domain\Timeline\TimelineCursor;
use FlexCrm\Modules\Sales\Domain\Timeline\TimelineTarget;
use FlexCrm\Modules\Sales\Domain\Timeline\TimelineVisibility;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use LogicException;

final readonly class TimelineWriter implements TimelineWriterApi
{
    public function __construct(private TenantSqlGuard $guard) {}

    private function assertCompany(ConnectionInterface $db, string $company): void
    {
        if (!$db instanceof Connection || $this->guard->context($db)->scopeId !== $company) {
            throw new LogicException('Timeline writes require a matching verified tenant transaction.');
        }
    }

    public function append(ConnectionInterface $db, TimelineEntryDto $entry): TimelineCursor
    {
        $this->assertCompany($db, $entry->companyId);
        $occurredAt = $entry->occurredAt->format('Y-m-d\TH:i:s.uP');
        $row = $db->selectOne(<<<'SQL'
            INSERT INTO crm.crm_timeline (
                company_id, occurred_at, entry_type, visibility_scope, author_id, source_module, source_event_id,
                source_ref_type, source_ref_id, title, body, payload, is_editable
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CAST(? AS jsonb), ?)
            ON CONFLICT (company_id, source_event_id, occurred_at) WHERE source_event_id IS NOT NULL DO NOTHING
            RETURNING id
            SQL, [
                $entry->companyId, $occurredAt, $entry->entryType, $entry->visibility->value, $entry->authorId,
                $entry->sourceModule, $entry->sourceEventId, $entry->sourceRefType, $entry->sourceRefId,
                $entry->title, $entry->body, json_encode((object) $entry->payload, JSON_THROW_ON_ERROR), $entry->entryType === 'note',
            ], false);

        if ($row === null) {
            $existing = $db->selectOne(<<<'SQL'
                SELECT id FROM crm.crm_timeline WHERE company_id = ? AND source_event_id = ? AND occurred_at = ?
                SQL, [$entry->companyId, $entry->sourceEventId, $occurredAt], false);

            return new TimelineCursor($existing->id ?? throw new LogicException('Timeline replay row is unavailable.'), $entry->occurredAt);
        }

        foreach ($entry->targets as $target) {
            $db->insert(<<<'SQL'
                INSERT INTO crm.crm_timeline_targets (
                    company_id, entity_type, entity_id, occurred_at, timeline_id, visibility_scope, author_id, is_primary_target
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                ON CONFLICT (company_id, entity_type, entity_id, occurred_at, timeline_id)
                DO UPDATE SET is_primary_target = crm_timeline_targets.is_primary_target OR EXCLUDED.is_primary_target
                SQL, [
                    $entry->companyId, $target->type, $target->id, $occurredAt, $row->id,
                    $entry->visibility->value, $entry->authorId, $target->primary,
                ]);
        }

        return new TimelineCursor($row->id, $entry->occurredAt);
    }

    public function editNote(ConnectionInterface $db, string $company, TimelineTarget $target, string $id, string $actor, array $scopes, string $body): void
    {
        $entry = $this->lockVisibleEntry($db, $company, $target, $id, $actor, $scopes);
        if ($entry->entry_type !== 'note' || !$entry->is_editable) {
            throw SalesProblems::fromCode('timeline_entry_not_editable', 403, 'Only notes can be edited.');
        }

        $db->update(<<<'SQL'
            UPDATE crm.crm_timeline SET body = ?, edited_at = pg_catalog.clock_timestamp()
            WHERE company_id = ? AND id = ? AND occurred_at = ?
            SQL, [$body, $company, $id, $entry->occurred_at]);
    }

    public function hide(ConnectionInterface $db, string $company, TimelineTarget $target, string $id, string $actor, array $scopes, string $reason): void
    {
        $entry = $this->lockVisibleEntry($db, $company, $target, $id, $actor, $scopes);
        $db->update(<<<'SQL'
            UPDATE crm.crm_timeline SET hidden_at = pg_catalog.clock_timestamp(), hidden_by = ?, hide_reason = ?
            WHERE company_id = ? AND id = ? AND occurred_at = ?
            SQL, [$actor, $reason, $company, $id, $entry->occurred_at]);
        $db->update(<<<'SQL'
            UPDATE crm.crm_timeline_targets SET is_hidden = true
            WHERE company_id = ? AND timeline_id = ? AND occurred_at = ?
            SQL, [$company, $id, $entry->occurred_at]);
    }

    /** @param list<TimelineVisibility> $scopes */
    private function lockVisibleEntry(ConnectionInterface $db, string $company, TimelineTarget $target, string $id, string $actor, array $scopes): object
    {
        $this->assertCompany($db, $company);
        $entry = $db->selectOne(<<<'SQL'
            SELECT t.occurred_at, t.entry_type, t.is_editable
            FROM crm.crm_timeline t
            WHERE t.company_id = ? AND t.id = ? AND t.hidden_at IS NULL
              AND t.visibility_scope = ANY (CAST(? AS text[]))
              AND (t.visibility_scope <> 'private_author' OR t.author_id = ?)
              AND EXISTS (
                  SELECT 1 FROM crm.crm_timeline_targets x WHERE x.company_id = t.company_id
                    AND x.occurred_at = t.occurred_at AND x.timeline_id = t.id
                    AND x.entity_type = ? AND x.entity_id = ? AND x.is_hidden = false
              )
            FOR UPDATE OF t
            SQL, [$company, $id, '{'.implode(',', array_column($scopes, 'value')).'}', $actor, $target->type, $target->id], false);

        return $entry ?? throw SalesProblems::fromCode('resource_not_found', 404, 'Timeline entry was not found.');
    }
}
