<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\OrgStructure;

use FlexCrm\Modules\Organization\Application\LocaleResolver;
use FlexCrm\Modules\Organization\Contracts\Data\OrgActorContext;
use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\Group;

require_once __DIR__.'/OrgRestApiTest.php';

#[Group('pg-integration')]
final class ZeroControlPlaneQueryHotPathTest extends OrgHttpPostgresTestCase
{
    public function test_org_search_and_locale_reads_do_not_query_the_control_plane_database(): void
    {
        $central = $this->controlDatabase(ControlPlaneCountingPdo::class);
        $pdo = $central->getPdo();
        self::assertInstanceOf(ControlPlaneCountingPdo::class, $pdo);
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [ControlPlaneCountingStatement::class, [$pdo]]);
        $pdo->queries = 0;
        self::assertSame(1, (int) $central->selectOne('SELECT 1 AS probe')->probe);
        self::assertSame(1, $pdo->queries, 'The counter must observe queries on the real central PDO.');
        $pdo->queries = 0;
        // Catch accidental PDO reconnects too, since the new connection would lack the counter.
        $central->setReconnector(static fn () => self::fail('Unexpected central reconnect.'));

        foreach (['org/companies', 'org/departments', 'org/users', 'org/settings', 'search?q=Mercury'] as $path) {
            self::json($this->request('GET', '/api/v1/'.$path), 200);
        }
        $this->tenant(function (): void {
            $resolver = $this->app->make(LocaleResolver::class);
            $actor = new OrgActorContext(self::ACCOUNT, self::COMPANY, 'scoped', self::ACTOR, self::ROLE);
            self::assertSame('kk', $resolver->resolve($actor));
            self::assertSame('kk', $resolver->resolve($actor));
        });

        self::assertSame(0, $pdo->queries);
    }
}

final class ControlPlaneCountingPdo extends PDO
{
    public int $queries = 0;

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $this->queries++;

        return parent::query($query, $fetchMode, ...$fetchModeArgs);
    }

    public function exec(string $statement): int|false
    {
        $this->queries++;

        return parent::exec($statement);
    }
}

final class ControlPlaneCountingStatement extends PDOStatement
{
    protected function __construct(private ControlPlaneCountingPdo $pdo) {}

    public function execute(?array $params = null): bool
    {
        $this->pdo->queries++;

        return parent::execute($params);
    }
}
