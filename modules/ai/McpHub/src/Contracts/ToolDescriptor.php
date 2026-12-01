<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Contracts;

use stdClass;

final readonly class ToolDescriptor
{
    /** @param list<string> $capabilities */
    public function __construct(
        public string $name,
        public string $wireName,
        public string $description,
        public ToolRiskClass $risk,
        public ?string $feature,
        public array $capabilities,
        private string $schemaJson,
        public string $contractHash,
        public bool $requiresConfirmation = false,
        public ?int $confirmationTtlSeconds = null,
        public bool $requiresIdempotency = false,
    ) {}

    public function schemaJson(): string
    {
        return $this->schemaJson;
    }

    public function schema(): stdClass
    {
        return json_decode($this->schemaJson, flags: JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'name' => $this->wireName,
            'description' => $this->description,
            'inputSchema' => $this->schema(),
            'riskClass' => $this->risk->value,
            '_meta' => ['ru.axioma.flexcrm/contractHash' => $this->contractHash],
            'annotations' => ['readOnlyHint' => $this->risk === ToolRiskClass::Read],
        ];
    }
}
