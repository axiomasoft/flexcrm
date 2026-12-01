<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeAiBridge\Infrastructure;

use Illuminate\Database\Connection;

final readonly class StreamEvents
{
    public function __construct(private OfficeTransactions $transactions) {}

    public function append(Connection $db, string $company, string $session, string $run, string $type, array $masked, ?int $source = null): ?object
    {
        return $db->selectOne(<<<'SQL'
            INSERT INTO ai.ai_stream_events (company_id, session_id, run_id, event_type, payload, office_source_seq)
            VALUES (?, ?, ?, ?, CAST(? AS jsonb), ?)
            ON CONFLICT (company_id, session_id, office_source_seq) DO NOTHING
            RETURNING seq_id, run_id, event_type, payload
            SQL, [$company, $session, $run, $type, json_encode($masked, JSON_THROW_ON_ERROR), $source], false);
    }

    public function sourceCursor(string $session): int
    {
        return $this->transactions->run($this->transactions->connection(), static fn (Connection $db): int =>
            (int) $db->scalar('SELECT coalesce(max(office_source_seq), 0) FROM ai.ai_stream_events WHERE session_id = ?', [$session], false));
    }

    /** @return list<object> */
    public function after(string $session, int $cursor): array
    {
        return $this->transactions->run($this->transactions->connection(), static fn (Connection $db): array =>
            $db->select(<<<'SQL'
                SELECT seq_id, run_id, event_type, payload FROM ai.ai_stream_events
                WHERE session_id = ? AND seq_id > ? AND expires_at > statement_timestamp()
                ORDER BY seq_id LIMIT 200
                SQL, [$session, $cursor], false));
    }

    public static function frame(object $row): array
    {
        return [
            'seq_id' => (string) $row->seq_id,
            'run_id' => $row->run_id,
            'type' => $row->event_type,
            'data' => json_decode($row->payload, flags: JSON_THROW_ON_ERROR),
        ];
    }
}
