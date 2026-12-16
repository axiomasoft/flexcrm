<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Workspace;

/** Local, keyless proposal provider. The editor applies a single accepted change via its Yjs session. */
final class LocalDocumentAssistant implements DocumentAssistant
{
    public function propose(string $id, string $prompt, string $selection): array
    {
        $request = trim($prompt);
        $reply = ['id' => $id, 'provider' => 'local'];
        if (preg_match('/таблиц|\btable\b/iu', $request)) {
            $rows = 4;
            $cols = 3;
            if (preg_match('/(\d+)\s*[xх×*]\s*(\d+)/iu', $request, $size)) {
                [, $rows, $cols] = $size;
            } else {
                if (preg_match('/(\d+)\s*строк/iu', $request, $size)) {
                    $rows = $size[1];
                }
                if (preg_match('/(\d+)\s*(столб|колон)/iu', $request, $size)) {
                    $cols = $size[1];
                }
            }
            abort_unless($rows >= 1 && $rows <= 30 && $cols >= 1 && $cols <= 10, 422);
            $headers = match (true) {
                (bool) preg_match('/бюджет|расход|смет/iu', $request) => ['Статья', 'План', 'Факт', 'Отклонение'],
                (bool) preg_match('/товар|цен/iu', $request) => ['Товар', 'Количество', 'Цена', 'Сумма'],
                default => ['Задача', 'Ответственный', 'Срок', 'Статус'],
            };

            return $reply + ['tool' => 'insert_table', 'rows' => (int) $rows, 'columns' => (int) $cols,
                'headers' => array_slice($headers, 0, (int) $cols)];
        }
        $text = match (true) {
            $selection !== '' && (bool) preg_match('/заглавн|верхн.*регистр/iu', $request) => mb_strtoupper($selection),
            $selection !== '' && (bool) preg_match('/строчн|нижн.*регистр/iu', $request) => mb_strtolower($selection),
            $selection !== '' && (bool) preg_match('/сократ|кратк/iu', $request) => preg_split('/(?<=[.!?])\s+/u', $selection, 2)[0],
            (bool) preg_match('/[«"](.+)[»"]/us', $request, $literal) => $literal[1],
            (bool) preg_match('/письм|пригла/iu', $request) => 'Коллеги, добрый день! Предлагаю обсудить '.($selection ?: 'план работ на ближайшую неделю').'. Пришлите, пожалуйста, удобное время для встречи.',
            (bool) preg_match('/повестк|план|встреч/iu', $request) => 'Цель встречи — согласовать '.($selection ?: 'план работ').'. Обсудим текущие результаты, распределим задачи и зафиксируем сроки.',
            default => preg_replace('/^(?:напиши|добавь|вставь|создай)\s+(?:мне\s+)?(?:текст[: ]+)?/iu', '', $request),
        };
        abort_if(trim($text) === '', 422);

        return $reply + ['tool' => 'insert_text', 'text' => $text];
    }
}
