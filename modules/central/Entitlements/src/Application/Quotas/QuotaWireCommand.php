<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Application\Quotas;

final readonly class QuotaWireCommand
{
    /**
     * @param array<string, mixed> $payload
     * @param list<string>|null $capabilities
     */
    public function __construct(
        public string $operationName,
        public string $operationId,
        public ?string $idempotencyKey,
        public string $inputHash,
        public string $accountId,
        public string $actorId,
        public ?string $activeRoleSlug,
        public string $issuerCell,
        public array $payload,
        public ?array $capabilities = null,
    ) {}

    public function hasCapability(string $capability): bool
    {
        return $this->capabilities !== null && in_array($capability, $this->capabilities, true);
    }
}
