<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Actions;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Sales\Application\Services\ContactCompanyTransferService;
use FlexCrm\Modules\Sales\Domain\Contact\ChannelNormalizer;
use FlexCrm\Modules\Sales\Domain\Contracts\ContactRepository;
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
use InvalidArgumentException;

final readonly class UpsertContactInput
{
    public function __construct(
        public string $fullName,
        public ?string $email = null,
        public ?string $phone = null,
        public ?string $clientCompanyId = null,
    ) {}
}

final readonly class UpsertContactOutput
{
    public function __construct(
        public string $contactId,
        public string $fullName,
        public ?string $emailNorm,
        public ?string $phoneE164,
        public ?string $clientCompanyId,
        public bool $created,
        public bool $companyTransferred,
        public int $version,
    ) {}
}

#[Operation(
    id: 'sales.contacts.upsert',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'Idempotently upsert a Sales contact by email/phone and transfer company via ContactCompanyTransferService.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/sales/contacts/upsert')]
#[ExposeWire(path: '/internal/v1/sales/contacts/upsert', allowedCallers: ['crm', 'ai', 'messenger'], mutation: true)]
#[ExposeMcp(
    name: 'sales_upsert_contact',
    description: 'Idempotently upsert a contact by email or phone and record former_employee on company change.',
    idempotentHint: true,
)]
#[RequiresPermission(permissionKey: 'sales.contact.edit')]
#[RequiresEntitlement(featureKey: 'sales.core.enabled', appSlot: 'plan:base')]
final readonly class UpsertContactAction
{
    public function __construct(
        private ContactRepository $contacts,
        private ContactCompanyTransferService $companyTransfer,
    ) {}

    #[\NoDiscard]
    public function execute(UpsertContactInput $input, OperationContext $ctx): UpsertContactOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'sales.active_company_required',
            detail: 'Upserting a contact requires an active company scope.',
        );

        if (trim($input->fullName) === '') {
            throw SalesProblems::invalidInput('Contact full_name must not be empty.');
        }

        try {
            $emailNorm = ($input->email !== null && trim($input->email) !== '') ? ChannelNormalizer::email($input->email) : null;
            $phoneE164 = ($input->phone !== null && trim($input->phone) !== '') ? ChannelNormalizer::phone($input->phone) : null;
        } catch (InvalidArgumentException $e) {
            throw SalesProblems::invalidInput($e->getMessage());
        }

        if ($emailNorm === null && $phoneE164 === null) {
            throw SalesProblems::invalidInput('Upserting a contact requires either email or phone.');
        }

        $normalizedType = $emailNorm !== null ? 'email' : 'phone';
        $normalizedValue = $emailNorm ?? (string) $phoneE164;

        $result = $this->contacts->upsertByIdentifier(
            accountId: $ctx->accountId->value,
            companyId: $companyId,
            ownerUserId: $ctx->actorUserId->value,
            normalizedType: $normalizedType,
            normalizedValue: $normalizedValue,
            attributes: [
                'full_name' => trim($input->fullName),
                'email_norm' => $emailNorm,
                'phone_e164' => $phoneE164,
                'client_company_id' => $input->clientCompanyId,
                'dept_path' => $ctx->orgScopeLtree ?? 'root',
            ],
            ctx: $ctx,
        );

        $record = $result['record'];
        $contactId = (string) $record['id'];
        $version = (int) ($record['version'] ?? 1);
        $currentClientCompanyId = isset($record['client_company_id']) && is_string($record['client_company_id'])
            ? $record['client_company_id']
            : null;
        $transferred = false;

        if (! $result['created']
            && $input->clientCompanyId !== null
            && $currentClientCompanyId !== $input->clientCompanyId
        ) {
            $transferOut = $this->companyTransfer->transferCompany(
                contactId: $contactId,
                newClientCompanyId: $input->clientCompanyId,
                expectedVersion: $version,
                ctx: $ctx,
            );
            $currentClientCompanyId = $transferOut['contact']->clientCompanyId;
            $version = $transferOut['contact']->version;
            $transferred = $transferOut['former_employee_linked'];
        }

        return new UpsertContactOutput(
            contactId: $contactId,
            fullName: (string) ($record['full_name'] ?? $record['name'] ?? $input->fullName),
            emailNorm: $emailNorm,
            phoneE164: $phoneE164,
            clientCompanyId: $currentClientCompanyId,
            created: $result['created'],
            companyTransferred: $transferred,
            version: $version,
        );
    }
}
