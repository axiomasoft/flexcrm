<?php

declare(strict_types=1);

namespace FlexCrm\Sdk\Entity;

/**
 * Declarative entity discussion (Messenger channel) profile (`CF-15`, `ADR-N28`).
 */
final readonly class DiscussionProfile
{
    public function __construct(
        public bool $enabled,
        public bool $autoCreateChannel = false,
        public bool $supportsInternalWhisper = true,
        public bool $readOnlyOnMerge = true,
    ) {}
}
