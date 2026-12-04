<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Domain\ValueObjects;

final readonly class ResolvedPlacement
{
    public function __construct(
        public string $placementCode,
        public string $appSlug,
        public string $slot,
        public string $renderMode,
        public string $i18nTitleKey,
        public int $priority = 100,
        public ?string $icon = null,
        public ?string $entryUrl = null,
        public ?string $sanitizedSduiJson = null,
    ) {}

    /**
     * @return array<string, int|string|null>
     */
    #[\NoDiscard]
    public function toArray(): array
    {
        return [
            'placement_code' => $this->placementCode,
            'app_slug' => $this->appSlug,
            'slot' => $this->slot,
            'render_mode' => $this->renderMode,
            'i18n_title_key' => $this->i18nTitleKey,
            'priority' => $this->priority,
            'icon' => $this->icon,
            'entry_url' => $this->entryUrl,
            'sanitized_sdui_json' => $this->sanitizedSduiJson,
        ];
    }

    /**
     * @param array<string, mixed> $row
     */
    #[\NoDiscard]
    public static function fromArray(array $row): self
    {
        return new self(
            placementCode: (string) ($row['placement_code'] ?? ''),
            appSlug: (string) ($row['app_slug'] ?? ''),
            slot: (string) ($row['slot'] ?? ''),
            renderMode: (string) ($row['render_mode'] ?? ''),
            i18nTitleKey: (string) ($row['i18n_title_key'] ?? ''),
            priority: (int) ($row['priority'] ?? 100),
            icon: isset($row['icon']) && is_string($row['icon']) ? $row['icon'] : null,
            entryUrl: isset($row['entry_url']) && is_string($row['entry_url']) ? $row['entry_url'] : null,
            sanitizedSduiJson: isset($row['sanitized_sdui_json']) && is_string($row['sanitized_sdui_json']) ? $row['sanitized_sdui_json'] : null,
        );
    }
}
