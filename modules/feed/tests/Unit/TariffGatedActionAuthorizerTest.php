<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Tests\Unit;

use FlexChassis\Runtime\{ConnectionHygiene, SafeTenantRuntime, TenantSqlGuard};
use FlexCrm\Modules\Feed\Application\Ports\{FeedEntitlements, FeedTransaction};
use FlexCrm\Modules\Feed\Infrastructure\Providers\CompanyFeedServiceProvider;
use FlexCrm\Modules\Feed\Infrastructure\Repositories\FeedDatabase;
use FlexCrm\Modules\Feed\Infrastructure\SocKit\{SocKitActionAuthorizer, TariffGatedActionAuthorizer};
use Illuminate\Config\Repository;
use Illuminate\Database\DatabaseManager;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\TestCase;
use SocKit\Audience\Contracts\ActionAuthorizer;

final class TariffGatedActionAuthorizerTest extends TestCase
{
    public function testProviderResolvesConcreteAndDecoratedAuthorizersWithoutCycle(): void
    {
        $app = new Application(dirname(__DIR__, 4));
        $db = $this->createStub(DatabaseManager::class);
        $guard = new TenantSqlGuard();
        $app->instance('config', new Repository());
        $app->instance('db', $db);
        $app->instance(FeedEntitlements::class, $this->createStub(FeedEntitlements::class));
        $app->instance(FeedTransaction::class, $this->createStub(FeedTransaction::class));
        $app->instance(FeedDatabase::class, new FeedDatabase($db, new SafeTenantRuntime(new ConnectionHygiene($db), $guard), $guard));
        $app->register(CompanyFeedServiceProvider::class);

        self::assertInstanceOf(SocKitActionAuthorizer::class, $app->make(SocKitActionAuthorizer::class));
        $authorizer = $app->make(ActionAuthorizer::class);
        self::assertInstanceOf(TariffGatedActionAuthorizer::class, $authorizer);
        self::assertFalse($authorizer->exemptsSuperAdmin());
        self::assertSame(TariffGatedActionAuthorizer::class, $app->make('config')->get('sockit.resolvers.authorizer'));
    }
}
