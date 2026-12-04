<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Domain\Entities;

use FlexCrm\Modules\Sales\Domain\Enums\DealClosingStatus;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;

/**
 * Pipeline stage entity (`sales.stages`).
 */
final readonly class Stage
{
    /**
     * @param array<string, mixed> $gateConfig
     */
    public function __construct(
        public string $id,
        public string $companyId,
        public string $pipelineId,
        public string $code,
        public string $title,
        public DealClosingStatus $semantics,
        public int $sortOrder = 100,
        public int $winProbability = 0,
        public string $defaultForecastCategory = 'pipeline',
        public array $gateConfig = [],
    ) {
        if (trim($code) === '' || trim($title) === '') {
            throw SalesProblems::invalidInput('Stage code and title must not be empty.');
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    #[\NoDiscard]
    public static function fromRecord(array $row): self
    {
        $gate = $row['gate_config'] ?? [];
        if (is_string($gate)) {
            $decoded = json_decode($gate, true);
            $gate = is_array($decoded) ? $decoded : [];
        }

        return new self(
            id: (string) $row['id'],
            companyId: (string) $row['company_id'],
            pipelineId: (string) $row['pipeline_id'],
            code: (string) $row['code'],
            title: (string) ($row['title'] ?? $row['name'] ?? ''),
            semantics: DealClosingStatus::from((string) ($row['semantics'] ?? 'open')),
            sortOrder: (int) ($row['sort_order'] ?? 100),
            winProbability: (int) ($row['win_probability'] ?? 0),
            defaultForecastCategory: (string) ($row['default_forecast_category'] ?? 'pipeline'),
            gateConfig: is_array($gate) ? $gate : [],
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
            'pipeline_id' => $this->pipelineId,
            'code' => $this->code,
            'title' => $this->title,
            'semantics' => $this->semantics->value,
            'sort_order' => $this->sortOrder,
            'win_probability' => $this->winProbability,
            'default_forecast_category' => $this->defaultForecastCategory,
            'gate_config' => $this->gateConfig,
        ];
    }
}
