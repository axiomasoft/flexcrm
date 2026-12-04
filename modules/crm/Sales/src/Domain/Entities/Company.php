<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Domain\Entities;

use FlexCrm\Modules\Sales\Domain\Counterparty\Inn;
use FlexCrm\Modules\Sales\Domain\Counterparty\Kpp;
use FlexCrm\Modules\Sales\Domain\Counterparty\Ogrn;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use InvalidArgumentException;

/**
 * Counterparty legal entity (`sales.companies`).
 */
final readonly class Company
{
    /**
     * @param array<string, mixed> $customFields
     */
    public function __construct(
        public string $id,
        public string $companyId,
        public string $ownerUserId,
        public string $deptPath,
        public string $title,
        public ?string $inn = null,
        public ?string $kpp = null,
        public ?string $ogrn = null,
        public array $customFields = [],
        public int $version = 1,
        public ?string $mergedIntoId = null,
        public ?string $archivedAt = null,
        public ?string $createdAt = null,
        public ?string $updatedAt = null,
    ) {
        if (trim($title) === '') {
            throw SalesProblems::invalidInput('Company title must not be empty.');
        }

        try {
            if ($inn !== null && $inn !== '') {
                new Inn($inn);
            }
            if ($kpp !== null && $kpp !== '') {
                new Kpp($kpp);
            }
            if ($ogrn !== null && $ogrn !== '') {
                new Ogrn($ogrn);
            }
        } catch (InvalidArgumentException $e) {
            throw SalesProblems::invalidInput($e->getMessage());
        }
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
            title: (string) ($row['title'] ?? $row['name'] ?? ''),
            inn: isset($row['inn']) && is_string($row['inn']) ? $row['inn'] : null,
            kpp: isset($row['kpp']) && is_string($row['kpp']) ? $row['kpp'] : null,
            ogrn: isset($row['ogrn']) && is_string($row['ogrn']) ? $row['ogrn'] : null,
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
            'title' => $this->title,
            'inn' => $this->inn,
            'kpp' => $this->kpp,
            'ogrn' => $this->ogrn,
            'custom_fields' => $this->customFields,
            'version' => $this->version,
            'merged_into_id' => $this->mergedIntoId,
            'archived_at' => $this->archivedAt,
            'created_at' => $this->createdAt,
            'updated_at' => $this->updatedAt,
        ];
    }
}
