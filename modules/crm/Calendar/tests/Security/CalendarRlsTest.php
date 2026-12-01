<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Tests\Security;

use FlexCrm\Modules\Calendar\Tests\Feature\CalendarPostgresTestCase;
use PDO;
use PDOException;

require_once dirname(__DIR__).'/Feature/CalendarPostgresTestCase.php';

require_once dirname(__DIR__).'/bootstrap.php';

final class CalendarRlsTest extends CalendarPostgresTestCase
{
    public function testAllSixteenTablesForceRlsAndRejectUnboundRuntimeWrites(): void
    {
        $db = $this->runtime();
        $tables = $db->query("SELECT c.relname FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
            WHERE n.nspname = 'office_ops' AND c.relname LIKE 'cal\\_%' AND c.relkind = 'r'
              AND c.relrowsecurity AND c.relforcerowsecurity ORDER BY c.relname")->fetchAll(PDO::FETCH_COLUMN);
        self::assertCount(16, $tables);
        foreach ($tables as $table) {
            self::assertMatchesRegularExpression('/^cal_[a-z_]+$/', $table);
            $db->beginTransaction();
            try {
                $db->prepare('INSERT INTO office_ops.'.$table.' (company_id) VALUES (?)')->execute([$this->company]);
                self::fail('Unbound insert succeeded for '.$table);
            } catch (PDOException $error) {
                self::assertSame('42501', $error->errorInfo[0], $table);
            } finally {
                $db->rollBack();
            }
        }
    }
}
