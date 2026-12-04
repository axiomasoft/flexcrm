<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Domain\Entities;

use FlexCrm\Modules\Sales\Domain\Enums\LeadMode;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;

/**
 * Sales pipeline entity (`sales.pipelines`) governing stage topology and `lead_mode`.
 */
final readonly class Pipeline
{
    public function __construct(
        public string $id,
        public string $companyId,
        public string $code,
        public string $title,
        public LeadMode $leadMode = LeadMode::Optional,
        public string $transitionMode = 'free',
        public bool $allowReopen = true,
    ) {
        if (trim($code) === '' || trim($title) === '') {
            throw SalesProblems::invalidInput('Pipeline code and title must not be empty.');
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    #[\NoDiscard]
    public static function fromRecord(array $row): self
    {
        return new self(
            id: (string) $row['id'],
            companyId: (string) $row['company_id'],
            code: (string) $row['code'],
            title: (string) ($row['title'] ?? $row['name'] ?? ''),
            leadMode: LeadMode::from((string) ($row['lead_mode'] ?? 'optional')),
            transitionMode: (string) ($row['transition_mode'] ?? 'free'),
            allowReopen: (bool) ($row['allow_reopen'] ?? true),
        );
    }

    /**
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function toRecord(): array
    {
        return [
            'id' => $this->id,
            'company_id' => $this->companyId,
            'code' => $this->code,
            'title' => $this->title,
            'lead_mode' => $this->leadMode->value,
            'transition_mode' => $this->transitionMode,
            'allow_reopen' => $this->allowReopen,
        ];
    }
}
