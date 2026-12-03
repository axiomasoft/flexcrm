<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Infrastructure\Ooxml;

use DOMElement;
use FlexCrm\Modules\DocumentTemplates\Domain\Problems\DocumentTemplatesProblems;

final class OoxmlPartCompiler
{
    /** @return array<string,mixed>|string */
    public function compile(DOMElement $element): array|string
    {
        if ($element->namespaceURI !== SafeOoxmlXml::WORD || !str_contains($element->textContent, '{')) {
            return $this->xml($element);
        }
        if ($element->localName === 'p') {
            return $this->paragraph($element);
        }
        if ($element->localName === 'tr') {
            $rowText = '';
            foreach ($element->getElementsByTagNameNS(SafeOoxmlXml::WORD, 't') as $textRun) {
                $rowText .= $textRun->textContent;
            }
            if ($this->marker(trim($rowText))) {
                return ['marker' => trim($rowText)];
            }
        }

        $shell = $element->cloneNode(false);
        if (!$shell instanceof DOMElement) {
            throw DocumentTemplatesProblems::fromCode('template_security_violation');
        }
        $shell->appendChild($element->ownerDocument->createComment('merge-children'));
        [$before, $after] = explode('<!--merge-children-->', $this->xml($shell), 2);
        $children = [];
        foreach ($element->childNodes as $child) {
            $children[] = $child instanceof DOMElement ? $this->compile($child) : $element->ownerDocument->saveXML($child);
        }

        return ['before' => $before, 'after' => $after, 'children' => $children];
    }

    /** @return array{marker:string}|array{xml:string,text:string}|array{xml:string,slots:list<string>}|string */
    private function paragraph(DOMElement $element): array|string
    {
        $runs = iterator_to_array($element->getElementsByTagNameNS(SafeOoxmlXml::WORD, 't'));
        $text = implode('', array_map(static fn (DOMElement $run): string => $run->textContent, $runs));
        if (!str_contains($text, '{{')) {
            return $this->xml($element);
        }
        if ($this->marker(trim($text))) {
            return ['marker' => trim($text)];
        }

        // Join split directives while leaving ordinary text in its original runs.
        preg_match_all('/\{\{[^{}]*\}\}/u', $text, $matches, PREG_OFFSET_CAPTURE);
        if ($matches[0] === [] || preg_match('/\{\{|\}\}/', preg_replace('/\{\{[^{}]*\}\}/u', '', $text) ?? '') === 1) {
            throw DocumentTemplatesProblems::fromCode('template_security_violation');
        }
        $tokens = array_column($matches[0], 0);
        if (preg_match('/\{\{\s*(?:[#\/]|else\s*\}\})/u', $text) === 1) {
            // Inline blocks must share a paragraph and use the formatting of its first run.
            foreach ($runs as $run) {
                $run->textContent = '';
            }
            $runs[0]->setAttributeNS('http://www.w3.org/XML/1998/namespace', 'xml:space', 'preserve');
            $runs[0]->appendChild($element->ownerDocument->createComment('merge-slot'));

            return ['xml' => $this->xml($element), 'text' => $text];
        }

        $offsets = [];
        $cursor = 0;
        foreach ($runs as $run) {
            $offsets[] = $cursor;
            $cursor += strlen($run->textContent);
        }
        foreach (array_reverse($matches[0], true) as $index => [$directive, $offset]) {
            $end = $offset + strlen($directive);
            foreach ($runs as $runIndex => $run) {
                $start = $offsets[$runIndex];
                $length = ($offsets[$runIndex + 1] ?? $cursor) - $start;
                if ($start >= $end || $start + $length <= $offset) {
                    continue;
                }
                $run->setAttributeNS('http://www.w3.org/XML/1998/namespace', 'xml:space', 'preserve');
                $local = max($offset - $start, 0);
                $replacement = $start <= $offset ? '<!--merge-slot-'.$index.'-->' : '';
                $run->textContent = substr_replace($run->textContent, $replacement, $local, min($length, $end - $start) - $local);
            }
        }
        $xml = $this->xml($element);
        if (substr_count($xml, '&lt;!--merge-slot-') !== count($tokens)) {
            throw DocumentTemplatesProblems::fromCode('template_security_violation');
        }

        $xml = preg_replace('/&lt;!--merge-slot-(\d+)--&gt;/', '<!--merge-slot-$1-->', $xml)
            ?? throw DocumentTemplatesProblems::fromCode('template_security_violation');

        return ['xml' => $xml, 'slots' => $tokens];
    }

    private function marker(string $text): bool
    {
        return preg_match('/\A\{\{\s*(?:#(?:if|each) [a-zA-Z0-9_.]+|\/(?:if|each)|else)\s*\}\}\z/', $text) === 1;
    }

    private function xml(DOMElement $element): string
    {
        return $element->ownerDocument->saveXML($element) ?: throw DocumentTemplatesProblems::fromCode('template_security_violation');
    }
}
