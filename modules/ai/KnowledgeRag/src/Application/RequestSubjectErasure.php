<?php

declare(strict_types=1);

namespace FlexCrm\Modules\KnowledgeRag\Application;

use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\KnowledgeRag\Infrastructure\Database\RagDatabase;
use FlexCrm\Modules\McpHub\Contracts\McpCallContext;
use Illuminate\Database\ConnectionInterface;
use stdClass;

final readonly class RequestSubjectErasure
{
    public function __construct(private RagDatabase $database) {}

    public function execute(McpCallContext $context, WireCall $call, stdClass $payload): array
    {
        return $this->database->run($context, static function (ConnectionInterface $db) use ($context, $call, $payload): array {
            $company = $context->principal->identity->companyId;
            $id = $payload->erasure_job_id;
            $hmac = $payload->subject_erasure_hmac;
            $digest = hash('sha256', $call->inputHash->value);
            if (!$db->scalar("SELECT pg_try_advisory_xact_lock(hashtextextended('ai.rag.erasure:' || ?::text || ':' || ?::text, 0))",
                [$company, $id], false)) {
                throw new WireError('erasure_in_progress', 409, 'The erasure operation is in progress.', true);
            }
            $refs = json_encode($payload->source_refs, JSON_THROW_ON_ERROR);
            $db->statement(<<<'SQL'
                INSERT INTO ai.ai_rag_erasure_requests (company_id, id, request_digest, replay_key, subject_erasure_hmac, source_refs)
                VALUES (?, ?, ?, ?, decode(?, 'hex'), ?::jsonb) ON CONFLICT DO NOTHING
                SQL, [$company, $id, $digest, $call->idempotencyKey, $hmac, $refs]);
            $previous = $db->scalar('SELECT request_digest FROM ai.ai_rag_erasure_requests WHERE company_id = ? AND id = ? AND replay_key = ?',
                [$company, $id, $call->idempotencyKey], false);
            if ($previous !== $digest) {
                throw new WireError('erasure_request_conflict', 409, 'The erasure operation is already registered.');
            }

            $db->update(<<<'SQL'
                WITH affected AS (
                    SELECT b.knowkit_source_id FROM ai.ai_rag_source_bindings b
                    WHERE b.company_id = ? AND (
                        EXISTS (
                            SELECT 1 FROM jsonb_to_recordset(?::jsonb) AS src(source_system text, source_entity_id uuid)
                            WHERE (src.source_system, src.source_entity_id) = (b.source_system, b.source_entity_id)
                        ) OR EXISTS (
                            SELECT 1 FROM ai.ai_pii_map p
                            WHERE p.company_id = b.company_id AND p.subject_erasure_hmac = decode(?, 'hex')
                                AND (p.source_entity_type, p.source_entity_id) = (b.source_entity_type, b.source_entity_id)
                        )
                    )
                )
                UPDATE ai.ai_rag_source_bindings b SET is_tombstoned = true, tombstoned_at = clock_timestamp(), acl_epoch = acl_epoch + 1
                WHERE b.company_id = ? AND NOT b.is_tombstoned
                    AND b.knowkit_source_id IN (SELECT knowkit_source_id FROM affected)
                SQL, [$company, $refs, $hmac, $company]);

            // Physical erasure follows the custody-aware deletion workflow. Only that workflow may confirm completion.
            return ['erasure_op_id' => $id, 'status' => 'accepted', 'purged_chunk_count' => 0, 'purged_pii_rows' => 0];
        });
    }
}
