<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Domain\Review;

use FlexChassis\Kernel\Scope\ScopeContext;

interface ReviewGateway
{
    /** @return array{data: list<array<string, mixed>>, next_cursor: ?string} */
    public function pageComments(ScopeContext $scope, object $actor, string $nodeId, int $limit, ?string $cursor): array;

    /**
     * @param array<string, mixed> $anchorData
     * @return array{data: array<string, mixed>, etag: string}
     */
    public function addComment(ScopeContext $scope, object $actor, string $nodeId, string $idempotencyKey, string $body, array $anchorData): array;

    /** @return array<string, mixed> */
    public function setCommentArchived(ScopeContext $scope, object $actor, string $nodeId, string $commentId, int $version, bool $archived): array;

    /** @return array<string, mixed> */
    public function setCommentResolved(ScopeContext $scope, object $actor, string $nodeId, string $commentId, int $version, bool $resolved): array;

    /** @return array{data: list<array<string, mixed>>, next_cursor: ?string} */
    public function pageSuggestions(ScopeContext $scope, object $actor, string $nodeId, int $limit, ?string $cursor): array;

    /**
     * @param array<string, mixed> $data
     * @return array{data: array<string, mixed>, etag: string}
     */
    public function proposeSuggestion(ScopeContext $scope, object $actor, string $documentId, array $data): array;

    /** @return array{data: array<string, mixed>, status: int, etag: string} */
    public function decideSuggestion(
        ScopeContext $scope,
        object $actor,
        string $nodeId,
        string $suggestionId,
        int $generation,
        int $version,
        string $commandId,
        bool $accept,
    ): array;

    /** @return array{data: list<array<string, mixed>>, next_cursor: ?string} */
    public function pagePins(ScopeContext $scope, object $actor, string $nodeId, int $limit, ?string $cursor): array;

    /** @return array<string, mixed> */
    public function pinRevision(ScopeContext $scope, object $actor, string $nodeId, string $revisionId): array;

    public function unpinRevision(ScopeContext $scope, object $actor, string $nodeId, string $revisionId): void;
}
