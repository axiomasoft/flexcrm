<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Infrastructure\Ai;

use FlexChassis\Kernel\Database\TransactionState;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\Modules\Collab\Infrastructure\Vaulter\DocumentEditHistory;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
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
        int $limit = self::PAGE_SIZE,
    ): array {
        $limit = max(1, min(self::PAGE_SIZE, $limit));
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
            $pivot = (clone $query)->where('session_id', $cursor)->first(['last_activity_at'])
                ?? throw new BadRequestHttpException('Недействительный курсор.');
            $query->whereRaw('(last_activity_at, session_id) < (?, ?)', [$pivot->last_activity_at, $cursor]);
        }
        $rows = $query->orderByDesc('last_activity_at')->orderByDesc('session_id')->limit($limit + 1)->get();
        $out = [];
        foreach ($rows->take($limit) as $row) {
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
            'next_cursor' => $rows->count() > $limit ? ($out[$limit - 1]['session_id'] ?? null) : null,
        ];
    }

    /** @param array<string, mixed> $input */
    public function openSession(Connection $db, string $companyId, string $actorId, string $nodeId, array $input): array
    {
        $owner = 'org_user:'.$actorId;
        $this->requireLocal($input);
        $clientRequestId = $input['client_request_id'] ?? null;
        if (!is_string($clientRequestId) || !preg_match('/\A[A-Za-z0-9._:-]{1,128}\z/', $clientRequestId)) {
            throw new BadRequestHttpException('Укажите ключ создания диалога.');
        }
        $title = isset($input['title']) && is_string($input['title']) ? mb_substr(trim(strip_tags($input['title'])), 0, 160) : '';
        if ($title === '') {
            $title = 'Новый диалог';
        }
        $retention = isset($input['retention_seconds']) && is_int($input['retention_seconds'])
            ? max(60, min(604800, $input['retention_seconds']))
            : self::DEFAULT_RETENTION_SECONDS;

        $id = UuidV7::generate();
        $inserted = $db->table('files.v_ai_chat_sessions')->insertOrIgnore([
            'session_id' => $id,
            'tenant_id' => $companyId,
            'project_scope' => 'document',
            'owner_subject' => $owner,
            'resource_id' => $nodeId,
            'profile_revision' => 'v1',
            'title' => $title,
            'client_request_id' => $clientRequestId,
            'selected_provider' => LocalDocumentChatLlm::PROVIDER_ID,
            'selected_model' => LocalDocumentChatLlm::MODEL_ID,
            'state' => 'active',
            'last_seq' => 0,
            'retention_until' => now()->addSeconds($retention)->format('Y-m-d H:i:s.uP'),
            'last_activity_at' => now()->format('Y-m-d H:i:s.uP'),
            'created_at' => now()->format('Y-m-d H:i:s.uP'),
            'updated_at' => now()->format('Y-m-d H:i:s.uP'),
        ]);

        if (!$inserted) {
            $id = $db->table('files.v_ai_chat_sessions')
                ->where('tenant_id', $companyId)->where('owner_subject', $owner)
                ->where('resource_id', $nodeId)->where('client_request_id', $clientRequestId)
                ->value('session_id') ?? throw new ConflictHttpException('Ключ диалога уже занят.');
        }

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
        $session = $this->ownedSession($db, $companyId, $actorId, $nodeId, $sessionId, lock: false);
        $msgQuery = $db->table('files.v_ai_chat_messages')->where('session_id', $sessionId);
        if ($before !== null && $before !== '') {
            $mark = $db->table('files.v_ai_chat_messages')
                ->where('session_id', $sessionId)->where('message_id', $before)->first(['seq']);
            if ($mark === null) {
                throw new BadRequestHttpException('Недействительный курсор.');
            }
            $msgQuery->where('seq', '<', (int) $mark->seq);
        }
        $rows = $msgQuery->orderByDesc('seq')->limit(self::PAGE_SIZE + 1)->get();
        $hasOlder = $rows->count() > self::PAGE_SIZE;
        $slice = $rows->take(self::PAGE_SIZE)->reverse()->values();
        // The first checkpoint covering an update may arrive after the confirmation.
        $digests = $slice->whereNull('applied_revision_id')->pluck('applied_command_id')->filter()->all();
        $revisions = $digests === [] ? [] : $this->edits($db, $companyId, $actorId, $nodeId)
            ->where('ai_assisted', true)->whereIn('sha256', $digests)->whereNotNull('edit_revision_id')
            ->pluck('edit_revision_id', 'sha256')->all();
        $messages = [];
        foreach ($slice as $row) {
            if ($row->applied_command_id !== null) {
                $row->applied_revision_id ??= $revisions[$row->applied_command_id] ?? null;
            }
            $messages[] = $this->visibleMessage($row);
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
                'configured' => $session->selected_provider === LocalDocumentChatLlm::PROVIDER_ID
                    && $session->selected_model === LocalDocumentChatLlm::MODEL_ID,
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
        $this->ownedSession($db, $companyId, $actorId, $nodeId, $sessionId);
        $this->requireLocal($input);
        $patch = ['updated_at' => now()->format('Y-m-d H:i:s.uP')];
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
        $patch['consented_recipient'] = null;
        $db->table('files.v_ai_chat_sessions')->where('session_id', $sessionId)->update($patch);

        return $this->showSession($db, $companyId, $actorId, $nodeId, $sessionId);
    }

    public function setState(Connection $db, string $companyId, string $actorId, string $nodeId, string $sessionId, string $state): array
    {
        $this->ownedSession($db, $companyId, $actorId, $nodeId, $sessionId);
        if (!in_array($state, ['active', 'archived'], true)) {
            throw new BadRequestHttpException('Недопустимое состояние диалога.');
        }
        $db->table('files.v_ai_chat_sessions')->where('session_id', $sessionId)->update([
            'state' => $state,
            'updated_at' => now()->format('Y-m-d H:i:s.uP'),
            ...($state === 'active' ? ['last_activity_at' => now()->format('Y-m-d H:i:s.uP')] : []),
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
            'title' => '',
            'consented_recipient' => null,
            'deleted_at' => now()->format('Y-m-d H:i:s.uP'),
            'updated_at' => now()->format('Y-m-d H:i:s.uP'),
            'provider_cleanup_state' => $cleanupState,
        ]);

        return ['session_id' => $sessionId, 'state' => 'deleted', 'provider_cleanup_state' => $cleanupState];
    }

    /** @return list<array<string, mixed>> */
    public function listRules(Connection $db, string $companyId, string $actorId, string $nodeId, string $sessionId): array
    {
        $this->ownedSession($db, $companyId, $actorId, $nodeId, $sessionId, lock: false);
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
        $ts = now()->format('Y-m-d H:i:s.uP');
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
        $ts = now()->format('Y-m-d H:i:s.uP');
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
        $this->requireLocal(['provider' => $session->selected_provider, 'model' => $session->selected_model]);
        $messageId = $input['message_id'] ?? null;
        if (!is_string($messageId) || !preg_match('/\A[A-Za-z0-9._:-]{1,128}\z/', $messageId)) {
            throw new BadRequestHttpException('Укажите ключ сообщения.');
        }
        $selection = $input['selection'] ?? null;
        $hash = hash('sha256', json_encode([
            $content, $selection['excerpt'] ?? null, $selection['block_id'] ?? null,
            $input['document_text'] ?? '', $input['outline'] ?? [],
        ], JSON_THROW_ON_ERROR));
        $messages = $db->table('files.v_ai_chat_messages')->where('session_id', $sessionId);
        $existing = (clone $messages)->where('message_id', $messageId)->first();
        if ($existing !== null) {
            if ($existing->role !== 'user' || $existing->request_hash !== $hash) {
                throw new ConflictHttpException('Ключ использован для другого запроса.');
            }
            $answer = (clone $messages)->where('run_id', $existing->run_id)->where('role', 'assistant')->first();
            if ($answer !== null) {
                return ['duplicate' => true, 'user_message_id' => $messageId, 'session_id' => $sessionId,
                    'assistant' => $this->visibleMessage($answer)];
            }
            if ((int) $existing->seq !== (int) $session->last_seq) {
                throw new ConflictHttpException('Запрос устарел.');
            }
        }

        // Do not hold the lock during inference. A timed-out local attempt can be replaced,
        // but the old worker cannot commit once its run_id or sequence has been superseded.
        if ((clone $messages)->where('seq', $session->last_seq)->where('role', 'user')
            ->whereRaw("created_at > clock_timestamp() - interval '60 seconds'")->exists()) {
            throw new ConflictHttpException('Дождитесь ответа на предыдущее сообщение.');
        }
        $nextSeq = $existing ? (int) $existing->seq : (int) $session->last_seq + 1;
        $run = UuidV7::generate();
        $ts = now()->format('Y-m-d H:i:s.uP');
        if ($existing) {
            $messages->where('message_id', $messageId)->update(['run_id' => $run, 'created_at' => $ts]);
        } else {
            $messages->insert([
                'session_id' => $sessionId,
                'message_id' => $messageId,
                'request_hash' => $hash,
                'run_id' => $run,
                'seq' => $nextSeq,
                'role' => 'user',
                'author_subject' => 'org_user:'.$actorId,
                'body' => $content,
                'selection_json' => $selection !== null ? json_encode($selection, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) : null,
                'created_at' => $ts,
            ]);
        }

        // Auto-title on the very first user turn if still default.
        $sessionPatch = ['last_seq' => $nextSeq, 'last_activity_at' => $ts, 'updated_at' => $ts];
        if ((string) $session->title === 'Новый диалог' && $nextSeq === 1) {
            $sessionPatch['title'] = mb_substr(preg_replace('/\s+/u', ' ', $content) ?? $content, 0, 60, 'UTF-8');
        }
        $db->table('files.v_ai_chat_sessions')->where('session_id', $sessionId)->update($sessionPatch);

        $rules = $db->table('files.v_ai_chat_rules')
            ->where('session_id', $sessionId)->where('pinned', true)->orderBy('created_at')->orderBy('rule_id')->pluck('body')->all();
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
            'run_id' => $run,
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
    public function generateReply(Connection $db, array $prepared): array
    {
        if (TransactionState::isOpen($db)) {
            throw new \LogicException('Chat inference requires committed intent.');
        }

        return $this->llm->respond($prepared) + ['run_id' => $prepared['run_id'], 'seq' => $prepared['seq']];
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
        if ($session->state !== 'active' || (int) $session->last_seq !== $reply['seq']
            || !$db->table('files.v_ai_chat_messages')->where('session_id', $sessionId)
                ->where('seq', $reply['seq'])->where('role', 'user')->where('run_id', $reply['run_id'])->exists()) {
            throw new ConflictHttpException('Диалог изменился до получения ответа.');
        }
        $nextSeq = (int) $session->last_seq + 1;
        $assistantMessageId = UuidV7::generate();
        $ts = now()->format('Y-m-d H:i:s.uP');
        $db->table('files.v_ai_chat_messages')->insert([
            'session_id' => $sessionId,
            'message_id' => $assistantMessageId,
            'run_id' => $reply['run_id'],
            'seq' => $nextSeq,
            'role' => 'assistant',
            'body' => (string) $reply['content'],
            'proposal_json' => $reply['proposal'] !== null ? json_encode($reply['proposal'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) : null,
            'usage_json' => json_encode($reply['usage'] + ['context_coverage' => $reply['context_coverage']], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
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
        if ($nextSeq > 12) {
            $older = $db->table('files.v_ai_chat_messages')
                ->where('session_id', $sessionId)->where('seq', '<=', $nextSeq - 8)
                ->where('role', 'assistant')->where('proposal_json->status', 'applied')
                ->whereRaw("applied_command_id ~ '^[0-9a-f]{64}$'")
                ->orderByDesc('seq')->limit(8)->get()->reverse();
            $facts = [];
            foreach ($older as $row) {
                $prop = $row->proposal_json ? json_decode((string) $row->proposal_json, true) : null;
                if (is_array($prop) && ($prop['status'] ?? null) === 'applied') {
                    $facts[] = 'Применена правка: '.mb_substr((string) ($prop['text'] ?? $prop['tool'] ?? ''), 0, 80, 'UTF-8');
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
                        'covered_message_count' => $nextSeq - 8,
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
            'run_id' => $reply['run_id'],
            'role' => 'assistant',
            'content' => (string) $reply['content'],
            'proposal' => $reply['proposal'],
            'usage' => $reply['usage'],
            'provider' => (string) $reply['provider'],
            'model' => (string) $reply['model'],
            'context_coverage' => $reply['context_coverage'] ?? null,
        ];
    }

    private function visibleMessage(object $row): array
    {
        $usage = $row->usage_json ? json_decode($row->usage_json, true, flags: JSON_THROW_ON_ERROR) : null;
        $coverage = $usage['context_coverage'] ?? null;
        unset($usage['context_coverage']);
        $proposal = $row->proposal_json ? json_decode($row->proposal_json, true, flags: JSON_THROW_ON_ERROR) : null;
        if (($proposal['status'] ?? null) === 'applied') {
            // Legacy confirmations carried an unverified, client-supplied head.
            if (!preg_match('/\A[0-9a-f]{64}\z/', (string) $row->applied_command_id)) {
                $row->applied_revision_id = null;
                $row->applied_block_id = null;
                $proposal['status'] = 'unverified';
            }
            $proposal['applied_revision_id'] = $row->applied_revision_id;
            $proposal['applied_block_id'] = $row->applied_block_id;
        }

        return [
            'message_id' => (string) $row->message_id,
            'role' => (string) $row->role,
            'run_id' => $row->run_id,
            'content' => (string) $row->body,
            'selection' => $row->selection_json ? json_decode((string) $row->selection_json, true) : null,
            'proposal' => $proposal,
            'applied_revision_id' => $row->applied_revision_id,
            'applied_block_id' => $row->applied_block_id,
            'usage' => $usage,
            'context_coverage' => $coverage,
            'provider' => $row->provider,
            'model' => $row->model,
        ];
    }

    public function confirmProposal(
        Connection $db,
        string $companyId,
        string $actorId,
        string $nodeId,
        string $sessionId,
        string $messageId,
        string $digest,
    ): array {
        if (!preg_match('/\A[0-9a-f]{64}\z/', $digest)) {
            throw new BadRequestHttpException('Недействительная квитанция.');
        }
        $session = $this->ownedSession($db, $companyId, $actorId, $nodeId, $sessionId);
        $row = $db->table('files.v_ai_chat_messages')
            ->where('session_id', $sessionId)->where('message_id', $messageId)
            ->where('role', 'assistant')->whereNotNull('proposal_json')->first()
            ?? throw new NotFoundHttpException();
        $proposal = json_decode($row->proposal_json, true, flags: JSON_THROW_ON_ERROR);
        if ($proposal['status'] === 'applied' && $row->applied_command_id === $digest) {
            return ['message_id' => $messageId, 'status' => 'applied', 'applied_revision_id' => $row->applied_revision_id,
                'applied_block_id' => $row->applied_block_id];
        }
        if ($session->state !== 'active' || $proposal['status'] !== 'pending') {
            throw new ConflictHttpException('Предложение уже обработано.');
        }

        // Match exactly one signed room update, including the actor and current generation.
        $receipts = $this->edits($db, $companyId, $actorId, $nodeId)
            ->where('sha256', $digest)->where('ai_assisted', false)
            ->whereRaw("committed_at >= date_trunc('second', ?::timestamptz)", [$row->created_at]);
        $matches = (clone $receipts)->lockForUpdate()->limit(2)->get();
        if ($matches->count() !== 1) {
            throw new ConflictHttpException('Нет однозначной квитанции правки.');
        }
        $receipt = $matches->first();
        $edits = json_decode($receipt->edit_ranges, true, flags: JSON_THROW_ON_ERROR);
        if (!DocumentEditHistory::valid($edits) || $edits['truncated'] || !$edits['ranges']) {
            throw new ConflictHttpException('Невозможно подтвердить фрагмент.');
        }
        $blocks = array_unique(array_map(static fn ($range) => $range['block_id'] ?? null, $edits['ranges']));
        $appliedBlockId = count($blocks) === 1 ? reset($blocks) : null;
        if ($proposal['tool'] === 'replace_block' && isset($proposal['block_id']) && $proposal['block_id'] !== $appliedBlockId) {
            throw new ConflictHttpException('Фрагмент изменился.');
        }
        if ($receipts->where('update_id', $receipt->update_id)->update(['ai_assisted' => true]) !== 1) {
            throw new ConflictHttpException('Редакция изменилась.');
        }
        $appliedRevisionId = $receipt->edit_revision_id;
        $proposal['status'] = 'applied';
        $proposal['applied_revision_id'] = $appliedRevisionId;
        $proposal['applied_block_id'] = $appliedBlockId;
        $db->table('files.v_ai_chat_messages')
            ->where('session_id', $sessionId)->where('message_id', $messageId)
            ->update([
                'proposal_json' => json_encode($proposal, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'applied_revision_id' => $appliedRevisionId,
                'applied_block_id' => $appliedBlockId,
                'applied_command_id' => $digest,
            ]);

        return [
            'message_id' => $messageId,
            'applied_revision_id' => $appliedRevisionId,
            'applied_block_id' => $appliedBlockId,
            'applied_command_id' => $digest,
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
            ->where('session_id', $sessionId)->where('message_id', $messageId)
            ->where('role', 'assistant')->whereNotNull('proposal_json')->first()
            ?? throw new NotFoundHttpException();
        $proposal = json_decode($row->proposal_json, true, flags: JSON_THROW_ON_ERROR);
        if (!in_array($proposal['status'], ['pending', 'rejected'], true)) {
            throw new ConflictHttpException('Предложение уже обработано.');
        }
        $proposal['status'] = 'rejected';
        $db->table('files.v_ai_chat_messages')
            ->where('session_id', $sessionId)->where('message_id', $messageId)
            ->update(['proposal_json' => json_encode($proposal, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);

        return ['message_id' => $messageId, 'status' => 'rejected'];
    }

    private function edits(Connection $db, string $companyId, string $actorId, string $nodeId): Builder
    {
        return $db->table('files.v_collaboration_receipts')
            ->where('tenant_id', $companyId)->where('edit_actor', $actorId)
            ->whereExists($db->table('files.v_documents as d')
                ->where('d.tenant_id', $companyId)->where('d.node_id', $nodeId)->where('d.type', 'vaulter/rich-text')
                ->whereColumn('d.id', 'v_collaboration_receipts.document_id')
                ->whereColumn('d.collab_epoch', 'v_collaboration_receipts.generation'));
    }

    private function requireLocal(array $input): void
    {
        if (($input['provider'] ?? LocalDocumentChatLlm::PROVIDER_ID) !== LocalDocumentChatLlm::PROVIDER_ID
            || ($input['model'] ?? LocalDocumentChatLlm::MODEL_ID) !== LocalDocumentChatLlm::MODEL_ID
            || isset($input['recipient']) || isset($input['consented_recipient'])) {
            throw new BadRequestHttpException('Внешняя модель не подключена.');
        }
    }

    private function ownedSession(Connection $db, string $companyId, string $actorId, string $nodeId, string $sessionId, bool $lock = true): object
    {
        if (! Str::isUuid($sessionId)) {
            throw new NotFoundHttpException();
        }
        if ($lock && !$db->transactionLevel()) {
            throw new \LogicException('Chat mutations require a transaction.');
        }
        $row = $db->table('files.v_ai_chat_sessions')
            ->where('session_id', $sessionId)
            ->where('tenant_id', $companyId)
            ->where('owner_subject', 'org_user:'.$actorId)
            ->where('resource_id', $nodeId)
            ->where('state', '!=', 'deleted')
            ->where('retention_until', '>', $db->raw('statement_timestamp()'))
            ->when($lock, static fn (Builder $query) => $query->lockForUpdate())
            ->first();
        if ($row === null) {
            throw new NotFoundHttpException();
        }

        return $row;
    }
}
