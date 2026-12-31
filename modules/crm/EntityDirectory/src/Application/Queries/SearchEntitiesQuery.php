<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Application\Queries;

use Closure;
use FlexCMS\Kernel\Problem\DomainProblem;
use FlexCMS\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\EntityDirectory\Application\Dto\SearchEntityHitDto;
use FlexCrm\Modules\EntityDirectory\Application\Services\EntityAuthorityService;
use FlexCrm\Modules\EntityDirectory\Domain\Contracts\SearchReadProjector;
use FlexCrm\Modules\EntityDirectory\Domain\Entities\SearchDocumentEntry;
use FlexCrm\Modules\EntityDirectory\Domain\Services\EntityTypeRegistry;
use FlexCMS\Sdk\Attributes\ExposeRest;
use FlexCMS\Sdk\Attributes\ExposeWire;
use FlexCMS\Sdk\Attributes\HitlPolicy;
use FlexCMS\Sdk\Attributes\HttpMethod;
use FlexCMS\Sdk\Attributes\IdempotencyPolicy;
use FlexCMS\Sdk\Attributes\Operation;
use FlexCMS\Sdk\Attributes\RequiresEntitlement;
use FlexCMS\Sdk\Attributes\RequiresPermission;
use FlexCMS\Sdk\Entity\EntityAccessRequestItem;
use FlexCMS\Sdk\Entity\EntityTypeKey;
use FlexCMS\Sdk\Operations\OperationContext;

/**
 * Global entity search: BitmapOr candidates from `entities.search_documents`, then EntityAuthority filtering so a
 * hidden record never surfaces (not even as a count).
 */
#[Operation(
    id: 'entities.records.search',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    defaultTimeoutMs: 3000,
    summary: 'Search entities via tsv_public/tsv_restricted BitmapOr + trigram 0.35 with EntityAuthority filtering.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/entities/search')]
#[ExposeWire(path: '/internal/v1/entities/search/query', allowedCallers: ['crm', 'ai'], mutation: false)]
#[RequiresPermission('entities.record.view')]
#[RequiresEntitlement(featureKey: 'ai.mcp.enabled', appSlot: 'plan:base')]
final readonly class SearchEntitiesQuery
{
    private const int MIN_QUERY_LENGTH = 2;

    private const int MAX_QUERY_LENGTH = 256;

    /** Candidate over-fetch factor compensating authority filtering. */
    private const int CANDIDATE_FACTOR = 3;

    /**
     * @param (Closure(Closure(): list<SearchEntityHitDto>): list<SearchEntityHitDto>)|null $withinReadTx
     */
    public function __construct(
        private SearchReadProjector $projector,
        private EntityAuthorityService $authority,
        private EntityTypeRegistry $types,
        private ?Closure $withinReadTx = null,
    ) {}

    #[\NoDiscard]
    public function execute(SearchEntitiesInput $input, OperationContext $ctx): SearchEntitiesOutput
    {
        $text = trim($input->query);
        $length = mb_strlen($text, 'UTF-8');
        if ($length < self::MIN_QUERY_LENGTH || $length > self::MAX_QUERY_LENGTH) {
            throw self::invalid(sprintf('Search query must contain %d..%d characters.', self::MIN_QUERY_LENGTH, self::MAX_QUERY_LENGTH));
        }
        if ($input->limit < 1 || $input->limit > SearchReadProjector::MAX_LIMIT) {
            throw self::invalid(sprintf('limit must be within 1..%d.', SearchReadProjector::MAX_LIMIT));
        }
        foreach ($input->entityTypes as $type) {
            if (! is_string($type) || preg_match(EntityTypeKey::PATTERN, $type) !== 1) {
                throw self::invalid('entity_types entries must be <domain>.<entity> keys.');
            }
        }
        if ($ctx->activeRoleId === null || $ctx->activeScopeId === null) {
            return new SearchEntitiesOutput([]);
        }

        $companies = $ctx->visibleScopeIds;
        $records = $this->projector->search([
            'text' => $text,
            'company_ids' => $companies,
            'actor_id' => $ctx->actorId->value,
            'active_role_id' => $ctx->activeRoleId->value,
            'entity_types' => array_values(array_unique($input->entityTypes)),
            'limit' => min(SearchReadProjector::MAX_LIMIT, $input->limit * self::CANDIDATE_FACTOR),
            'min_lsn' => $input->minLsn,
        ]);

        $filterHits = function () use ($records, $input, $ctx): array {
            $entries = [];
            foreach ($records as $record) {
                $entries[] = SearchDocumentEntry::fromRecord($record);
            }
            $visibleTypes = $this->types->findVisible(
                array_map(static fn (SearchDocumentEntry $entry): string => $entry->ref->type->value, $entries),
                $ctx->activeScopeId->value,
            );
            $candidates = [];
            foreach ($entries as $entry) {
                if (isset($visibleTypes[$entry->ref->type->value])) {
                    $candidates[$entry->urn()] ??= $entry;
                }
            }
            if ($candidates === []) {
                return [];
            }

            $hits = [];
            foreach (array_chunk(array_values($candidates), EntityAuthorityService::MAX_BATCH_ITEMS) as $chunk) {
                $items = array_map(
                    static fn (SearchDocumentEntry $entry): EntityAccessRequestItem => new EntityAccessRequestItem($entry->ref->type, $entry->ref->id),
                    $chunk,
                );
                foreach ($this->authority->resolveAccess($items, $ctx) as $index => $decision) {
                    if (! $decision->visible) {
                        continue;
                    }
                    $entry = $chunk[$index];
                    $hits[] = new SearchEntityHitDto(
                        type: $entry->ref->type->value,
                        id: $entry->ref->id->value,
                        title: $entry->title,
                        matched_via: $entry->matchedVia,
                        redacted_badge: false,
                    );
                    if (count($hits) >= $input->limit) {
                        break 2;
                    }
                }
            }

            return $hits;
        };

        /** @var list<SearchEntityHitDto> $hits */
        $hits = $this->withinReadTx !== null ? ($this->withinReadTx)($filterHits) : $filterHits();

        return new SearchEntitiesOutput($hits);
    }

    private static function invalid(string $detail): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Validation,
            errorCode: 'entities.validation_failed',
            detail: $detail,
        );
    }
}
