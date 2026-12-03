<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Application\Actions;

/**
 * Registers a runtime smart-process entity type `sp.<slug>` as a catalog ROW (0 DDL, ADR-N11).
 */
final readonly class RegisterRuntimeEntityTypeInput
{
    public function __construct(
        public string $slug,
        public string $titleSingular,
        public string $titlePlural,
        public ?string $tariffSlot = null,
        public bool $requiresAppSeat = false,
        public bool $discussionEnabled = true,
    ) {}

    #[\NoDiscard]
    public function typeKey(): string
    {
        return 'sp.'.$this->slug;
    }

    /**
     * @return array{operation: string, slug: string, title_singular: string, title_plural: string, tariff_slot: ?string, requires_app_seat: bool, discussion_enabled: bool}
     */
    #[\NoDiscard]
    public function canonicalRequest(): array
    {
        return [
            'operation' => 'entities.types.register_runtime',
            'slug' => $this->slug,
            'title_singular' => $this->titleSingular,
            'title_plural' => $this->titlePlural,
            'tariff_slot' => $this->tariffSlot,
            'requires_app_seat' => $this->requiresAppSeat,
            'discussion_enabled' => $this->discussionEnabled,
        ];
    }
}
