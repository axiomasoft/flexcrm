<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Application\Dtos;

use FlexChassis\Kernel\Scope\ScopeContext;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Auth\Authenticatable;

final readonly class CollabPayloadOutput implements \JsonSerializable
{
    /**
     * @param array<array-key, mixed> $payload
     * @param array<string, string> $headers
     */
    public function __construct(
        public array $payload = [],
        public int $statusCode = 200,
        public array $headers = [],
    ) {}

    /** @return array<array-key, mixed> */
    public function jsonSerialize(): array
    {
        return $this->payload;
    }
}

final readonly class CollabExecutionScope
{
    public function __construct(
        public ScopeContext $scope,
        public Authorizable&Authenticatable $actor,
        public ?string $routeName = null,
    ) {}
}

final readonly class ListDocumentCommentsInput
{
    public function __construct(
        public string $id,
        public int $limit = 50,
        public ?string $cursor = null,
    ) {}
}

final readonly class AddDocumentCommentInput
{
    /**
     * @param array<string, mixed> $anchor
     */
    public function __construct(
        public string $id,
        public string $body,
        public array $anchor,
        public ?string $idempotencyKey = null,
    ) {}
}

final readonly class ArchiveDocumentCommentInput
{
    public function __construct(
        public string $id,
        public string $comment,
        public int $version,
        public bool $value,
    ) {}
}

final readonly class ResolveDocumentCommentInput
{
    public function __construct(
        public string $id,
        public string $comment,
        public int $version,
        public bool $value,
    ) {}
}

final readonly class QueueDocxExchangeInput
{
    public function __construct(
        public string $id,
        public ?string $idempotencyKey = null,
        public ?string $docxBytes = null,
    ) {}
}

final readonly class GetDocxJobInput
{
    public function __construct(
        public string $id,
        public string $job,
    ) {}
}

final readonly class ListRevisionPinsInput
{
    public function __construct(
        public string $id,
        public int $limit = 50,
        public ?string $cursor = null,
    ) {}
}

final readonly class PinDocumentRevisionInput
{
    public function __construct(
        public string $id,
        public string $revision,
    ) {}
}

final readonly class UnpinDocumentRevisionInput
{
    public function __construct(
        public string $id,
        public string $revision,
    ) {}
}

final readonly class ListDocumentSuggestionsInput
{
    public function __construct(
        public string $id,
        public int $limit = 50,
        public ?string $cursor = null,
    ) {}
}

final readonly class ProposeDocumentEditInput
{
    /**
     * @param array<string, mixed> $selector
     * @param array<string, mixed> $payload
     */
    public function __construct(
        public string $documentId,
        public string $id,
        public int $generation,
        public int $basePosition,
        public int $schemaVersion,
        public string $kind,
        public string $blockId,
        public ?string $groupId = null,
        public ?int $fromUtf16 = null,
        public ?int $toUtf16 = null,
        public ?string $before = null,
        public ?string $after = null,
        public array $selector = [],
        public array $payload = [],
    ) {}
}

final readonly class DecideDocumentSuggestionInput
{
    public function __construct(
        public string $id,
        public string $suggestion,
        public int $generation,
        public int $version,
        public string $commandId,
        public ?bool $accept = null,
    ) {}
}

final readonly class BumpPermissionVersionInput
{
    public function __construct(
        public string $scopeVector,
        public ?string $targetId = null,
    ) {}
}

final readonly class IssueCollaborationTokenInput
{
    public function __construct(
        public string $id,
    ) {}
}
