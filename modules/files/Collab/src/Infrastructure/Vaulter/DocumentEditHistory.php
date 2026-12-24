<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Infrastructure\Vaulter;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;

/** Enrich existing RLS-scoped receipts inside the append/checkpoint transaction. */
final class DocumentEditHistory
{
    private const string BLOCK_ID_PATTERN = '/\A[A-Za-z0-9._:-]{1,128}\z/';

    // A tenant may still be on the previous schema during an expand rollout.
    private static function available(Connection $db): bool
    {
        return (int) $db->scalar(<<<'SQL'
            SELECT count(*) FROM pg_catalog.pg_attribute
            WHERE attrelid = pg_catalog.to_regclass('files.v_collaboration_receipts')
              AND attname IN ('edit_actor', 'edit_ranges', 'edit_revision_id') AND NOT attisdropped
            SQL) === 3;
    }

    private static function hasAiAssistedColumn(Connection $db): bool
    {
        return (int) $db->scalar(<<<'SQL'
            SELECT count(*) FROM pg_catalog.pg_attribute
            WHERE attrelid = pg_catalog.to_regclass('files.v_collaboration_receipts')
              AND attname = 'ai_assisted' AND NOT attisdropped
            SQL) === 1;
    }

    private static function receipts(Connection $db, string $tenant, string $node, int $generation): Builder
    {
        return $db->table('files.v_collaboration_receipts')
            ->where('tenant_id', $tenant)->where('generation', $generation)
            ->whereIn('document_id', $db->table('files.v_documents')->select('id')
                ->where('tenant_id', $tenant)->where('node_id', $node)->where('type', 'vaulter/rich-text'));
    }

    public static function append(
        Connection $db, string $tenant, string $node, int $generation, string $actor, Request $request, array $ack, bool $aiAssisted = false,
    ): void
    {
        $ranges = $request->json('edit_ranges');
        if ($request->input('origin') !== 'client' || !is_int($request->input('bound_client_id'))
            || !is_int($request->input('base_seq')) || $request->input('receipt_only', false)
            || ($ack['generation'] ?? null) !== $generation || ($ack['persisted'] ?? false) !== true || ($ack['seq'] ?? null) !== $request->input('base_seq') + 1
            || !self::valid($ranges) || !self::available($db)) {
            return;
        }
        $update = ['edit_actor' => $actor, 'edit_ranges' => json_encode($ranges, JSON_THROW_ON_ERROR)];
        if ($aiAssisted && self::hasAiAssistedColumn($db)) {
            $update['ai_assisted'] = true;
        }
        self::receipts($db, $tenant, $node, $generation)
            ->where('seq', $ack['seq'])->where('update_id', $ack['update_id'])->where('sha256', $ack['sha256'])
            ->whereNull('edit_actor')->whereNull('edit_revision_id')
            ->update($update);
    }

    public static function valid(mixed $edits): bool
    {
        $uint = static fn ($value): bool => is_int($value) && $value >= 0 && $value <= 2147483647;
        if (!is_array($edits) || count($edits) !== 2 || !is_bool($edits['truncated'] ?? null)
            || !is_array($edits['ranges'] ?? null) || !array_is_list($edits['ranges']) || count($edits['ranges']) > 12) {
            return false;
        }
        foreach ($edits['ranges'] as $range) {
            if (!is_array($range)) {
                return false;
            }
            $hasBlockId = array_key_exists('block_id', $range);
            if (count($range) !== ($hasBlockId ? 7 : 6)
                || !in_array($range['unit'] ?? null, ['text', 'node'], true)
                || !is_array($range['path'] ?? null) || !array_is_list($range['path']) || count($range['path']) > 12
                || !array_all($range['path'], $uint) || !$uint($range['offset'] ?? null) || !$uint($range['insert'] ?? null)
                || !$uint($range['remove'] ?? null) || !$uint($range['format'] ?? null)) {
                return false;
            }
            if ($hasBlockId && (!is_string($range['block_id']) || preg_match(self::BLOCK_ID_PATTERN, $range['block_id']) !== 1)) {
                return false;
            }
        }

        return true;
    }

    public static function checkpoint(Connection $db, string $tenant, Request $request, array $result): void
    {
        if (is_string($result['revision_id'] ?? null) && $request->input('type') === 'vaulter/rich-text' && self::available($db)) {
            self::receipts($db, $tenant, $request->input('document'), $request->input('generation'))
                ->whereNotNull('edit_actor')->whereNull('edit_revision_id')->where('seq', '<=', $request->input('covered_through'))
                ->update(['edit_revision_id' => $result['revision_id']]);
        }
    }

    public static function read(Connection $db, string $tenant, string $node, array $snapshot): array
    {
        if (!self::available($db)) {
            return ['items' => [], 'truncated' => false];
        }
        $withAi = self::hasAiAssistedColumn($db);
        $cols = ['seq', 'edit_actor', 'edit_ranges', 'committed_at', 'edit_revision_id'];
        if ($withAi) {
            $cols[] = 'ai_assisted';
        }
        $rows = self::receipts($db, $tenant, $node, (int) $snapshot['collab_epoch'])
            ->whereNotNull('edit_actor')->where('edit_revision_id', $snapshot['id'])
            ->orderByDesc('seq')->limit(501)->get($cols);

        return self::formatRows($rows, $withAi);
    }

