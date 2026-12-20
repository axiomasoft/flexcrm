<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Application\Actions;

use DateTimeImmutable;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\FieldViolation;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\SavedViews\Application\Services\StrictJsonAstDecoder;
use FlexCrm\Modules\SavedViews\Domain\Contracts\EntityFieldCatalog;
use FlexCrm\Modules\SavedViews\Domain\Contracts\FieldPolicyResolver;
use FlexCrm\Modules\SavedViews\Domain\Contracts\FilterQuerySpec;
use FlexCrm\Modules\SavedViews\Domain\Contracts\SavedViewRepository;
use FlexCrm\Modules\SavedViews\Domain\Entities\SavedView;
use FlexCrm\Modules\SavedViews\Domain\Services\ViewAstFlsSanitizer;
use FlexCrm\Modules\SavedViews\Domain\ValueObjects\FlsQuerySanitizeMode;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Entity\EntityTypeKey;
use FlexCrm\Sdk\Operations\OperationContext;
use InvalidArgumentException;

#[Operation(
    id: 'views.saved_views.create',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    summary: 'Create a saved view with FilterQuerySpec AST validation and FLS anti-oracle enforcement.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/views/saved-views', successStatus: 201)]
#[ExposeWire(path: '/internal/v1/views/saved-views/create', allowedCallers: ['crm', 'ai'])]
#[ExposeMcp(
    name: 'views_create_saved_view',
    description: 'Create a private or shared saved view (board, list, gantt, calendar, scrum_backlog) with FLS AST verification.',
    idempotentHint: true,
)]
#[RequiresPermission('views.view.create')]
#[RequiresEntitlement(featureKey: 'ai.mcp_write.enabled', appSlot: 'plan:base')]
final readonly class CreateSavedViewAction
{
    public function __construct(
        private SavedViewRepository $views,
        private FieldPolicyResolver $fieldPolicies,
        private ViewAstFlsSanitizer $sanitizer,
        private ?EntityFieldCatalog $fieldCatalog = null,
    ) {}

    #[\NoDiscard]
    public function prepareEntity(CreateSavedViewInput $input, OperationContext $ctx): SavedView
    {
        $companyId = $ctx->activeCompanyId?->value;
        if ($companyId === null) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'views.company_context_required',
                detail: 'Creating a saved view requires an active company context.',
            );
        }

        $trimmedTitle = trim($input->title);
        $titleLen = function_exists('mb_strlen') ? mb_strlen($trimmedTitle) : strlen($trimmedTitle);
        if ($trimmedTitle === '' || $titleLen > 200) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'views.invalid_title',
                detail: 'Saved view title must be 1..200 characters.',
                violations: [new FieldViolation('/title', 'invalid_title', 'Title must be 1..200 characters.')],
            );
        }

        try {
            $entityType = EntityTypeKey::fromString($input->entityType);
        } catch (InvalidArgumentException $e) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'views.invalid_entity_type',
                detail: sprintf('Invalid entityType "%s".', $input->entityType),
                violations: [new FieldViolation('/entityType', 'invalid_entity_type', 'Must be <domain>.<entity>.')],
                previous: $e,
            );
        }

        if ($this->fieldCatalog !== null && $this->fieldCatalog->tableFor($entityType) === null) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'views.unregistered_entity_type',
                detail: sprintf('Entity type "%s" is not registered for SavedViews.', $entityType->value),
                violations: [new FieldViolation('/entityType', 'unregistered_entity_type', 'Unsupported entityType.')],
            );
        }

        $filterAst = StrictJsonAstDecoder::decodeObject($input->filterAstJson, '/filterAstJson');
        $sortSpec = StrictJsonAstDecoder::decodeList($input->sortSpecJson, '/sortSpecJson');

        $spec = FilterQuerySpec::fromArrays(
            filterAst: $filterAst,
            sortSpec: $sortSpec,
            displayFields: $input->displayFields,
            creatorTimezone: $input->creatorTimezone,
        );

        $referenced = $this->sanitizer->collectReferencedFields($spec);
        $modes = $this->fieldPolicies->resolveModes($entityType, $referenced, $ctx);
        $sanitized = $this->sanitizer->sanitize($spec, $modes, FlsQuerySanitizeMode::DirectReject403);

        if ($sanitized->strippedHiddenFields !== []) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'views.fls_hidden_field_forbidden',
                detail: 'One or more requested display fields are forbidden by field-level security policy.',
            );
        }

        if ($this->fieldCatalog !== null) {
            foreach ($referenced as $fieldKey) {
                if ($this->fieldCatalog->field($entityType, $fieldKey) === null) {
                    throw new DomainProblem(
                        category: ProblemCategory::Validation,
                        errorCode: 'views.unregistered_field',
                        detail: sprintf('Field "%s" is not registered for entity "%s".', $fieldKey, $entityType->value),
                        violations: [new FieldViolation('/displayFields', 'unregistered_field', 'Unknown entity field.')],
                    );
                }
            }
        }

        $now = new DateTimeImmutable('now');

        return new SavedView(
            id: UuidV7::generate(),
            companyId: $companyId,
            entityType: $entityType,
            ownerUserId: $ctx->actorUserId->value,
            title: $trimmedTitle,
            viewType: $input->viewType,
            visibility: $input->visibility,
            creatorTimezone: $sanitized->spec->creatorTimezone,
            filterAst: $sanitized->spec->filter->toArray(),
            sortSpec: array_map(static fn ($s): array => $s->toArray(), $sanitized->spec->sortSpec),
            displayFields: $sanitized->spec->displayFields,
            version: 1,
            createdAt: $now,
            updatedAt: $now,
        );
    }

    #[\NoDiscard]
    public function execute(CreateSavedViewInput $input, OperationContext $ctx): CreateSavedViewOutput
    {
        $entity = $this->prepareEntity($input, $ctx);
        $savedRecord = $this->views->insert($entity->toRecord());

        return CreateSavedViewOutput::fromEntity(SavedView::fromRecord($savedRecord));
    }
}
