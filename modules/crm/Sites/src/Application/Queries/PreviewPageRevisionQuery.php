<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sites\Application\Queries;

use FlexCMS\Kernel\Problem\DomainProblem;
use FlexCMS\Kernel\Problem\ProblemCategory;
use FlexCMS\Sdk\Attributes\ExposeRest;
use FlexCMS\Sdk\Attributes\HttpMethod;
use FlexCMS\Sdk\Attributes\IdempotencyPolicy;
use FlexCMS\Sdk\Attributes\Operation;
use FlexCMS\Sdk\Attributes\RequiresPermission;
use FlexCMS\Sdk\Operations\OperationContext;
use Illuminate\Database\ConnectionInterface;

final readonly class PreviewPageRevisionInput
{
    public function __construct(
        public string $siteId,
        public string $pageId,
        public string $width = 'wide',
    ) {}
}

final readonly class PreviewPageRevisionOutput
{
    /** @param array<string, mixed> $revision */
    public function __construct(
        public array $revision,
        public string $width,
        public string $cache,
    ) {}
}

/**
 * Private draft preview query.
 *
 * HTTP presenters MUST emit `Cache-Control: no-store` and `Referrer-Policy: no-referrer`.
 */
#[Operation(id: 'sites.pages.preview', idempotency: IdempotencyPolicy::NONE, summary: 'Preview a private page revision.')]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/sites/{site}/pages/{page}/preview', successStatus: 200)]
#[RequiresPermission(permissionKey: 'sites.site.preview')]
final readonly class PreviewPageRevisionQuery
{
    public function __construct(private ConnectionInterface $db) {}

    public function execute(PreviewPageRevisionInput $input, OperationContext $ctx): PreviewPageRevisionOutput
    {
        if (!in_array($input->width, ['wide', 'narrow'], true)) {
            throw new DomainProblem(ProblemCategory::Validation, 'sites.preview_width_invalid', 'Invalid preview width.');
        }

        $company = $ctx->activeScopeId?->value ?? throw new DomainProblem(
            ProblemCategory::Authorization,
            'sites.authorization_denied',
            'Active company required.',
        );

        $row = $this->db->selectOne(
            'SELECT v.id, v.title, v.blocks, v.schema_version AS "schemaVersion", v.revision_no AS "revisionNo"'
            .' FROM sites.page_versions v'
            .' JOIN sites.pages p ON p.company_id = v.company_id AND p.site_id = v.site_id AND p.id = v.page_id'
            .' WHERE v.company_id = ?::uuid AND v.site_id = ?::uuid AND v.page_id = ?::uuid AND v.revision_no = p.draft_no',
            [$company, $input->siteId, $input->pageId],
        );
        if ($row === null) {
            throw new DomainProblem(ProblemCategory::NotFound, 'sites.revision_not_found', 'Page revision not found.');
        }

        $revision = (array) $row;
        if (isset($revision['blocks']) && is_string($revision['blocks'])) {
            $revision['blocks'] = json_decode($revision['blocks'], true, 16, JSON_THROW_ON_ERROR);
        }

        return new PreviewPageRevisionOutput($revision, $input->width, 'no-store');
    }
}
