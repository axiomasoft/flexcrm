<?php
declare(strict_types=1);
namespace FlexCrm\Modules\Sites\Application\Queries;
use FlexCrm\Sdk\Attributes\{ExposeRest,HttpMethod,IdempotencyPolicy,Operation,RequiresPermission};
use FlexCrm\Sdk\Operations\OperationContext;
use Illuminate\Database\ConnectionInterface;
final readonly class ListSitesInput { public function __construct(public ?string $q = null, public int $limit = 50) {} }
final readonly class ListSitesOutput { /** @param list<array<string,mixed>> $sites */ public function __construct(public array $sites) {} }
#[Operation(id:'sites.sites.list',idempotency:IdempotencyPolicy::NONE,summary:'List tenant sites.')]
#[ExposeRest(method:HttpMethod::GET,path:'/api/v1/sites',successStatus:200)]
#[RequiresPermission(permissionKey:'sites.site.read')]
final readonly class ListSitesQuery
{ public function __construct(private ConnectionInterface $db) {} public function execute(ListSitesInput $input, OperationContext $ctx): ListSitesOutput { $company=$ctx->activeCompanyId?->value ?? throw new \RuntimeException('Active company required'); $rows=$this->db->select('SELECT id,hostname,state,active_release_id AS "activeReleaseId",version,updated_at AS "updatedAt" FROM sites.sites WHERE company_id=?::uuid ORDER BY updated_at DESC,id DESC LIMIT ?',[$company,max(1,min(100,$input->limit))]); return new ListSitesOutput(array_map(static fn($r)=>(array)$r,$rows)); } }
