<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Tests\Integration;

use FlexCrm\Modules\Sales\Domain\Counterparty\Inn;
use FlexCrm\Modules\Sales\Domain\Counterparty\Kpp;

require_once __DIR__.'/CrmPostgresTestCase.php';

final class CounterpartyNonUniqueAndChecksumTest extends CrmPostgresTestCase
{
    public function testSharedIdentifiersAndOnePrimaryCompanyPerContact(): void
    {
        $db = self::runtime();
        $db->beginTransaction();
        try {
            $this->scope($db, $this->companyA);
            $inn = new Inn('7707083893');
            $kpp = new Kpp('7707AZ001');
            $companies = [];
            $contacts = [];
            foreach (['first', 'second'] as $name) {
                $companies[] = self::sql($db, "INSERT INTO crm.crm_companies
                    (company_id, entity_kind, name, normalized_name, inn, kpp)
                    VALUES (?, 'rf_org', ?, ?, ?, ?) RETURNING id",
                    [$this->companyA, $name, $name, $inn->value, $kpp->value])->fetchColumn();
                $contacts[] = self::sql($db, "INSERT INTO crm.crm_contacts
                    (company_id, full_name, normalized_full_name, primary_phone)
                    VALUES (?, ?, ?, '+74951234567') RETURNING id",
                    [$this->companyA, $name, $name])->fetchColumn();
            }
            self::assertNotSame($companies[0], $companies[1]);
            self::assertNotSame($contacts[0], $contacts[1]);

            $link = 'INSERT INTO crm.crm_contact_company
                    (company_id, crm_contact_id, crm_company_id, is_primary) VALUES (?, ?, ?, ?::boolean)';
            self::sql($db, $link, [$this->companyA, $contacts[0], $companies[0], 'true']);
            $this->expectSqlState($db, '23505', fn () => self::sql($db, $link,
                [$this->companyA, $contacts[0], $companies[1], 'true']));
            self::assertSame(1, self::sql($db, $link, [$this->companyA, $contacts[0], $companies[1], 'false'])->rowCount());
        } finally {
            $db->rollBack();
        }
    }
}
