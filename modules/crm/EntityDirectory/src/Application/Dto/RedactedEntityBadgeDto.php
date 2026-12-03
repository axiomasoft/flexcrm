<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Application\Dto;

final readonly class RedactedEntityBadgeDto
{
    public function __construct(
        public string $title,
        public int $acl_version,
        public bool $redacted = true,
    ) {}

    /**
     * @return array{title: string, acl_version: int, redacted: bool}
     */
    #[\NoDiscard]
    public function toArray(): array
    {
        return [
            'title' => $this->title,
            'acl_version' => $this->acl_version,
            'redacted' => $this->redacted,
        ];
    }
}
