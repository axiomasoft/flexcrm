<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Actions;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Sales\Domain\Contracts\EntityRelationGateway;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class LinkSalesEntitiesInput
{
    public function __construct(
        public string $sourceType,
        public string $sourceId,
        public string $targetType,
        public string $targetId,
        public string $relationKind = 'related',
        public string $metadataJson = '{}',
    ) {}
}

final readonly class LinkSalesEntitiesOutput
{
    public function __construct(
        public string $sourceType,
        public string $sourceId,
        public string $targetType,
        public string $targetId,
        public string $relationKind,
        public string $dispatchedVia,
        public bool $changed,
    ) {}
}

#[Operation(
    id: 'sales.entities.link',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'Link two Sales/CRM entities in entities.entity_relations via Wire/Outbox gateway.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/sales/entities/link')]
#[ExposeWire(path: '/internal/v1/sales/entities/link', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'sales_link_entities',
    description: 'Link two Sales entities via EntityDirectory relation graph.',
    idempotentHint: true,
)]
#[RequiresPermission(permissionKey: 'sales.entity.edit')]
#[RequiresEntitlement(featureKey: 'sales.core.enabled', appSlot: 'plan:base')]
final readonly class LinkSalesEntitiesAction
{
    public function __construct(
        private EntityRelationGateway $relations,
    ) {}

    #[\NoDiscard]
    public function execute(LinkSalesEntitiesInput $input, OperationContext $ctx): LinkSalesEntitiesOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'sales.active_company_required',
            detail: 'Linking entities requires an active company scope.',
        );

        if (trim($input->relationKind) === '' || preg_match('/^[a-z][a-z0-9_]{1,63}$/D', $input->relationKind) !== 1) {
            throw SalesProblems::invalidInput('relationKind must be lowercase snake_case.');
        }

        $decoded = json_decode($input->metadataJson, true);
        if (! is_array($decoded)) {
            throw SalesProblems::invalidInput('metadataJson must decode to a JSON object.');
        }

        /** @var array<string, string|int|bool|null> $cleanMeta */
        $cleanMeta = [];
        foreach ($decoded as $k => $v) {
            if (is_string($k) && (is_string($v) || is_int($v) || is_bool($v) || $v === null)) {
                $cleanMeta[$k] = $v;
            }
        }

        $res = $this->relations->linkRelation(
            companyId: $companyId,
            sourceType: $input->sourceType,
            sourceId: $input->sourceId,
            targetType: $input->targetType,
            targetId: $input->targetId,
            relationKind: $input->relationKind,
            metadata: $cleanMeta,
            ctx: $ctx,
        );

        return new LinkSalesEntitiesOutput(
            sourceType: $input->sourceType,
            sourceId: $input->sourceId,
            targetType: $input->targetType,
            targetId: $input->targetId,
            relationKind: $res['relation_kind'],
            dispatchedVia: $res['dispatched_via'],
            changed: $res['changed'],
        );
    }
}
