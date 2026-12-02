<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Tests\Unit;

use FlexChassis\Runtime\{ConnectionHygiene, SafeTenantRuntime, TenantSqlGuard};
use FlexCrm\Modules\Feed\Application\Ports\{FeedEntitlements, FeedTransaction};
use FlexCrm\Modules\Feed\Infrastructure\FeedWorkerScope;
use FlexCrm\Modules\Feed\Infrastructure\Repositories\FeedDatabase;
use FlexCrm\Modules\Feed\Infrastructure\SocKit\{FeedPanelProvider, SocKitActionAuthorizer, SocKitActor, SocKitAudience};
use Illuminate\Container\Container;
use Illuminate\Database\DatabaseManager;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use SocKit\Actors\Data\ActorContext;
use SocKit\Actors\Enums\{ActorKind, AgeBand, ContextProvenance};
use SocKit\Audience\Data\ActionRequest;
use SocKit\Panels\Data\PanelId;
use SocKit\Support\Data\{ActorRef, HostEntityRef, InstallationRef};
use SocKit\Surfaces\Data\{Incarnation, SurfaceKindId, SurfaceRef};

final class CompanyFeedSocKitAuthorizationTest extends TestCase
{
    public function testHttpProvenanceCannotAuthorizeSocKitDelivery(): void
    {
        $id = Uuid::uuid7()->toString();
        $database = $this->createMock(DatabaseManager::class);
        $database->expects($this->never())->method('connection');
        $tx = $this->createStub(FeedTransaction::class);
        $actors = new SocKitActor(new Container(), $database, new FeedWorkerScope(), $tx);
        $guard = new TenantSqlGuard();
        $feedDb = new FeedDatabase($database, new SafeTenantRuntime(new ConnectionHygiene($database), $guard), $guard);
        $audience = new SocKitAudience($actors, $tx, $feedDb);
        $authorizer = new SocKitActionAuthorizer($actors, $audience, $this->createStub(FeedEntitlements::class));
        $context = new ActorContext(new ActorRef('user', $id), ActorKind::Person, new InstallationRef($id), AgeBand::Adult,
            ContextProvenance::Http);
        $surface = new SurfaceRef(new PanelId(FeedPanelProvider::ID), new SurfaceKindId('flexcrm.company-feed'),
            new HostEntityRef('company', $id), new Incarnation(1));

        self::assertFalse($authorizer->decide(new ActionRequest($context, 'sockit.events.deliver', $surface))->isAllowed());
    }
}
