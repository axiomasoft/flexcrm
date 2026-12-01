<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Infrastructure\KnowKit;

use KnowKit\Bridge\Mcp\Server\AuthenticatedMcpContext;
use KnowKit\Bridge\Mcp\Server\McpBackend;
use KnowKit\Domain\DomainFailure;
use KnowKit\Domain\Layers\ResolutionTier;
use KnowKit\Domain\Outcome;

final class UnavailableMcpResources implements McpBackend
{
    public function listResources(AuthenticatedMcpContext $context): array
    {
        return [];
    }

    public function navigateOutline(AuthenticatedMcpContext $context, string $revisionId, int $maxDepth, int $limit): array
    {
        throw self::denied();
    }

    public function searchLayered(AuthenticatedMcpContext $context, string $query, ?string $stackId, int $topK): array
    {
        throw self::denied();
    }

    public function discloseEvidence(AuthenticatedMcpContext $context, string $selectionToken, ResolutionTier $tier, int $maxFragments): array
    {
        throw self::denied();
    }

    public function readUnits(AuthenticatedMcpContext $context, string $revisionId, array $unitIds): array
    {
        throw self::denied();
    }

    public function verifyGrounding(AuthenticatedMcpContext $context, string $selectionToken, string $responseText, array $citations): array
    {
        throw self::denied();
    }

    public function readOutlineResource(AuthenticatedMcpContext $context, string $kb, string $revision): array
    {
        throw self::denied();
    }

    public function readDigestResource(AuthenticatedMcpContext $context, string $kb, string $artifactId): array
    {
        throw self::denied();
    }

    public function readCitationResource(AuthenticatedMcpContext $context, string $kb, string $citationId): array
    {
        throw self::denied();
    }

    private static function denied(): DomainFailure
    {
        return new DomainFailure(Outcome::Denied, 'resource_unavailable');
    }
}
