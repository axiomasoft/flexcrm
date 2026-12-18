<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Application\Dtos;

use JsonSerializable;

final readonly class CreatedProjectOutput implements JsonSerializable
{
    public function __construct(
        public string $id,
        public string $operationId,
        public string $provisioningState,
        public int $version,
    ) {}

    public function jsonSerialize(): array
    {
        return [
            'id' => $this->id,
            'operation_id' => $this->operationId,
            'provisioning_state' => $this->provisioningState,
            'version' => $this->version,
        ];
    }
}
