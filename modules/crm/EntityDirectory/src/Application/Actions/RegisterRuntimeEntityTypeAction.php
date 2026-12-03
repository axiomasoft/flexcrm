<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Application\Actions;

use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\EntityDirectory\Domain\Contracts\EntityTypeCatalogRepository;
use FlexCrm\Modules\EntityDirectory\Domain\Contracts\IdempotencyKeyStore;
use FlexCrm\Modules\EntityDirectory\Domain\Entities\RegisteredEntityType;
use FlexCrm\Modules\EntityDirectory\Domain\Services\EntityTypeRegistry;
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

/**
 * Registers `sp.<slug>` in the runtime tier of the EntityTypeRegistry: exactly one catalog INSERT, ZERO DDL.
 * Keys colliding with an AOT type or an existing runtime row are rejected with 409.
 */
#[Operation(
    id: 'entities.types.register_runtime',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'Register a runtime smart-process entity type sp.<slug> (catalog row, 0 DDL).',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/entities/types/runtime', successStatus: 201)]
#[ExposeWire(path: '/internal/v1/entities/types/register-runtime', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'entities_register_runtime_type',
    description: 'Register a new smart-process entity type sp.<slug> without any schema migration (requires confirmation).',
    idempotentHint: true,
)]
#[RequiresPermission('entities.type.manage')]
#[RequiresEntitlement(featureKey: 'smart_process.custom_create.enabled', appSlot: 'plan:base')]
final readonly class RegisterRuntimeEntityTypeAction
{
    private const int MAX_TITLE_LENGTH = 120;

    public function __construct(
        private EntityTypeRegistry $registry,
        private EntityTypeCatalogRepository $catalog,
        private IdempotencyKeyStore $idempotency,
        private JcsCanonicalizer $jcs = new JcsCanonicalizer(),
    ) {}

    #[\NoDiscard]
    public function execute(RegisterRuntimeEntityTypeInput $input, OperationContext $ctx): RegisterRuntimeEntityTypeOutput
    {
        $company = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'entities.active_company_required',
            detail: 'Registering an entity type requires an active company.',
        );
        foreach ([$input->titleSingular, $input->titlePlural] as $title) {
            $length = mb_strlen(trim($title), 'UTF-8');
            if ($length < 1 || $length > self::MAX_TITLE_LENGTH) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'entities.validation_failed',
                    detail: sprintf('Entity type titles must contain 1..%d characters.', self::MAX_TITLE_LENGTH),
                );
            }
        }

        $claimKey = $ctx->idempotencyKey;
        if ($claimKey !== null) {
            $hash = hash('sha256', $this->jcs->canonicalizeValue($input->canonicalRequest(), true));
            $claim = $this->idempotency->claim($ctx->accountId->value, $claimKey, $hash);
            if (! $claim['is_new']) {
                if ($claim['response_payload'] === null) {
                    throw new DomainProblem(
                        category: ProblemCategory::Conflict,
                        errorCode: 'entities.command_in_progress',
                        detail: 'A request with this idempotency key is still in progress.',
                        retryable: true,
                        retryAfterSeconds: 1,
                    );
                }

                return RegisterRuntimeEntityTypeOutput::fromReplay($claim['response_payload']);
            }
        }

        $key = $this->registry->assertRuntimeKeyAvailable($input->typeKey());
        $type = new RegisteredEntityType(
            typeKey: $key,
            sourceKind: RegisteredEntityType::SOURCE_RUNTIME_SP,
            capabilityPrefix: $key->value,
            companyId: $company,
            ownerCell: 'crm',
            ownerModule: 'smart_processes',
            displayName: trim($input->titleSingular),
            displayNamePlural: trim($input->titlePlural),
            requiredAppSlot: $input->tariffSlot,
            requiresAppSeat: $input->requiresAppSeat,
            isActive: true,
            schemaVersion: 1,
            discussionEnabled: $input->discussionEnabled,
            readOnlyOnMerge: true,
        );

        $inserted = $this->catalog->insert($type->toCatalogRecord($ctx->actorUserId->value));
        if (! $inserted['created']) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'entities.duplicate_entity_type',
                detail: sprintf('Entity type "%s" is already registered.', $key->value),
            );
        }
        $stored = RegisteredEntityType::fromCatalogRecord($inserted['record']);

        $output = new RegisterRuntimeEntityTypeOutput(
            typeKey: $stored->typeKey->value,
            sourceKind: $stored->sourceKind,
            capabilityPrefix: $stored->capabilityPrefix,
            schemaVersion: $stored->schemaVersion,
            ddlStatementsExecuted: 0,
        );
        if ($claimKey !== null) {
            $this->idempotency->complete($ctx->accountId->value, $claimKey, 201, $output->toArray());
        }

        return $output;
    }
}
