<?php

declare(strict_types=1);

namespace FlexCrm\Modules\KnowledgeRag\Application\Queries;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\KnowledgeRag\Domain\CatalogQuery;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class SearchCuratedCatalogsInput
{
    public function __construct(
        public string $query,
        public int $topK = 10,
        public ?string $catalogCode = null,
    ) {}
}

final readonly class SearchCuratedCatalogsOutput
{
    /**
     * @param list<array{
     *   catalog_code: string,
     *   reference: string,
     *   classification: string,
     *   max_disclosure_mode: string,
     *   snippet?: string
     * }> $hits
     */
    public function __construct(
        public array $hits,
    ) {}
}

#[Operation(
    id: 'knowledge.catalogs.search',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    summary: 'Search read-only mounted industry catalogs under personal AppSeat verification (ai.ai_catalog_mounts)',
)]
#[ExposeMcp(
    name: 'knowledge_search_catalogs',
    description: 'Search entitled, read-only curated industry catalogs subject to personal AppSeat verification.',
    readOnlyHint: true,
    destructiveHint: false,
    idempotentHint: true,
    openWorldHint: false,
    pinnedDiscovery: false,
)]
#[ExposeWire(
    path: '/internal/v1/knowledge/catalogs/search',
    allowedCallers: ['ai', 'crm'],
    mutation: false,
)]
#[RequiresEntitlement(featureKey: 'ai.rag.enabled', appSlot: 'plan:base')]
#[RequiresPermission('knowledge.catalog.view')]
final readonly class SearchCuratedCatalogsQuery
{
    private const string PHP86_SAFE_TRIM_MASK = " \n\r\t\v";

    /**
     * @param Closure(string, string, ?string): list<array<string, mixed>> $mountLoader
     *        Loads active `ai.ai_catalog_mounts` rows for `(accountId, companyId, catalogCode)`.
     * @param Closure(array<string, mixed>, string, int): list<array<string, mixed>> $readOnlyCatalogSearcher
     *        Executes read-only `REPEATABLE READ READ ONLY` search against a verified catalog mount.
     * @param list<string> $allowedVocabulary
     */
    public function __construct(
        private Closure $mountLoader,
        private Closure $readOnlyCatalogSearcher,
        private array $allowedVocabulary = [],
    ) {}

    #[\NoDiscard]
    public function execute(SearchCuratedCatalogsInput $input, OperationContext $ctx): SearchCuratedCatalogsOutput
    {
        $query = trim($input->query, self::PHP86_SAFE_TRIM_MASK);
        if ($query === '' || strlen($query) > 1024) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'knowledge.invalid_catalog_query',
                detail: 'Catalog search query must be between 1 and 1024 bytes.',
                httpStatusOverride: 422,
            );
        }

        if ($input->topK < 1 || $input->topK > 25) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'knowledge.invalid_top_k',
                detail: 'Catalog top_k must be within 1..25.',
                httpStatusOverride: 422,
            );
        }

        $companyId = $ctx->activeCompanyId?->value;
        if ($companyId === null) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'knowledge.company_scope_required',
                detail: 'Active company scope is required for curated catalog search (S11).',
                httpStatusOverride: 403,
            );
        }

        $mounts = ($this->mountLoader)($ctx->accountId->value, $companyId, $input->catalogCode);
        if ($mounts === []) {
            return new SearchCuratedCatalogsOutput([]);
        }

        $entitledMounts = [];
        foreach ($mounts as $mount) {
            if (($mount['state'] ?? 'active') !== 'active') {
                continue;
            }
            $requiredSeat = self::resolveRequiredAppSeat($mount);
            if ($requiredSeat === null || ! $ctx->hasLicensedAppSlot($requiredSeat)) {
                continue;
            }
            $entitledMounts[] = $mount;
        }

        if ($entitledMounts === []) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'access.app_seat_required',
                detail: 'Personal industry AppSeat is required to search mounted read-only curated catalogs (D2).',
                httpStatusOverride: 403,
            );
        }

        $projectedQuery = $this->allowedVocabulary !== []
            ? CatalogQuery::project($query, $this->allowedVocabulary)
            : $query;
        if ($projectedQuery === '') {
            return new SearchCuratedCatalogsOutput([]);
        }

        $hits = [];
        foreach ($entitledMounts as $mount) {
            $catalogCode = (string) ($mount['catalog_code'] ?? '');
            $disclosureMode = (string) ($mount['max_disclosure_mode'] ?? 'reference_only');
            $rows = ($this->readOnlyCatalogSearcher)($mount, $projectedQuery, $input->topK);

            foreach ($rows as $row) {
                $hit = [
                    'catalog_code' => $catalogCode,
                    'reference' => (string) ($row['chunk_id'] ?? $row['reference'] ?? ''),
                    'classification' => 'CURATED_CATALOG_RO',
                    'max_disclosure_mode' => $disclosureMode,
                ];
                if ($disclosureMode === 'snippet' && is_string($row['snippet'] ?? null)) {
                    $hit['snippet'] = $row['snippet'];
                }
                $hits[] = $hit;
                if (count($hits) >= $input->topK) {
                    break 2;
                }
            }
        }

        return new SearchCuratedCatalogsOutput($hits);
    }

    /**
     * Resolves required `app:<slug>` seat strictly from mount metadata (`required_app_seat` or `tariff_feature_key`).
     *
     * @param array<string, mixed> $mount
     */
    private static function resolveRequiredAppSeat(array $mount): ?string
    {
        $explicitSeat = $mount['required_app_seat'] ?? null;
        if (is_string($explicitSeat) && $explicitSeat !== '') {
            return $explicitSeat;
        }

        $featureKey = $mount['tariff_feature_key'] ?? null;
        if (is_string($featureKey) && preg_match('/\A(?:app|vert)\.([a-z0-9_]+)\./', $featureKey, $matches) === 1) {
            return 'app:'.$matches[1];
        }

        return null;
    }
}
