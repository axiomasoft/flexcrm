<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Application\Dto;

final readonly class SearchEntityHitDto
{
    public function __construct(
        public string $type,
        public string $id,
        public string $title,
        public string $matched_via,
        public bool $redacted_badge,
    ) {}

    /**
     * @return array{type: string, id: string, title: string, matched_via: string, redacted_badge: bool}
     */
    #[\NoDiscard]
    public function toArray(): array
    {
        return [
            'type' => $this->type,
            'id' => $this->id,
            'title' => $this->title,
            'matched_via' => $this->matched_via,
            'redacted_badge' => $this->redacted_badge,
        ];
    }
}
