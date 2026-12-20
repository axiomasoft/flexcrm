<?php
declare(strict_types=1);
namespace FlexCrm\Modules\Sites\Application\Actions;
use FlexCrm\Sdk\Attributes\{ExposeRest,HttpMethod,IdempotencyPolicy,Operation,RequiresPermission};
use FlexCrm\Sdk\Operations\OperationContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
final readonly class CreateSiteInput { public function __construct(public string $hostname) {} }
final readonly class CreateSiteOutput { public function __construct(public string $id, public string $hostname, public string $state, public ?string $activeReleaseId, public int $version) {} }
#[Operation(id:'sites.sites.create',mutation:true,idempotency:IdempotencyPolicy::REQUIRED_JCS_24H,transactional:true,summary:'Create a tenant site.')]
#[ExposeRest(method:HttpMethod::POST,path:'/api/v1/sites',successStatus:201)]
#[RequiresPermission(permissionKey:'sites.site.manage')]
final readonly class CreateSiteAction
{
 public function __construct(private ConnectionInterface $db) {}
 public function execute(CreateSiteInput $input, OperationContext $ctx): CreateSiteOutput
 { $company=$ctx->activeCompanyId?->value ?? throw new \RuntimeException('Active company required'); $hostname=strtolower(trim($input->hostname)); if (preg_match('/^[a-z0-9][a-z0-9.-]{1,252}$/D',$hostname)!==1) throw new \InvalidArgumentException('Invalid hostname'); $id=(string)Str::uuid(); $this->db->insert('INSERT INTO sites.sites(company_id,id,hostname,owner_id) VALUES (?::uuid,?::uuid,?,?::uuid)',[$company,$id,$hostname,$ctx->actorUserId->value]); return new CreateSiteOutput($id,$hostname,'draft',null,1); }
}
