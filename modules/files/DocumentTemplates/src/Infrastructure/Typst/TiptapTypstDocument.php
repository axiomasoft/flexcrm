<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Infrastructure\Typst;

use FlexCrm\Modules\DocumentTemplates\Domain\Problems\DocumentTemplatesProblems;
use JsonException;
use stdClass;

final class TiptapTypstDocument
{
    /** @return array{"source.typ":string,"text.json":string} */
    public function compile(string $source): array
    {
        if (strlen($source) > 1_048_576) {
            throw DocumentTemplatesProblems::fromCode('template_security_violation');
        }
        try {
            $root = json_decode($source, depth: 40, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw DocumentTemplatesProblems::fromCode('template_security_violation');
        }
        if (!$root instanceof stdClass || ($root->type ?? null) !== 'doc') {
            throw DocumentTemplatesProblems::fromCode('template_security_violation');
        }
        $strings = [];
        $remaining = 10_000;
        $body = $this->node($root, $strings, $remaining, 0);

        return [
            'source.typ' => "#set text(font: \"Noto Sans\", lang: \"ru\")\n#let data = json(\"text.json\")\n".$body,
            'text.json' => json_encode($strings, JSON_THROW_ON_ERROR),
        ];
    }

    /**
     * @param list<string> $strings
     * @param-out list<string> $strings
     */
    private function node(mixed $node, array &$strings, int &$remaining, int $depth): string
    {
        if (!$node instanceof stdClass || !is_string($node->type ?? null) || --$remaining < 0 || $depth > 24) {
            throw DocumentTemplatesProblems::fromCode('template_security_violation');
        }
        if ($node->type === 'text') {
            if (!is_string($node->text ?? null)) {
                throw DocumentTemplatesProblems::fromCode('template_security_violation');
            }
            $text = '#text(data.at('.count($strings).'))';
            $strings[] = $node->text;
            foreach ($this->markNames($node->marks ?? []) as $mark) {
                $text = match ($mark) {
                    'bold' => '#strong['.$text.']',
                    'italic' => '#emph['.$text.']',
                    'strike' => '#strike['.$text.']',
                    'underline' => '#underline['.$text.']',
                    default => throw DocumentTemplatesProblems::fromCode('template_security_violation'),
                };
            }

            return $text;
        }
        $children = $node->content ?? [];
        if (!is_array($children)) {
            throw DocumentTemplatesProblems::fromCode('template_security_violation');
        }
        if ($node->type === 'table') {
            return $this->table($children, $strings, $remaining, $depth);
        }
        $rendered = [];
        foreach ($children as $child) {
            $rendered[] = $this->node($child, $strings, $remaining, $depth + 1);
        }
        $body = implode('', $rendered);

        return match ($node->type) {
            'doc', 'listItem', 'tableCell', 'tableHeader' => $body,
            'paragraph' => "#block[".$body."]\n",
            'heading' => '#heading(level: '.$this->level($node).')['.$body."]\n",
            'hardBreak' => '#linebreak()',
            'blockquote' => '#quote(block: true)['.$body.']',
            'bulletList' => $this->collection('list', $rendered),
            'orderedList' => $this->collection('enum', $rendered),
            'horizontalRule' => "#line(length: 100%)\n",
            default => throw DocumentTemplatesProblems::fromCode('template_security_violation'),
        };
    }

    /**
     * @param list<mixed> $rows
     * @param list<string> $strings
     * @param-out list<string> $strings
     */
    private function table(array $rows, array &$strings, int &$remaining, int $depth): string
    {
        $columns = null;
        $output = [];
        foreach ($rows as $row) {
            if (!$row instanceof stdClass || ($row->type ?? null) !== 'tableRow' || !is_array($row->content ?? null)
                || --$remaining < 0 || count($row->content) < 1 || count($row->content) > 16) {
                throw DocumentTemplatesProblems::fromCode('template_security_violation');
            }
            $columns ??= count($row->content);
            if ($columns !== count($row->content)) {
                throw DocumentTemplatesProblems::fromCode('template_security_violation');
            }
            foreach ($row->content as $cell) {
                if (!$cell instanceof stdClass || !in_array($cell->type ?? null, ['tableCell', 'tableHeader'], true)
                    || ($cell->attrs->colspan ?? 1) !== 1 || ($cell->attrs->rowspan ?? 1) !== 1) {
                    throw DocumentTemplatesProblems::fromCode('template_security_violation');
                }
                $contents = $this->node($cell, $strings, $remaining, $depth + 2);
                $output[] = $cell->type === 'tableHeader' ? '[#strong['.$contents.']]' : '['.$contents.']';
            }
        }
        if ($columns === null) {
            throw DocumentTemplatesProblems::fromCode('template_security_violation');
        }

        return '#table(columns: '.$columns.', '.implode(', ', $output).")\n";
    }

    /** @return list<string> */
    private function markNames(mixed $marks): array
    {
        if (!is_array($marks) || count($marks) > 4) {
            throw DocumentTemplatesProblems::fromCode('template_security_violation');
        }

        return array_map(static function (mixed $mark): string {
            if (!$mark instanceof stdClass || !is_string($mark->type ?? null)) {
                throw DocumentTemplatesProblems::fromCode('template_security_violation');
            }

            return $mark->type;
        }, $marks);
    }

    private function level(stdClass $node): int
    {
        $level = $node->attrs->level ?? 1;

        return is_int($level) && $level >= 1 && $level <= 6 ? $level : throw DocumentTemplatesProblems::fromCode('template_security_violation');
    }

    /** @param list<string> $items */
    private function collection(string $function, array $items): string
    {
        return '#'.$function.'('.implode(', ', array_map(static fn (string $item): string => '['.$item.']', $items)).")\n";
    }
}
