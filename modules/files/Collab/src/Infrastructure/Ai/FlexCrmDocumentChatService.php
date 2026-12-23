<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Infrastructure\Ai;

use FlexChassis\Kernel\Identifiers\UuidV7;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Persistence and orchestration for personal, document-scoped Vaulter AI chat threads.
 * Enforces S04 (LLM outside DB transactions) and S05 (persist user intent before LLM call).
 */
final readonly class FlexCrmDocumentChatService
{
    public const int PAGE_SIZE = 50;
    public const int DEFAULT_RETENTION_SECONDS = 259200; // 3 days

    public function __construct(
        private LocalDocumentChatLlm $llm,
    ) {}

    /** @return list<array<string, mixed>> */
    public function providers(): array
    {
        return [
            [
                'id' => LocalDocumentChatLlm::PROVIDER_ID,
                'label' => 'Локальный режим (без передачи вовне)',
                'model' => LocalDocumentChatLlm::MODEL_ID,
                'external' => false,
                'recipient' => null,
                'disclosure' => 'Обработка выполняется локально внутри FlexCRM без отправки текста внешним провайдерам.',
                'available' => true,
            ],
            [
                'id' => 'external_unconfigured',
                'label' => 'Внешняя LLM (не подключена)',
                'model' => 'not-configured',
                'external' => true,
                'recipient' => 'external-llm-gateway',
                'disclosure' => 'Требует настройки ключа провайдера администратором и явного согласия пользователя на передачу фрагмента документа.',
                'available' => false,
            ],
        ];
    }

    /** @return array{sessions:list<array<string,mixed>>, next_cursor:?string} */
    public function listSessions(
        Connection $db,
        string $companyId,
        string $actorId,
        string $nodeId,
        ?string $state = null,
        ?string $cursor = null,
    ): array {
        $owner = 'org_user:'.$actorId;
        $query = $db->table('files.v_ai_chat_sessions')
            ->where('tenant_id', $companyId)
            ->where('owner_subject', $owner)
            ->where('resource_id', $nodeId)
            ->where('state', '!=', 'deleted')
            ->where('retention_until', '>', $db->raw('now()'));
        if ($state !== null && in_array($state, ['active', 'archived'], true)) {
            $query->where('state', $state);
        }
        if ($cursor !== null && Str::isUuid($cursor)) {
            $query->where('session_id', '<', $cursor);
        }
        $rows = $query->orderByDesc('last_activity_at')->orderByDesc('session_id')->limit(self::PAGE_SIZE + 1)->get();
        $out = [];
        foreach ($rows->take(self::PAGE_SIZE) as $row) {
            $out[] = [
                'session_id' => (string) $row->session_id,
                'resource_id' => (string) $row->resource_id,
                'title' => (string) $row->title,
                'state' => (string) $row->state,
                'last_seq' => (int) $row->last_seq,
                'selected_provider' => $row->selected_provider,
                'selected_model' => $row->selected_model,
                'consented_recipient' => $row->consented_recipient,
                'last_activity_at' => (string) $row->last_activity_at,
                'updated_at' => (string) $row->updated_at,
            ];
        }

        return [
            'sessions' => $out,
            'next_cursor' => $rows->count() > self::PAGE_SIZE ? ($out[self::PAGE_SIZE - 1]['session_id'] ?? null) : null,
        ];
    }

    /** @param array<string, mixed> $input */
    public function openSession(Connection $db, string $companyId, string $actorId, string $nodeId, array $input): array
    {
        $owner = 'org_user:'.$actorId;
        $clientRequestId = isset($input['client_request_id']) && is_string($input['client_request_id'])
            ? mb_substr(trim($input['client_request_id']), 0, 128)
            : null;
        if ($clientRequestId === '') {
            $clientRequestId = null;
        }
        if ($clientRequestId !== null) {
            $existing = $db->table('files.v_ai_chat_sessions')
                ->where('tenant_id', $companyId)
                ->where('owner_subject', $owner)
                ->where('client_request_id', $clientRequestId)
                ->first();
            if ($existing !== null && $existing->state !== 'deleted') {
                return $this->showSession($db, $companyId, $actorId, $nodeId, (string) $existing->session_id);
            }
        }
        $title = isset($input['title']) && is_string($input['title']) ? mb_substr(trim(strip_tags($input['title'])), 0, 160) : '';
        if ($title === '') {
            $title = 'Новый диалог';
        }
        $retention = isset($input['retention_seconds']) && is_int($input['retention_seconds'])
            ? max(60, min(604800, $input['retention_seconds']))
            : self::DEFAULT_RETENTION_SECONDS;

        $id = UuidV7::generate();
        $db->table('files.v_ai_chat_sessions')->insert([
            'session_id' => $id,
            'tenant_id' => $companyId,
            'project_scope' => 'document',
            'owner_subject' => $owner,
            'resource_id' => $nodeId,
            'profile_revision' => 'v1',
            'title' => $title,
            'client_request_id' => $clientRequestId,
            'selected_provider' => isset($input['provider']) && is_string($input['provider']) ? $input['provider'] : LocalDocumentChatLlm::PROVIDER_ID,
            'selected_model' => isset($input['model']) && is_string($input['model']) ? $input['model'] : LocalDocumentChatLlm::MODEL_ID,
            'consented_recipient' => isset($input['consented_recipient']) && is_string($input['consented_recipient']) ? $input['consented_recipient'] : null,
            'state' => 'active',
            'last_seq' => 0,
            'retention_until' => now()->addSeconds($retention)->toIso8601String(),
            'last_activity_at' => now()->toIso8601String(),
            'created_at' => now()->toIso8601String(),
            'updated_at' => now()->toIso8601String(),
        ]);

        return $this->showSession($db, $companyId, $actorId, $nodeId, $id);
    }

    /** @return array<string, mixed> */
    public function showSession(
        Connection $db,
        string $companyId,
        string $actorId,
        string $nodeId,
        string $sessionId,
        ?string $before = null,
    ): array {
        $session = $this->ownedSession($db, $companyId, $actorId, $nodeId, $sessionId);
        $msgQuery = $db->table('files.v_ai_chat_messages')->where('session_id', $sessionId);
        if ($before !== null && $before !== '') {
            $mark = $db->table('files.v_ai_chat_messages')
                ->where('session_id', $sessionId)->where('message_id', $before)->first(['seq']);
            if ($mark !== null) {
                $msgQuery->where('seq', '<', (int) $mark->seq);
            }
        }
        $rows = $msgQuery->orderByDesc('seq')->limit(self::PAGE_SIZE + 1)->get();
        $hasOlder = $rows->count() > self::PAGE_SIZE;
        $slice = $rows->take(self::PAGE_SIZE)->reverse()->values();
        $messages = [];
        foreach ($slice as $row) {
            $messages[] = [
                'message_id' => (string) $row->message_id,
                'role' => (string) $row->role,
                'run_id' => $row->run_id,
                'content' => (string) $row->body,
                'selection' => $row->selection_json ? json_decode((string) $row->selection_json, true) : null,
                'proposal' => $row->proposal_json ? json_decode((string) $row->proposal_json, true) : null,
                'applied_revision_id' => $row->applied_revision_id,
                'applied_block_id' => $row->applied_block_id,
                'usage' => $row->usage_json ? json_decode((string) $row->usage_json, true) : null,
                'provider' => $row->provider,
                'model' => $row->model,
            ];
        }
        $rules = $this->listRules($db, $companyId, $actorId, $nodeId, $sessionId);
        $summaryRow = $db->table('files.v_ai_chat_summaries')->where('session_id', $sessionId)->first();

        return [
            'session_id' => (string) $session->session_id,
            'resource_id' => (string) $session->resource_id,
            'title' => (string) $session->title,
            'state' => (string) $session->state,
            'profile_revision' => (string) $session->profile_revision,
            'last_seq' => (int) $session->last_seq,
            'selected_provider' => $session->selected_provider,
            'selected_model' => $session->selected_model,
            'consented_recipient' => $session->consented_recipient,
            'last_activity_at' => (string) $session->last_activity_at,
            'provider' => [
                'configured' => true,
                'connection' => (string) ($session->selected_provider ?? LocalDocumentChatLlm::PROVIDER_ID),
                'driver' => 'local',
                'model' => (string) ($session->selected_model ?? LocalDocumentChatLlm::MODEL_ID),
                'hint' => null,
            ],
            'runs' => [],
            'tool_calls' => [],
            'messages' => $messages,
            'next_before' => $hasOlder && isset($messages[0]) ? $messages[0]['message_id'] : null,
            'rules' => $rules,
            'summary' => $summaryRow !== null ? [
                'summary' => (string) $summaryRow->summary_text,
                'covered_message_count' => (int) $summaryRow->covered_message_count,
                'updated_at' => (string) $summaryRow->updated_at,
            ] : null,
        ];
    }

    /** @param array<string, mixed> $input */
    public function updateSession(Connection $db, string $companyId, string $actorId, string $nodeId, string $sessionId, array $input): array
    {
        $session = $this->ownedSession($db, $companyId, $actorId, $nodeId, $sessionId);
        $patch = ['updated_at' => now()->toIso8601String()];
        if (isset($input['title']) && is_string($input['title'])) {
            $clean = mb_substr(trim(strip_tags($input['title'])), 0, 160);
            if ($clean === '') {
                throw new BadRequestHttpException('Название диалога не может быть пустым.');
            }
            $patch['title'] = $clean;
        }
        if (array_key_exists('provider', $input) && is_string($input['provider'])) {
            $patch['selected_provider'] = $input['provider'];
        }
        if (array_key_exists('model', $input) && is_string($input['model'])) {
            $patch['selected_model'] = $input['model'];
        }
        if (array_key_exists('consented_recipient', $input)) {
            $patch['consented_recipient'] = is_string($input['consented_recipient']) ? $input['consented_recipient'] : null;
        } elseif (array_key_exists('recipient', $input) && $input['recipient'] !== $session->consented_recipient) {
            $patch['consented_recipient'] = null;
        }
        $db->table('files.v_ai_chat_sessions')->where('session_id', $sessionId)->update($patch);

        return $this->showSession($db, $companyId, $actorId, $nodeId, $sessionId);
    }

    public function setState(Connection $db, string $companyId, string $actorId, string $nodeId, string $sessionId, string $state): array
    {
        $this->ownedSession($db, $companyId, $actorId, $nodeId, $sessionId);
        $db->table('files.v_ai_chat_sessions')->where('session_id', $sessionId)->update([
            'state' => $state,
            'updated_at' => now()->toIso8601String(),
            ...($state === 'active' ? ['last_activity_at' => now()->toIso8601String()] : []),
        ]);

        return ['session_id' => $sessionId, 'state' => $state];
    }

    public function deleteSession(Connection $db, string $companyId, string $actorId, string $nodeId, string $sessionId): array
    {
        $session = $this->ownedSession($db, $companyId, $actorId, $nodeId, $sessionId);
        $db->table('files.v_ai_chat_messages')->where('session_id', $sessionId)->delete();
        $db->table('files.v_ai_chat_rules')->where('session_id', $sessionId)->delete();
        $db->table('files.v_ai_chat_summaries')->where('session_id', $sessionId)->delete();
        $cleanupState = ($session->provider_conversation_id ?? null) ? 'pending' : null;
        $db->table('files.v_ai_chat_sessions')->where('session_id', $sessionId)->update([
            'state' => 'deleted',
            'deleted_at' => now()->toIso8601String(),
            'updated_at' => now()->toIso8601String(),
            'provider_cleanup_state' => $cleanupState,
        ]);

        return ['session_id' => $sessionId, 'state' => 'deleted', 'provider_cleanup_state' => $cleanupState];
    }

    /** @return list<array<string, mixed>> */
    public function listRules(Connection $db, string $companyId, string $actorId, string $nodeId, string $sessionId): array
    {
        $this->ownedSession($db, $companyId, $actorId, $nodeId, $sessionId);
        $rows = $db->table('files.v_ai_chat_rules')
            ->where('session_id', $sessionId)
            ->orderBy('created_at')->orderBy('rule_id')->get();
        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'rule_id' => (string) $row->rule_id,
                'body' => (string) $row->body,
                'pinned' => (bool) $row->pinned,
                'updated_at' => (string) $row->updated_at,
            ];
        }

        return $out;
    }

    public function addRule(Connection $db, string $companyId, string $actorId, string $nodeId, string $sessionId, string $body, bool $pinned = true): array
    {
        $this->ownedSession($db, $companyId, $actorId, $nodeId, $sessionId);
        $clean = trim($body);
        if ($clean === '' || mb_strlen($clean, 'UTF-8') > 500) {
            throw new BadRequestHttpException('Условие должно содержать от 1 до 500 символов.');
        }
        $id = UuidV7::generate();
        $ts = now()->toIso8601String();
        $db->table('files.v_ai_chat_rules')->insert([
            'rule_id' => $id,
            'session_id' => $sessionId,
            'tenant_id' => $companyId,
            'project_scope' => 'document',
            'owner_subject' => 'org_user:'.$actorId,
            'pinned' => $pinned,
            'body' => $clean,
            'created_at' => $ts,
            'updated_at' => $ts,
        ]);

        return ['rule_id' => $id, 'body' => $clean, 'pinned' => $pinned, 'updated_at' => $ts];
    }

    public function updateRule(Connection $db, string $companyId, string $actorId, string $nodeId, string $sessionId, string $ruleId, ?string $body, ?bool $pinned): array
    {
        $this->ownedSession($db, $companyId, $actorId, $nodeId, $sessionId);
        $row = $db->table('files.v_ai_chat_rules')->where('session_id', $sessionId)->where('rule_id', $ruleId)->first()
            ?? throw new NotFoundHttpException();
        $nextBody = $body !== null ? trim($body) : (string) $row->body;
        if ($nextBody === '' || mb_strlen($nextBody, 'UTF-8') > 500) {
            throw new BadRequestHttpException('Условие должно содержать от 1 до 500 символов.');
        }
        $nextPinned = $pinned ?? (bool) $row->pinned;
        $ts = now()->toIso8601String();
        $db->table('files.v_ai_chat_rules')->where('rule_id', $ruleId)->update([
            'body' => $nextBody,
            'pinned' => $nextPinned,
            'updated_at' => $ts,
        ]);

        return ['rule_id' => $ruleId, 'body' => $nextBody, 'pinned' => $nextPinned, 'updated_at' => $ts];
    }

    public function deleteRule(Connection $db, string $companyId, string $actorId, string $nodeId, string $sessionId, string $ruleId): void
    {
        $this->ownedSession($db, $companyId, $actorId, $nodeId, $sessionId);
        $db->table('files.v_ai_chat_rules')->where('session_id', $sessionId)->where('rule_id', $ruleId)->delete();
    }

    /**
     * Prepare turn context & persist user message (TX 1 — S05 intent before effect).
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function persistUserTurn(Connection $db, string $companyId, string $actorId, string $nodeId, string $sessionId, array $input): array
    {
        $session = $this->ownedSession($db, $companyId, $actorId, $nodeId, $sessionId);
        if ($session->state !== 'active') {
            throw new BadRequestHttpException('Диалог в архиве. Верните его из архива для продолжения.');
        }
        $content = trim((string) ($input['content'] ?? ''));
        if ($content === '' || mb_strlen($content, 'UTF-8') > 2000) {
            throw new BadRequestHttpException('Сообщение должно содержать от 1 до 2 000 символов.');
        }
        $messageId = isset($input['message_id']) && is_string($input['message_id']) && $input['message_id'] !== ''
            ? mb_substr($input['message_id'], 0, 128)
            : UuidV7::generate();

        $existing = $db->table('files.v_ai_chat_messages')
            ->where('session_id', $sessionId)->where('message_id', $messageId)->first();
        if ($existing !== null) {
            return ['duplicate' => true, 'message_id' => $messageId, 'session_id' => $sessionId];
        }

        $nextSeq = (int) $session->last_seq + 1;
        $selection = isset($input['selection']) && is_array($input['selection']) ? $input['selection'] : null;
        $ts = now()->toIso8601String();
        $db->table('files.v_ai_chat_messages')->insert([
            'session_id' => $sessionId,
            'message_id' => $messageId,
            'seq' => $nextSeq,
            'role' => 'user',
            'author_subject' => 'org_user:'.$actorId,
            'body' => $content,
            'selection_json' => $selection !== null ? json_encode($selection, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) : null,
            'created_at' => $ts,
        ]);

        // Auto-title on the very first user turn if still default.
        $sessionPatch = ['last_seq' => $nextSeq, 'last_activity_at' => $ts, 'updated_at' => $ts];
        if ((string) $session->title === 'Новый диалог' && $nextSeq === 1) {
            $sessionPatch['title'] = mb_substr(preg_replace('/\s+/u', ' ', $content) ?? $content, 0, 60, 'UTF-8');
        }
        $db->table('files.v_ai_chat_sessions')->where('session_id', $sessionId)->update($sessionPatch);

        $rules = $db->table('files.v_ai_chat_rules')
            ->where('session_id', $sessionId)->where('pinned', true)->orderBy('created_at')->pluck('body')->all();
        $summaryRow = $db->table('files.v_ai_chat_summaries')->where('session_id', $sessionId)->first();
        $recentRows = $db->table('files.v_ai_chat_messages')
            ->where('session_id', $sessionId)->where('seq', '<', $nextSeq)
            ->orderByDesc('seq')->limit(16)->get()->reverse()->values();
        $recentTurns = [];
        foreach ($recentRows as $r) {
            $prop = $r->proposal_json ? json_decode((string) $r->proposal_json, true) : null;
            $recentTurns[] = [
                'role' => (string) $r->role,
                'content' => (string) $r->body,
                'proposal_status' => is_array($prop) ? ($prop['status'] ?? null) : null,
            ];
        }

        return [
            'duplicate' => false,
            'message_id' => $messageId,
            'seq' => $nextSeq,
            'prompt' => $content,
            'pinned_rules' => array_values(array_map('strval', $rules)),
            'confirmed_summary' => $summaryRow !== null ? (string) $summaryRow->summary_text : null,
            'document_text' => (string) ($input['document_text'] ?? ''),
            'outline' => isset($input['outline']) && is_array($input['outline']) ? array_values(array_map('strval', $input['outline'])) : [],
            'selection_text' => isset($selection['excerpt']) && is_string($selection['excerpt']) ? $selection['excerpt'] : null,
            'selection_block_id' => isset($selection['block_id']) && is_string($selection['block_id']) ? $selection['block_id'] : null,
            'recent_turns' => $recentTurns,
        ];
    }

    /** Run deterministic LLM outside DB transaction (S04). */
    public function generateReply(array $prepared): array
    {
        return $this->llm->respond($prepared);
    }

    /** Persist assistant reply, usage, and deterministic summary compaction (TX 2). */
    public function persistAssistantTurn(
        Connection $db,
        string $companyId,
        string $actorId,
        string $nodeId,
        string $sessionId,
        array $reply,
    ): array {
        $session = $this->ownedSession($db, $companyId, $actorId, $nodeId, $sessionId);
        $nextSeq = (int) $session->last_seq + 1;
        $assistantMessageId = UuidV7::generate();
        $ts = now()->toIso8601String();
        $db->table('files.v_ai_chat_messages')->insert([
            'session_id' => $sessionId,
            'message_id' => $assistantMessageId,
            'seq' => $nextSeq,
            'role' => 'assistant',
            'body' => (string) $reply['content'],
            'proposal_json' => $reply['proposal'] !== null ? json_encode($reply['proposal'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) : null,
            'usage_json' => json_encode($reply['usage'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'provider' => (string) $reply['provider'],
            'model' => (string) $reply['model'],
            'created_at' => $ts,
        ]);
        $db->table('files.v_ai_chat_sessions')->where('session_id', $sessionId)->update([
            'last_seq' => $nextSeq,
            'last_activity_at' => $ts,
            'updated_at' => $ts,
        ]);

        // Deterministic summary compaction when thread exceeds 12 messages.
        $totalMessages = (int) $db->table('files.v_ai_chat_messages')->where('session_id', $sessionId)->count();
        if ($totalMessages > 12) {
            $older = $db->table('files.v_ai_chat_messages')
                ->where('session_id', $sessionId)->orderBy('seq')->limit($totalMessages - 8)->get();
            $facts = [];
            foreach ($older as $row) {
                $prop = $row->proposal_json ? json_decode((string) $row->proposal_json, true) : null;
                if (is_array($prop) && ($prop['status'] ?? null) === 'applied') {
                    $facts[] = 'Применена правка: '.mb_substr((string) ($prop['text'] ?? $prop['tool'] ?? ''), 0, 80, 'UTF-8');
                } elseif ($row->role === 'user') {
                    $facts[] = 'Запрос: '.mb_substr((string) $row->body, 0, 60, 'UTF-8');
                }
            }
            $summaryText = implode('; ', array_slice($facts, -8));
            if ($summaryText !== '') {
                $db->table('files.v_ai_chat_summaries')->upsert(
                    [[
                        'session_id' => $sessionId,
                        'tenant_id' => $companyId,
                        'project_scope' => 'document',
                        'owner_subject' => 'org_user:'.$actorId,
                        'covered_message_count' => $older->count(),
                        'summary_text' => mb_substr($summaryText, 0, 1500, 'UTF-8'),
                        'updated_at' => $ts,
                    ]],
                    ['session_id'],
                    ['covered_message_count', 'summary_text', 'updated_at'],
                );
            }
        }

        return [
            'message_id' => $assistantMessageId,
            'role' => 'assistant',
            'content' => (string) $reply['content'],
            'proposal' => $reply['proposal'],
            'usage' => $reply['usage'],
            'provider' => (string) $reply['provider'],
            'model' => (string) $reply['model'],
            'context_coverage' => $reply['context_coverage'] ?? null,
        ];
    }

    public function confirmProposal(
        Connection $db,
        string $companyId,
        string $actorId,
        string $nodeId,
        string $sessionId,
        string $messageId,
        string $appliedRevisionId,
        ?string $appliedBlockId,
        ?string $commandId,
    ): array {
        $this->ownedSession($db, $companyId, $actorId, $nodeId, $sessionId);
        $row = $db->table('files.v_ai_chat_messages')
            ->where('session_id', $sessionId)->where('message_id', $messageId)->first()
            ?? throw new NotFoundHttpException();
        $proposal = $row->proposal_json ? json_decode((string) $row->proposal_json, true) : [];
        if (! is_array($proposal)) {
            $proposal = [];
        }
        $proposal['status'] = 'applied';
        $proposal['applied_revision_id'] = $appliedRevisionId;
        $proposal['applied_block_id'] = $appliedBlockId;
        $db->table('files.v_ai_chat_messages')
            ->where('session_id', $sessionId)->where('message_id', $messageId)
            ->update([
                'proposal_json' => json_encode($proposal, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'applied_revision_id' => $appliedRevisionId,
                'applied_block_id' => $appliedBlockId,
                'applied_command_id' => $commandId,
            ]);

        return [
            'message_id' => $messageId,
            'applied_revision_id' => $appliedRevisionId,
            'applied_block_id' => $appliedBlockId,
            'applied_command_id' => $commandId,
            'status' => 'applied',
        ];
    }

    public function rejectProposal(
        Connection $db,
        string $companyId,
        string $actorId,
        string $nodeId,
        string $sessionId,
        string $messageId,
    ): array {
        $this->ownedSession($db, $companyId, $actorId, $nodeId, $sessionId);
        $row = $db->table('files.v_ai_chat_messages')
            ->where('session_id', $sessionId)->where('message_id', $messageId)->first()
            ?? throw new NotFoundHttpException();
        $proposal = $row->proposal_json ? json_decode((string) $row->proposal_json, true) : [];
        if (! is_array($proposal)) {
            $proposal = [];
        }
        $proposal['status'] = 'rejected';
        $db->table('files.v_ai_chat_messages')
            ->where('session_id', $sessionId)->where('message_id', $messageId)
            ->update(['proposal_json' => json_encode($proposal, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);

        return ['message_id' => $messageId, 'status' => 'rejected'];
    }

    private function ownedSession(Connection $db, string $companyId, string $actorId, string $nodeId, string $sessionId): object
    {
        if (! Str::isUuid($sessionId)) {
            throw new NotFoundHttpException();
        }
        $row = $db->table('files.v_ai_chat_sessions')
            ->where('session_id', $sessionId)
            ->where('tenant_id', $companyId)
            ->where('owner_subject', 'org_user:'.$actorId)
            ->where('resource_id', $nodeId)
            ->where('state', '!=', 'deleted')
            ->first();
        if ($row === null) {
            throw new NotFoundHttpException();
        }

        return $row;
    }
}
