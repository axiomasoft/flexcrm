<?php

declare(strict_types=1);

namespace FlexCrm\Tests\Feed;

use FlexChassis\Testing\ServiceComponentTestCase;
use FlexCrm\Feed\FeedPublicationScopeFacility;
use FlexCrm\Modules\Feed\Domain\FeedAccess;
use FlexCrm\Modules\Feed\Infrastructure\SocKit\{FeedOwnerTransactionRunner, FeedPanelProvider, SocKitActor, SocKitGate};
use FlexCrm\Modules\Feed\Tests\Integration\FeedPostgresFixture;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Http\Request;
use LogicException;
use SocKit\Audience\Contracts\ActionAuthorizer;
use SocKit\Audience\Data\ActionRequest;
use SocKit\Operations\Contracts\OwnerTransactionRunner;
use SocKit\Operations\OperationHandles;
use SocKit\Panels\Data\PanelId;
use SocKit\Support\Data\HostEntityRef;
use SocKit\Surfaces\Data\{Incarnation, SurfaceKindId, SurfaceRef};
use Tenant\Data\Context\Purpose;
use Tenant\Exceptions\Context\ContextDenied;

require_once dirname(__DIR__, 5).'/modules/feed/Feed/tests/Support/FeedPostgresFixture.php';

final class OwnerTransactionRunnerTest extends ServiceComponentTestCase
{
    public function testTheProfileRequiresTheHostRunnerAndDiscoversNoVendorMigrations(): void
    {
        $gate = $this->app->make(SocKitGate::class);
        $gate->requireOwnerRunner();
        self::assertInstanceOf(FeedOwnerTransactionRunner::class, $this->app->make(OwnerTransactionRunner::class));
        self::assertFalse($this->app['config']->get('packman.schema.auto_load_migrations'));
        self::assertSame([], array_filter($this->app->make(Migrator::class)->paths(), static fn ($path) =>
            preg_match('~(?:^|/)(?:vendor|\.private-vendor)(?:/|$)~', $path) === 1));

        unset($this->app[OwnerTransactionRunner::class]);
        self::assertFalse($this->app->bound(OwnerTransactionRunner::class));
        $this->expectException(LogicException::class);
        $gate->requireOwnerRunner();
    }

    public function testRequestAttributesCannotOpenTheReaderOrAuthorizeAnUnverifiedJob(): void
    {
        $db = $this->runtimeConnection();
        $access = FeedPostgresFixture::access($db, ['soc.post.publish_company']);
        $request = Request::create('/');
        $request->attributes->set(FeedAccess::class, $access);
        $this->app->instance('request', $request);
        $surface = new SurfaceRef(new PanelId(FeedPanelProvider::ID), new SurfaceKindId('flexcrm.company-feed'),
            new HostEntityRef('company', $access->companyId()), new Incarnation(1));
        $handle = $this->app->make(OperationHandles::class)->forSurface($surface);
        self::assertFalse($this->app->make(ActionAuthorizer::class)
            ->decide(new ActionRequest($handle->actor, 'sockit.surfaces.get', $surface))->isAllowed());
        $runner = $this->app->make(OwnerTransactionRunner::class);
        foreach (['read', 'transaction'] as $method) {
            try {
                $runner->$method($db, $handle, null, static fn () => self::fail('Unverified principal admitted.'));
                self::fail('Unverified operation accepted.');
            } catch (LogicException) {
                self::assertSame(0, $db->transactionLevel());
            }
        }
        $this->app['config']->set('cache.stores.central', ['driver' => 'array']);
        $this->app['config']->set('runtime.tenant_binding', (array) $db->selectOne(
            'SELECT account_id, resource_ref, incarnation, recovery_generation FROM public.tenant_binding WHERE singleton'));
        $this->expectException(ContextDenied::class);
        try {
            $this->app->make(FeedPublicationScopeFacility::class)->run($access, new Purpose('tenant:queue'), ['signature' => 'forged'],
                static fn () => self::fail('Unsigned delegation accepted.'));
        } finally {
            self::assertFalse($this->app->bound(SocKitActor::READER));
            self::assertFalse($this->app->bound(FeedPublicationScopeFacility::ACTIVE));
        }
    }
}
