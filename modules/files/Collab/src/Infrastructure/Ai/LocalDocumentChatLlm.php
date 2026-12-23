<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Infrastructure\Ai;

use Vaulter\Ai\Core\Workspace\ContextAssembler;

/**
 * Deterministic, keyless local document assistant for Vaulter AI.
 * Runs purely in-memory outside database transactions (S04).
 */
final readonly class LocalDocumentChatLlm
{
    public const string PROVIDER_ID = 'local';
    public const string MODEL_ID = 'vaulter-local-v1';

    /**
     * @param  array{
     *   prompt: string,
     *   pinned_rules: list<string>,
     *   confirmed_summary: ?string,
     *   document_text: string,
     *   outline: list<string>,
     *   selection_text: ?string,
     *   selection_block_id: ?string,
     *   recent_turns: list<array{role:string, content:string, proposal_status?:string|null}>
     * }  $input
     * @return array{
     *   content: string,
     *   proposal: array<string, mixed>|null,
     *   usage: array{input_tokens:int, cached_tokens:int, output_tokens:int, unknown_cost:bool},
     *   provider: string,
     *   model: string,
     *   context_coverage: array<string, mixed>
     * }
     */
    public function respond(array $input): array
    {
        $assembler = new ContextAssembler();
        $assembled = $assembler->assemble([
            'max_bytes' => ContextAssembler::DEFAULT_MAX_BYTES - strlen($input['prompt']),
            'max_tokens' => ContextAssembler::DEFAULT_MAX_TOKENS - ContextAssembler::estimateTokens($input['prompt']),
            'host_policy' => 'Отвечай кратко, по делу, на русском языке. Никогда не выдумывай суммы и даты.',
            'pinned_rules' => $input['pinned_rules'],
            'confirmed_summary' => $input['confirmed_summary'],
            'document_context' => $this->buildDocumentContext($input['outline'], $input['document_text']),
            'selection_text' => $input['selection_text'],
            'recent_turns' => $input['recent_turns'],
        ]);

        $input['pinned_rules'] = $assembled['sections']['pinned_rules'];
        $input['confirmed_summary'] = $assembled['sections']['confirmed_summary'];
        $input['selection_text'] = $assembled['sections']['selection_text'];
        $input['document_text'] = $assembled['sections']['document_context'] ?? '';
        $input['outline'] = array_values(array_filter($input['outline'],
            static fn (string $title): bool => str_contains($input['document_text'], $title)));
        $prompt = trim($input['prompt']);
        $lower = mb_strtolower($prompt, 'UTF-8');
        $rulesLower = mb_strtolower(implode(' ', $input['pinned_rules']), 'UTF-8');
        $keepAmounts = str_contains($rulesLower, 'сумм') || str_contains($rulesLower, 'цифр') || str_contains($rulesLower, 'цен');
        $formal = str_contains($rulesLower, 'делов') || str_contains($rulesLower, 'офиц');
        $selection = (string) ($input['selection_text'] ?? '');
        $blockId = $input['selection_block_id'];

        $proposal = null;
        $reply = '';

        // 1. Ambiguous reference with multiple sections and no selection -> ask clarifying question.
        if ($keepAmounts && preg_match('/округл|измени.{0,12}сумм/u', $lower)) {
            $reply = 'Закреплённое правило требует сохранять суммы. Уточните исключение или измените правило.';
        } elseif (in_array('selection_text', $assembled['coverage']['dropped_sections'], true)) {
            $reply = 'Выделение не помещается в доступный контекст. Выберите меньший фрагмент.';
        } elseif (
            $selection === ''
            && count($input['outline']) >= 2
            && preg_match('/\b(этот пункт|эту фразу|это место|здесь|его|её|их)\b/u', $lower) === 1
            && preg_match('/раздел|пункт\s+\d+|§/u', $lower) !== 1
        ) {
            $sections = implode(', ', array_slice($input['outline'], 0, 5));
            $reply = "Уточните, к какому разделу относится правка ({$sections})? Выделите нужный фрагмент на листе или укажите номер пункта.";
        }
        // 2. Table request.
        elseif (preg_match('/таблиц/u', $lower) === 1) {
            $rows = 4;
            $cols = 3;
            if (preg_match('/(\d{1,2})\s*[×xх]\s*(\d{1,2})/u', $lower, $m) === 1) {
                $rows = max(1, min(30, (int) $m[1]));
                $cols = max(1, min(10, (int) $m[2]));
            }
            $headers = array_slice(['Пункт', 'Ответственный', 'Срок', 'Сумма', 'Статус', 'Примечание'], 0, $cols);
            while (count($headers) < $cols) {
                $headers[] = 'Колонка '.(count($headers) + 1);
            }
            $proposal = [
                'id' => bin2hex(random_bytes(8)),
                'tool' => 'insert_table',
                'rows' => $rows,
                'columns' => $cols,
                'headers' => $headers,
                'status' => 'pending',
                'block_id' => $blockId,
            ];
            $reply = "Подготовил таблицу {$rows}×{$cols} с заголовками: ".implode(', ', $headers).'. Нажмите «Применить», чтобы вставить её в документ.';
        }
        // 3. Explicit quoted insert: Вставь «...»
        elseif (preg_match('/[«"\']([^«»"\']{1,4000})[»"\']/u', $prompt, $m) === 1 && preg_match('/встав|добав|напиши/u', $lower) === 1) {
            $text = $m[1];
            $proposal = [
                'id' => bin2hex(random_bytes(8)),
                'tool' => 'insert_text',
                'text' => $text,
                'status' => 'pending',
                'block_id' => $blockId,
            ];
            $reply = 'Готово предложение для вставки в документ.';
        }
        // 4. Uppercase transform on selection.
        elseif ($selection !== '' && preg_match('/верхн|заглавн|капс/u', $lower) === 1) {
            $text = mb_strtoupper($selection, 'UTF-8');
            $proposal = [
                'id' => bin2hex(random_bytes(8)),
                'tool' => 'replace_block',
                'text' => $text,
                'expected' => $selection,
                'status' => 'pending',
                'block_id' => $blockId,
            ];
            $reply = 'Перевёл выделенный фрагмент в верхний регистр. Нажмите «Применить», чтобы заменить текст.';
        }
        // 5. Rewrite / improve / shorten with respect to pinned rules (e.g. "Сохраняй суммы").
        elseif ($selection !== '' && preg_match('/перепиш|сократ|улучш|делов|исправ|сделай|отредакт/u', $lower) === 1) {
            $rewritten = $this->rewritePreservingRules($selection, $keepAmounts, $formal);
            $proposal = [
                'id' => bin2hex(random_bytes(8)),
                'tool' => 'replace_block',
                'text' => $rewritten,
                'expected' => $selection,
                'status' => 'pending',
                'block_id' => $blockId,
            ];
            $notes = [];
            if ($keepAmounts) {
                $notes[] = 'все суммы сохранены без изменений';
            }
            if ($formal) {
                $notes[] = 'использован деловой стиль';
            }
            $suffix = $notes !== [] ? ' ('.implode(', ', $notes).')' : '';
            $reply = "Подготовил обновлённую редакцию выделенного фрагмента{$suffix}. Проверьте и нажмите «Применить».";
        }
        // 6. Recall / question about pinned rules or prior context.
        elseif (preg_match('/правил|услови|помни|что мы|итог|сумм|срок/u', $lower) === 1) {
            $parts = [];
            if ($input['pinned_rules'] !== []) {
                $parts[] = 'Активные условия работы: '.implode('; ', $input['pinned_rules']).'.';
            }
            if ($input['confirmed_summary'] !== null && trim($input['confirmed_summary']) !== '') {
                $parts[] = 'Зафиксированный контекст диалога: '.trim($input['confirmed_summary']);
            }
            $amounts = [];
            if (preg_match_all('/\d[\d\s\x{00a0}]*(?:руб\.?|₽|USD|EUR|%)/u', $input['document_text'], $am) > 0) {
                $amounts = array_values(array_unique(array_map('trim', $am[0])));
            }
            if ($amounts !== []) {
                $parts[] = 'В текущем документе указаны значения: '.implode(', ', array_slice($amounts, 0, 8)).'.';
            }
            $rejectedCount = count(array_filter(
                $input['recent_turns'],
                static fn (array $t): bool => ($t['proposal_status'] ?? null) === 'rejected',
            ));
            if ($rejectedCount > 0) {
                $parts[] = "Отклонённые варианты ({$rejectedCount}) не считаются частью документа.";
            }
            $reply = $parts !== [] ? implode(' ', $parts) : 'В текущем диалоге пока нет закреплённых условий или зафиксированных сумм.';
        }
        // 7. Generic invitation / clause drafting.
        elseif (preg_match('/приглаш|встреч|письм|формулир|пункт|текст/u', $lower) === 1) {
            $draft = $formal
                ? 'Уважаемые коллеги, приглашаем вас принять участие в рабочем совещании для согласования актуальной редакции документа. Просим предварительно ознакомиться с основными пунктами и направить замечания.'
                : 'Коллеги, приглашаем на встречу, чтобы обсудить и согласовать правки к документу. Пожалуйста, посмотрите текст заранее.';
            $proposal = [
                'id' => bin2hex(random_bytes(8)),
                'tool' => 'insert_text',
                'text' => $draft,
                'status' => 'pending',
                'block_id' => $blockId,
            ];
            $reply = 'Подготовил черновик формулировки. Нажмите «Применить», чтобы вставить текст в документ.';
        } else {
            $ruleHint = $input['pinned_rules'] !== []
                ? ' Учитываю условия: '.implode('; ', $input['pinned_rules']).'.'
                : '';
            $reply = "Принял запрос «{$prompt}». Выделите фрагмент текста для точной правки или попросите вставить текст/таблицу.{$ruleHint}";
        }

        $inputTokens = $assembled['coverage']['estimated_tokens'] + ContextAssembler::estimateTokens($prompt);
        $outputTokens = ContextAssembler::estimateTokens($reply.($proposal ? json_encode($proposal, JSON_UNESCAPED_UNICODE) : ''));

        return [
            'content' => $reply,
            'proposal' => $proposal,
            'usage' => [
                'input_tokens' => $inputTokens,
                'cached_tokens' => 0,
                'output_tokens' => $outputTokens,
                'unknown_cost' => false,
            ],
            'provider' => self::PROVIDER_ID,
            'model' => self::MODEL_ID,
            'context_coverage' => $assembled['coverage'],
        ];
    }

    /** @param list<string> $outline */
    private function buildDocumentContext(array $outline, string $text): string
    {
        $parts = [];
        if ($outline !== []) {
            $parts[] = "Разделы документа:\n- ".implode("\n- ", array_slice($outline, 0, 20));
        }
        if (trim($text) !== '') {
            $parts[] = "Текст документа:\n".mb_substr(trim($text), 0, 12000, 'UTF-8');
        }

        return implode("\n\n", $parts);
    }

    private function rewritePreservingRules(string $text, bool $keepAmounts, bool $formal): string
    {
        $clean = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
        if ($formal) {
            $clean = preg_replace(
                ['/\bпожалуйста\b/iu', '/\bнадо\b/iu', '/\bнужно\b/iu', '/\bбыстро\b/iu', '/\bок\b/iu'],
                ['просим', 'необходимо', 'следует', 'в кратчайший срок', 'согласовано'],
                $clean,
            ) ?? $clean;
            $clean = rtrim($clean, '.!').'.';
            if (! str_starts_with($clean, 'Настоящим') && mb_strlen($clean, 'UTF-8') < 180) {
                $clean = 'Согласно согласованным условиям: '.$clean;
            }
        } elseif ($keepAmounts) {
            $clean = rtrim($clean, '.!').' (суммы сохранены без изменений).';
        } else {
            $clean = rtrim($clean, '.!').'.';
        }

        return $clean;
    }
}
