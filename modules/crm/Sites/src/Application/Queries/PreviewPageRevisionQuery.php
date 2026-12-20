<?php
declare(strict_types=1);
namespace FlexCrm\Modules\Sites\Application\Queries;
use FlexCrm\Sdk\Attributes\{ExposeRest,HttpMethod,IdempotencyPolicy,Operation,RequiresPermission};
use FlexCrm\Sdk\Operations\OperationContext;
use Illuminate\Database\ConnectionInterface;
final readonly class PreviewPageRevisionInput { public function __construct(public string $siteId, public string $pageId, public string $width = 'wide') {} }
final readonly class PreviewPageRevisionOutput { /** @param array<string, mixed> $revision */ public function __construct(public array $revision, public string $width, public string $cache) {} }
#[Operation(id:'sites.pages.preview',idempotency:IdempotencyPolicy::NONE,summary:'Preview a private page revision.')]
#[ExposeRest(method:HttpMethod::GET,path:'/api/v1/sites/{site}/pages/{page}/preview',successStatus:200)]
#[RequiresPermission(permissionKey:'sites.site.read')]
final readonly class PreviewPageRevisionQuery
{ public function __construct(private ConnectionInterface $db) {} public function execute(PreviewPageRevisionInput $input, OperationContext $ctx): PreviewPageRevisionOutput { if(!in_array($input->width,['wide','narrow'],true)) throw new \InvalidArgumentException('Invalid preview width'); $company=$ctx->activeCompanyId?->value ?? throw new \RuntimeException('Active company required'); $row=$this->db->selectOne('SELECT v.id,v.title,v.blocks,v.schema_version AS "schemaVersion",v.revision_no AS "revisionNo" FROM sites.page_versions v JOIN sites.pages p ON p.company_id=v.company_id AND p.site_id=v.site_id AND p.id=v.page_id WHERE v.company_id=?::uuid AND v.site_id=?::uuid AND v.page_id=?::uuid AND v.revision_no=p.draft_no',[$company,$input->siteId,$input->pageId]); if($row===null) throw new \RuntimeException('Page revision not found'); return new PreviewPageRevisionOutput((array)$row,$input->width,'no-store'); } }
