<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sites\Application\Queries;

use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;
use Illuminate\Database\ConnectionInterface;

final readonly class ListSitePagesInput
{
    public function __construct(
        public string $siteId,
        public ?string $q = null,
        public int $limit = 50,
    ) {}
}

final readonly class ListSitePagesOutput
{
    /** @param list<array<string, mixed>> $pages */
    public function __construct(public array $pages) {}
}

#[Operation(id: 'sites.pages.list', idempotency: IdempotencyPolicy::NONE, summary: 'List site pages.')]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/sites/{site}/pages', successStatus: 200)]
#[RequiresPermission(permissionKey: 'sites.site.read')]
final readonly class ListSitePagesQuery
{
    public function __construct(private ConnectionInterface $db) {}

    public function execute(ListSitePagesInput $input, OperationContext $ctx): ListSitePagesOutput
    {
        $company = $ctx->activeCompanyId?->value ?? throw new \RuntimeException('Active company required');
        $rows = $this->db->select(
            'SELECT id, site_id AS "siteId", editor_id AS "editorId", draft_no AS "draftNo", version, updated_at AS "updatedAt"'
            .' FROM sites.pages'
            .' WHERE company_id = ?::uuid AND site_id = ?::uuid AND archived_at IS NULL'
            .' ORDER BY updated_at DESC, id DESC LIMIT ?',
            [$company, $input->siteId, max(1, min(100, $input->limit))],
        );

        return new ListSitePagesOutput(array_map(static fn ($r): array => (array) $r, $rows));
    }
}
