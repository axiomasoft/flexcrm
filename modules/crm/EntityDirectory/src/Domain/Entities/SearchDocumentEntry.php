<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Domain\Entities;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Sdk\Entity\EntityRef;
use InvalidArgumentException;

/**
 * One search CANDIDATE produced by the BitmapOr search projection; never returned before EntityAuthority filtering.
 */
final readonly class SearchDocumentEntry
{
    public const array MATCH_SOURCES = ['tsv_public', 'tsv_restricted', 'trgm'];

    public function __construct(
        public EntityRef $ref,
        public string $companyId,
        public string $title,
        public float $score,
        public string $matchedVia,
    ) {
        if (! in_array($matchedVia, self::MATCH_SOURCES, true)) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'entities.invalid_search_match',
                detail: sprintf('Unknown search match source "%s".', $matchedVia),
            );
        }
    }

    /**
     * @param array{
     *     entity_type: string,
     *     entity_id: string,
     *     company_id: string,
     *     title: string,
     *     score: float,
     *     matched_via: string
     * } $record
     */
    #[\NoDiscard]
    public static function fromRecord(array $record): self
    {
        try {
            $ref = EntityRef::of($record['entity_type'], $record['entity_id']);
        } catch (InvalidArgumentException $error) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'entities.corrupt_search_document',
                detail: $error->getMessage(),
            );
        }

        return new self($ref, $record['company_id'], $record['title'], $record['score'], $record['matched_via']);
    }

    #[\NoDiscard]
    public function urn(): string
    {
        return $this->ref->toUrn();
    }
}
