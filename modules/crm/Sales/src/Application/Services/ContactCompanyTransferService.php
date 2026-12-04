<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Services;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Sales\Domain\Contracts\ContactRepository;
use FlexCrm\Modules\Sales\Domain\Contracts\EntityRelationGateway;
use FlexCrm\Modules\Sales\Domain\Entities\Contact;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * Transfers a contact to a new client company while preserving closed deals on the previous company
 * and recording a `former_employee` relation in `entities.entity_relations` via Wire/Outbox (S04).
 */
final readonly class ContactCompanyTransferService
{
    public const string FORMER_EMPLOYEE_RELATION = 'former_employee';

    public function __construct(
        private ContactRepository $contacts,
        private EntityRelationGateway $relations,
    ) {}

    /**
     * @return array{
     *     contact: Contact,
     *     previous_client_company_id: ?string,
     *     former_employee_linked: bool,
     *     dispatched_via: ?string
     * }
     */
    #[\NoDiscard]
    public function transferCompany(
        string $contactId,
        string $newClientCompanyId,
        int $expectedVersion,
        OperationContext $ctx,
    ): array {
        if ($ctx->activeCompanyId === null) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'sales.active_company_required',
                detail: 'Contact company transfer requires an active company scope.',
            );
        }
        $companyId = $ctx->activeCompanyId->value;

        $existingRow = $this->contacts->findForUpdate($companyId, $contactId)
            ?? throw SalesProblems::fromCode('contact_not_found', 404, 'Contact not found.');
        $existing = Contact::fromRecord($existingRow);

        if ($existing->version !== $expectedVersion) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'sales.version_conflict',
                detail: 'Contact was modified concurrently; reload and retry.',
                context: ['contact_id' => $contactId, 'expected_version' => $expectedVersion],
            );
        }

        $previousClientCompanyId = $existing->clientCompanyId;
        if ($previousClientCompanyId === $newClientCompanyId) {
            return [
                'contact' => $existing,
                'previous_client_company_id' => $previousClientCompanyId,
                'former_employee_linked' => false,
                'dispatched_via' => null,
            ];
        }

        // Closed deals referencing `$previousClientCompanyId` remain bound to the historical company.
        $updatedRow = $this->contacts->transferClientCompany(
            $companyId,
            $contactId,
            $newClientCompanyId,
            $expectedVersion,
        );
        $updatedContact = Contact::fromRecord($updatedRow);

        if ($previousClientCompanyId === null || $previousClientCompanyId === '') {
            return [
                'contact' => $updatedContact,
                'previous_client_company_id' => null,
                'former_employee_linked' => false,
                'dispatched_via' => null,
            ];
        }

        $linkResult = $this->relations->linkRelation(
            companyId: $companyId,
            sourceType: 'sales.contact',
            sourceId: $contactId,
            targetType: 'sales.company',
            targetId: $previousClientCompanyId,
            relationKind: self::FORMER_EMPLOYEE_RELATION,
            metadata: [
                'transferred_to_company_id' => $newClientCompanyId,
                'operation_id' => $ctx->operationId->value,
            ],
            ctx: $ctx,
        );

        return [
            'contact' => $updatedContact,
            'previous_client_company_id' => $previousClientCompanyId,
            'former_employee_linked' => true,
            'dispatched_via' => $linkResult['dispatched_via'],
        ];
    }
}
