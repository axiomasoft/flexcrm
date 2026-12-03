<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Dtos;

use FlexChassis\Kernel\Scope\ScopeContext;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Auth\Authenticatable;

final readonly class DocumentVaultPayloadOutput implements \JsonSerializable
{
    /**
     * @param array<array-key, mixed> $payload
     */
    public function __construct(
        public array $payload = [],
    ) {}

    /** @return array<array-key, mixed> */
    public function jsonSerialize(): array
    {
        return $this->payload;
    }
}

final readonly class FilesExecutionScope
{
    public function __construct(
        public ScopeContext $scope,
        public Authorizable&Authenticatable $actor,
        public ?int $uploadLength = null,
    ) {}
}

final readonly class IssueDownloadGrantInput
{
    public function __construct(
        public string $node,
        public int|string $ttl = 60,
    ) {}
}

final readonly class CreateTusUploadInput
{
    public function __construct(
        public string $driveId,
        public ?int $uploadLength = null,
        public ?string $parentId = null,
        public ?string $nodeId = null,
        public ?string $name = null,
        public ?string $mimeType = null,
        public ?string $sha256 = null,
    ) {}
}

final readonly class CompleteVaultUploadInput
{
    public function __construct(
        public string $uploadId,
        public ?string $idempotencyKey = null,
    ) {}
}
