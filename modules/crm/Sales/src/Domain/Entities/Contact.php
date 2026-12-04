<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Domain\Entities;

use FlexCrm\Modules\Sales\Domain\Contact\ChannelNormalizer;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use InvalidArgumentException;

/**
 * Contact person entity (`sales.contacts`).
 */
final readonly class Contact
{
    public ?string $emailNorm;

    public ?string $phoneE164;

    /**
     * @param array<string, mixed> $customFields
     */
    public function __construct(
        public string $id,
        public string $companyId,
        public string $ownerUserId,
        public string $deptPath,
        public string $fullName,
        ?string $emailNorm = null,
        ?string $phoneE164 = null,
        public ?string $clientCompanyId = null,
        public array $customFields = [],
        public int $version = 1,
        public ?string $mergedIntoId = null,
        public ?string $archivedAt = null,
        public ?string $createdAt = null,
        public ?string $updatedAt = null,
    ) {
        if (trim($fullName) === '') {
            throw SalesProblems::invalidInput('Contact full_name must not be empty.');
        }

        try {
            $this->emailNorm = ($emailNorm !== null && trim($emailNorm) !== '') ? ChannelNormalizer::email($emailNorm) : null;
            $this->phoneE164 = ($phoneE164 !== null && trim($phoneE164) !== '') ? ChannelNormalizer::phone($phoneE164) : null;
        } catch (InvalidArgumentException $e) {
            throw SalesProblems::invalidInput($e->getMessage());
        }
    }

    #[\NoDiscard]
    public function withTransferredCompany(string $newClientCompanyId): self
    {
        return new self(
            id: $this->id,
            companyId: $this->companyId,
            ownerUserId: $this->ownerUserId,
            deptPath: $this->deptPath,
            fullName: $this->fullName,
            emailNorm: $this->emailNorm,
            phoneE164: $this->phoneE164,
            clientCompanyId: $newClientCompanyId,
            customFields: $this->customFields,
            version: $this->version + 1,
            mergedIntoId: $this->mergedIntoId,
            archivedAt: $this->archivedAt,
            createdAt: $this->createdAt,
            updatedAt: $this->updatedAt,
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    #[\NoDiscard]
    public static function fromRecord(array $row): self
    {
        $custom = $row['custom_fields'] ?? [];
        if (is_string($custom)) {
            $decoded = json_decode($custom, true);
            $custom = is_array($decoded) ? $decoded : [];
        }

        return new self(
            id: (string) $row['id'],
            companyId: (string) $row['company_id'],
            ownerUserId: (string) ($row['owner_user_id'] ?? $row['owner_id'] ?? ''),
            deptPath: (string) ($row['dept_path'] ?? 'root'),
            fullName: (string) ($row['full_name'] ?? $row['name'] ?? ''),
            emailNorm: isset($row['email_norm']) && is_string($row['email_norm']) ? $row['email_norm'] : null,
            phoneE164: isset($row['phone_e164']) && is_string($row['phone_e164']) ? $row['phone_e164'] : null,
            clientCompanyId: isset($row['client_company_id']) && is_string($row['client_company_id']) ? $row['client_company_id'] : null,
            customFields: is_array($custom) ? $custom : [],
            version: (int) ($row['version'] ?? 1),
            mergedIntoId: isset($row['merged_into_id']) && is_string($row['merged_into_id']) ? $row['merged_into_id'] : null,
            archivedAt: isset($row['archived_at']) && is_string($row['archived_at']) ? $row['archived_at'] : null,
            createdAt: isset($row['created_at']) && is_string($row['created_at']) ? $row['created_at'] : null,
            updatedAt: isset($row['updated_at']) && is_string($row['updated_at']) ? $row['updated_at'] : null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function toRecord(): array
    {
        return [
            'id' => $this->id,
            'company_id' => $this->companyId,
            'owner_user_id' => $this->ownerUserId,
            'dept_path' => $this->deptPath,
            'full_name' => $this->fullName,
            'email_norm' => $this->emailNorm,
            'phone_e164' => $this->phoneE164,
            'client_company_id' => $this->clientCompanyId,
            'custom_fields' => $this->customFields,
            'version' => $this->version,
            'merged_into_id' => $this->mergedIntoId,
            'archived_at' => $this->archivedAt,
            'created_at' => $this->createdAt,
            'updated_at' => $this->updatedAt,
        ];
    }
}
