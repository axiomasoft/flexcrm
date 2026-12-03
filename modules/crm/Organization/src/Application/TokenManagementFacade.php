<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Application;

use FlexCrm\Modules\Organization\Application\Services\TokenManagementService;

final readonly class TokenManagementFacade
{
    public function __construct(private TokenManagementService $service) {}

    /**
     * @param  array<string, mixed>  $claims
     * @param  array{string, string, bool}|null  $cursor
     * @return list<array<string, mixed>>
     */
    public function list(array $claims, ?array $cursor, int $limit): array
    {
        return $this->service->list($claims, $cursor, $limit);
    }

    /** @param list<mixed> $abilities @param list<string> $permissions */
    public static function assertAbilities(array $abilities, array $permissions): void
    {
        TokenManagementService::assertAbilities($abilities, $permissions);
    }

    /** @param array<string, mixed> $claims @param array<string, mixed> $input @return array<string, mixed> */
    public function issue(array $claims, string $operationId, array $input): array
    {
        return $this->service->issue($claims, $operationId, $input);
    }

    /** @param array<string, mixed> $claims */
    public function revoke(array $claims, string $operationId, string $tokenId): void
    {
        $this->service->revoke($claims, $operationId, $tokenId);
    }
}
