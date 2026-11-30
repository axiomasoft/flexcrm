<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\OrgStructure;

use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexCrm\Modules\OrgStructure\Application\LocaleResolver;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgTransactionPort;
use FlexCrm\Modules\OrgStructure\Contracts\Data\OrgActorContext;
use FlexCrm\Modules\OrgStructure\Contracts\Data\ResolvedSetting;
use FlexCrm\Modules\OrgStructure\Contracts\OrgSettingsCascadeInterface;
use FlexCrm\Modules\OrgStructure\Infrastructure\Persistence\PgConnectionResolver;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Container\Container;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Events\Dispatcher;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('unit')]
final class ZeroControlPlaneQueryHotPathTest extends TestCase
{
    public function test_locale_prefers_settings_then_the_local_profile_and_caches_without_central_queries(): void
    {
        $account = '0194f3a0-0001-7000-8000-000000000001';
        $company = '0194f3a0-0002-7000-8000-000000000002';
        $identity = '0194f3a0-0003-7000-8000-000000000003';
        $role = '0194f3a0-0004-7000-8000-000000000004';
        $actor = new OrgActorContext($account, $company, 'scoped', $identity, $role);
        $context = new ScopeContext('flexcrm', $account, 'incarnation', $company, ScopeMode::Scoped, [$company], $identity, $role,
            SchemaSearchPath::from(['org']), scopeGucNoun: 'company');

        $tenant = new SQLiteConnection(new PDO('sqlite::memory:'), config: ['name' => 'tenant']);
        $tenant->statement("ATTACH DATABASE ':memory:' AS org");
        $tenant->statement('CREATE TABLE org.org_users (id TEXT PRIMARY KEY, locale TEXT, deleted_at TEXT)');
        $tenant->table('org.org_users')->insert(['id' => $identity, 'locale' => 'en']);
        $central = new SQLiteConnection(new PDO('sqlite::memory:'), config: ['name' => 'central']);
        $events = new Dispatcher(new Container());
        $central->setEventDispatcher($events);
        $tenant->setEventDispatcher($events);
        $counts = ['central' => 0, 'tenant' => 0];
        $events->listen(QueryExecuted::class, static function (QueryExecuted $query) use (&$counts): void {
            $counts[$query->connectionName]++;
        });

        $transactions = $this->createStub(OrgTransactionPort::class);
        $transactions->method('scope')->willReturn($context);
        $transactions->method('run')->willReturnCallback(static fn (callable $fn) => $tenant->transaction($fn));
        $settings = $this->createStub(OrgSettingsCascadeInterface::class);
        $settings->method('resolve')->willReturnOnConsecutiveCalls(new ResolvedSetting('locale', 'fr', 'company', false), null, null);
        $repository = new Repository(new ArrayStore());
        $cache = $this->createMock(CacheFactory::class);
        $cache->expects(self::exactly(4))->method('store')->with('tenant')->willReturn($repository);
        $service = new LocaleResolver($transactions, $settings, new PgConnectionResolver($tenant), $cache);
        self::assertSame('fr', $service->resolve($actor));
        self::assertSame('fr', $service->resolve($actor));
        self::assertSame(0, $counts['tenant']);

        $repository->forget(LocaleResolver::cacheKey($account, $identity));
        self::assertSame('en', $service->resolve($actor));
        $tenant->table('org.org_users')->where('id', $identity)->delete();
        $repository->forget(LocaleResolver::cacheKey($account, $identity));
        self::assertSame('ru', $service->resolve($actor));
        self::assertSame(3, $counts['tenant']);
        self::assertSame(0, $counts['central']);
    }
}