    /**
     * Read bounded verified edit receipts across revisions (from.number, to.number].
     * Never infers authorship across an epoch/generation change.
     *
     * @param  array{id:string, number:int, collab_epoch:int}|null  $from
     * @param  array{id:string, number:int, collab_epoch:int}  $to
     * @return array{items:list<array<string,mixed>>, truncated:bool, epochChanged:bool, missingRevisions:bool}
     */
    public static function readRange(Connection $db, string $tenant, string $node, ?array $from, array $to): array
    {
        if (!self::available($db)) {
            return ['items' => [], 'truncated' => false, 'epochChanged' => false, 'missingRevisions' => false];
        }
        if ($from !== null && (int) $from['collab_epoch'] !== (int) $to['collab_epoch']) {
            return ['items' => [], 'truncated' => false, 'epochChanged' => true, 'missingRevisions' => false];
        }
        $revQuery = $db->table('files.v_document_revisions as r')
            ->join('files.v_documents as d', static fn ($join) => $join
                ->on('d.tenant_id', 'r.tenant_id')->on('d.id', 'r.document_id'))
            ->where('d.tenant_id', $tenant)->where('d.node_id', $node)
            ->where('d.type', 'vaulter/rich-text')
            ->where('r.status', 'committed')
            ->where('r.collab_epoch', (int) $to['collab_epoch'])
            ->where('r.number', '<=', (int) $to['number']);
        if ($from !== null) {
            $revQuery->where('r.number', '>', (int) $from['number']);
        }
        $revIds = $revQuery->orderByDesc('r.number')->limit(201)->pluck('r.id')->all();
        $missingRevisions = count($revIds) > 200
            || count($revIds) !== (int) $to['number'] - (int) ($from['number'] ?? 0);
        $revIds = array_slice($revIds, 0, 200);
        if ($revIds === []) {
            return ['items' => [], 'truncated' => false, 'epochChanged' => false, 'missingRevisions' => $missingRevisions];
        }
        $withAi = self::hasAiAssistedColumn($db);
        $cols = ['seq', 'edit_actor', 'edit_ranges', 'committed_at', 'edit_revision_id'];
        if ($withAi) {
            $cols[] = 'ai_assisted';
        }
        $rows = self::receipts($db, $tenant, $node, (int) $to['collab_epoch'])
            ->whereNotNull('edit_actor')->whereIn('edit_revision_id', $revIds)
            ->orderByDesc('seq')->limit(501)->get($cols);

        $formatted = self::formatRows($rows, $withAi);

        return $formatted + ['epochChanged' => false, 'missingRevisions' => $missingRevisions];
    }

    /** @return array{items:list<array<string,mixed>>, truncated:bool} */
    private static function formatRows(iterable $rows, bool $withAi): array
    {
        $items = [];
        $newerSeq = null;
        $count = 0;
        foreach ($rows as $row) {
            if ($count >= 500) {
                return ['items' => $items, 'truncated' => true];
            }
            $count++;
            $edits = json_decode($row->edit_ranges, true, flags: JSON_THROW_ON_ERROR);
            if (!self::valid($edits)) {
                continue;
            }
            $item = [
                'actor' => $row->edit_actor,
                'at' => $row->committed_at,
                'revision_id' => $row->edit_revision_id,
                ...$edits,
                'ai_assisted' => $withAi && (bool) ($row->ai_assisted ?? false),
            ];
            $last = array_key_last($items);
            if ($last === null || $newerSeq !== $row->seq + 1 || !self::combineTyping($items[$last], $item)) {
                $items[] = $item;
            }
            $newerSeq = $row->seq;
        }

        return ['items' => $items, 'truncated' => false];
    }

    // Receipts are newest first. Only combine consecutive typing in the same
    // text node and block_id, never across authors, AI flags, missing updates or selection changes.
    private static function combineTyping(array &$newer, array $older): bool
    {
        if ($newer['actor'] !== $older['actor'] || ($newer['ai_assisted'] ?? false) !== ($older['ai_assisted'] ?? false)
            || ($newer['revision_id'] ?? null) !== ($older['revision_id'] ?? null)
            || !$newer['at'] || !$older['at']
            || substr($newer['at'], 0, 16) !== substr($older['at'], 0, 16)
            || $newer['truncated'] || $older['truncated']
            || count($newer['ranges']) !== 1 || count($older['ranges']) !== 1) {
            return false;
        }
        $a = $older['ranges'][0];
        $b = $newer['ranges'][0];
        if ($a['unit'] !== 'text' || $b['unit'] !== 'text' || $a['path'] !== $b['path']
            || ($a['block_id'] ?? null) !== ($b['block_id'] ?? null)
            || !$a['insert'] || !$b['insert'] || $a['remove'] || $b['remove'] || $a['format'] || $b['format']
            || $a['offset'] + $a['insert'] !== $b['offset']) {
            return false;
        }
        $newer['ranges'][0]['offset'] = $a['offset'];
        $newer['ranges'][0]['insert'] += $a['insert'];

        return true;
    }
}
