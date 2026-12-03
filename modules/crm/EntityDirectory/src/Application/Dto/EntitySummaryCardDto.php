<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Application\Dto;

final readonly class EntitySummaryCardDto
{
    public function __construct(
        public string $title,
        public ?string $subtitle,
        public ?string $status_badge,
        public string $updated_at,
        public int $acl_version,
        public bool $redacted = false,
    ) {}

    /**
     * @return array{title: string, subtitle: ?string, status_badge: ?string, updated_at: string, acl_version: int, redacted: bool}
     */
    #[\NoDiscard]
    public function toArray(): array
    {
        return [
            'title' => $this->title,
            'subtitle' => $this->subtitle,
            'status_badge' => $this->status_badge,
            'updated_at' => $this->updated_at,
            'acl_version' => $this->acl_version,
            'redacted' => $this->redacted,
        ];
    }
}
