<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Application\Queries;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class SearchConstructionNormativesInput
{
    public function __construct(
        public string $query,
        public string $baseCode = 'FER',
        public int $limit = 20,
    ) {}
}

final readonly class NormativeMatchItem
{
    public function __construct(
        public string $normativeCode,
        public string $title,
        public string $unitCode,
        public string $baseCode,
    ) {}
}

final readonly class SearchConstructionNormativesOutput
{
    /**
     * @param list<NormativeMatchItem> $items
     */
    public function __construct(
        public array $items,
        public int $totalCount,
    ) {}
}

#[Operation(
    id: 'construction.normatives.search',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    defaultTimeoutMs: 4000,
    summary: 'Search curated FER/TER/GESN construction normatives in KnowledgeRag catalogs.',
)]
#[ExposeMcp(
    name: 'construction_search_normatives',
    description: 'Search read-only curated FER, TER, or GESN normative pricing catalog entries.',
    readOnlyHint: true,
)]
#[RequiresEntitlement(appSlot: 'app:construction', requiresUserSeat: true)]
#[RequiresPermission('construction.estimates.view')]
final readonly class SearchConstructionNormativesQuery
{
    /**
     * @param ?Closure(string, string, string, int): list<array{code: string, title: string, unit: string, base: string}> $normativeSearcher
     */
    public function __construct(
        private ?Closure $normativeSearcher = null,
    ) {}

    #[\NoDiscard]
    public function execute(SearchConstructionNormativesInput $in, OperationContext $ctx): SearchConstructionNormativesOutput
    {
        if (! $ctx->hasLicensedAppSlot('app:construction')) {
            throw new DomainProblem(
                category: ProblemCategory::EntitlementRequired,
                errorCode: 'entitlements.app_seat_required',
                detail: 'Searching construction normatives requires an active app:construction seat.',
                httpStatusOverride: 403,
            );
        }

        if ($this->normativeSearcher === null) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'construction.normative_search_unbound',
                detail: 'Normative catalog search port is not bound.',
            );
        }

        $limit = max(1, min(50, $in->limit));
        $rows = ($this->normativeSearcher)($ctx->accountId->value, trim($in->query), $in->baseCode, $limit);
        $items = [];
        foreach ($rows as $row) {
            $items[] = new NormativeMatchItem(
                normativeCode: $row['code'],
                title: $row['title'],
                unitCode: $row['unit'],
                baseCode: $row['base'],
            );
        }

        return new SearchConstructionNormativesOutput(
            items: $items,
            totalCount: count($items),
        );
    }
}
