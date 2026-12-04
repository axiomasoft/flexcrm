<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Actions;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Sales\Domain\Contracts\MarketingConsentStore;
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

final readonly class RecordMarketingConsentInput
{
    public function __construct(
        public string $contactId,
        public string $channel,
        public string $status,
        public string $legalBasis,
    ) {}
}

final readonly class RecordMarketingConsentOutput
{
    public function __construct(
        public string $consentId,
        public string $contactId,
        public string $channel,
        public string $status,
        public string $legalBasis,
        public string $recordedAt,
    ) {}
}

#[Operation(
    id: 'sales.marketing.record_consent',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'Record or revoke contact marketing consent under HITL ConfirmationGate.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/sales/marketing-consents', successStatus: 201)]
#[ExposeWire(path: '/internal/v1/sales/marketing/record-consent', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'sales_record_marketing_consent',
    description: 'Grant or revoke contact marketing consent (152-FZ, requires HITL ConfirmationGate).',
)]
#[RequiresPermission(permissionKey: 'sales.consent.manage')]
#[RequiresEntitlement(featureKey: 'sales.marketing.enabled', appSlot: 'plan:base')]
final readonly class RecordMarketingConsentAction
{
    public function __construct(
        private MarketingConsentStore $consents,
    ) {}

    #[\NoDiscard]
    public function execute(RecordMarketingConsentInput $input, OperationContext $ctx): RecordMarketingConsentOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'sales.active_company_required',
            detail: 'Recording marketing consent requires an active company scope.',
        );

        if (! in_array($input->channel, ['email', 'sms', 'messenger', 'voice'], true)) {
            throw SalesProblems::invalidInput('channel must be email, sms, messenger, or voice.');
        }

        if (! in_array($input->status, ['granted', 'revoked'], true)) {
            throw SalesProblems::invalidInput('status must be granted or revoked.');
        }

        if (trim($input->legalBasis) === '') {
            throw SalesProblems::invalidInput('legalBasis must not be empty.');
        }

        $row = $this->consents->recordConsent(
            companyId: $companyId,
            contactId: $input->contactId,
            channel: $input->channel,
            status: $input->status,
            legalBasis: trim($input->legalBasis),
        );

        return new RecordMarketingConsentOutput(
            consentId: (string) ($row['id'] ?? $input->contactId),
            contactId: $input->contactId,
            channel: $input->channel,
            status: $input->status,
            legalBasis: trim($input->legalBasis),
            recordedAt: (string) ($row['recorded_at'] ?? gmdate('Y-m-d\TH:i:s\Z')),
        );
    }
}
