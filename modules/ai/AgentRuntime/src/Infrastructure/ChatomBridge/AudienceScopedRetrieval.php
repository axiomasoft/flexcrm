<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Infrastructure\ChatomBridge;

use KnowKit\Application\Retrieval;
use KnowKit\Domain\{DomainFailure, Limit, Outcome, Query, Result, RetrievalOutcome, Scope, SourceVersionId};
use Throwable;

final readonly class AudienceScopedRetrieval implements Retrieval
{
    public function __construct(private Retrieval $retrieval, private AudienceVisibleFloor $floor) {}

    public function retrieve(Scope $scope, Query $query, Limit $limit): RetrievalOutcome
    {
        try {
            $requested = $query->sourceVersionIds === null ? null
                : array_fill_keys(array_map(static fn (SourceVersionId $id) => $id->value, $query->sourceVersionIds), true);
            $versions = array_values(array_filter($this->floor->sourceVersions($scope),
                static fn (SourceVersionId $id) => $requested === null || isset($requested[$id->value])));
        } catch (Throwable) {
            return new RetrievalOutcome(Result::failure(new DomainFailure(Outcome::Denied, 'conversation_audience_denied')));
        }
        if ($versions === []) {
            return new RetrievalOutcome(Result::empty());
        }

        return $this->retrieval->retrieve($scope, new Query($query->text(), $versions, $query->collectionIds), $limit);
    }
}
