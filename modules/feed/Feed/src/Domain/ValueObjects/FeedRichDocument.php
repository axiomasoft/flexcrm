<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Domain\ValueObjects;

/**
 * Local Feed rich-text document value object decoupled from Messenger.
 */
final readonly class FeedRichDocument
{
    public const int SCHEMA_VERSION = 1;

    private function __construct(public string $plainText) {}

    public static function fromPlainText(string $body): self
    {
        return new self($body);
    }

    /** @return array{schema_version: int, blocks: list<array{type: string, children: list<array{type: string, text: string}>}>} */
    public function toArray(): array
    {
        return [
            'schema_version' => self::SCHEMA_VERSION,
            'blocks' => [[
                'type' => 'paragraph',
                'children' => [[
                    'type' => 'text',
                    'text' => $this->plainText,
                ]],
            ]],
        ];
    }
}
