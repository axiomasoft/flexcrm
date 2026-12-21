<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\Sales\Application\Request\Ports\ConversionRepository;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use LogicException;

final readonly class PgConversionRepository implements ConversionRepository
{
    public function __construct(private ScopedDatabasePort $database) {}

    public function acquireLock(string $namespace, string $key): void
    {
        if ($this->database->connection()->scalar(
            'SELECT pg_catalog.pg_try_advisory_xact_lock(crm.advisory_key(?::text, ?::text))', [$namespace, $key], false,
        ) !== true) {
            throw SalesProblems::fromCode('command_in_progress', 409, 'The CRM command is already in progress.', true);
        }
    }

    public function linkContact(string $companyId, string $counterpartyId, string $contactId): void
    {
        $table = $this->table('contact_company', 'crm_contact_company');
        $link = $this->database->connection()->selectOne(<<<SQL
            INSERT INTO {$table} (company_id, crm_company_id, crm_contact_id)
            VALUES (?, ?, ?)
            ON CONFLICT (company_id, crm_contact_id, crm_company_id) WHERE archived_at IS NULL
            DO SELECT FOR UPDATE
            RETURNING id
            SQL, [$companyId, $counterpartyId, $contactId], false);
        if ($link === null) {
            throw new LogicException('The conversion contact/company link could not be verified.');
        }
    }

    public function linkDealContact(string $companyId, string $dealId, string $contactId): void
    {
        $this->database->connection()->table($this->table('deal_contacts', 'crm_deal_contacts'))->insert([
            'company_id' => $companyId, 'deal_id' => $dealId, 'crm_contact_id' => $contactId, 'is_primary' => true,
        ]);
    }

    private function table(string $salesName, string $legacyName): string
    {
        $hasV2 = (bool) $this->database->connection()->scalar("SELECT pg_catalog.to_regclass('sales.stages') IS NOT NULL", [], false);

        return $hasV2 ? 'sales.'.$salesName : 'crm.'.$legacyName;
    }
}
