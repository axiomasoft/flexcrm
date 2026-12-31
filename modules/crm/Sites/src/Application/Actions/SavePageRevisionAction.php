<?php
declare(strict_types=1);
namespace FlexCrm\Modules\Sites\Application\Actions;
use FlexCrm\Modules\Sites\Application\Dtos\SavePageRevisionInput;
use FlexCrm\Modules\Sites\Infrastructure\Repositories\SavePageRevisionRepository;
use FlexCMS\Sdk\Attributes\{ExposeRest, HttpMethod, IdempotencyPolicy, Operation, RequiresPermission};
use FlexCMS\Sdk\Operations\OperationContext;
final readonly class SavePageRevisionOutput { /** @param array<string,mixed> $revision */ public function __construct(public array $revision) {} }
#[Operation(id:'sites.pages.save_revision', mutation:true, idempotency:IdempotencyPolicy::REQUIRED_JCS_24H, transactional:true, summary:'Save a versioned site page revision.')]
#[ExposeRest(method:HttpMethod::POST,path:'/api/v1/sites/{site}/pages/{page}/revisions',successStatus:201)]
#[RequiresPermission(permissionKey:'sites.site.manage')]
final readonly class SavePageRevisionAction
{
 public function __construct(private SavePageRevisionRepository $revisions) {}
 public function execute(SavePageRevisionInput $input, OperationContext $ctx): SavePageRevisionOutput
 { $company=$ctx->activeScopeId?->value ?? throw new \RuntimeException('Active company required'); return new SavePageRevisionOutput($this->revisions->save($company,$ctx->actorId->value,$input,$ctx->operationId->value)); }
}
