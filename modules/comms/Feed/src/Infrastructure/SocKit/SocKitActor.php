<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure\SocKit;

use FlexChassis\Runtime\PostgresIdentity;
use FlexCrm\Modules\Feed\Application\Ports\FeedTransaction;
use FlexCrm\Modules\Feed\Contracts\FeedUuid;
use FlexCrm\Modules\Feed\Domain\FeedAccess;
use FlexCrm\Modules\Feed\Infrastructure\FeedWorkerScope;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Request;
use RuntimeException;
use SocKit\Actors\Contracts\ActorContextResolver;
use SocKit\Actors\Data\ActorContext;
use SocKit\Actors\Enums\{ActorKind, AgeBand, ContextProvenance};
use SocKit\Actors\Exceptions\UnresolvedActorException;
use SocKit\Support\Data\{ActorRef, InstallationRef};
use SocKit\Surfaces\Data\SurfaceRef;

final readonly class SocKitActor implements ActorContextResolver
{
    public function __construct(
        private Container $container,
        private DatabaseManager $database,
        private FeedWorkerScope $scopes,
        private FeedTransaction $transaction,
    ) {}

    public function current(): ActorContext
    {
        try {
            $access = $this->access();
        } catch (UnresolvedActorException) {
            return $this->worker();
        }

        return new ActorContext(
            new ActorRef('user', $access->actorId()),
            ActorKind::Person,
            new InstallationRef($access->accountId()),
            AgeBand::Unknown,
            ContextProvenance::Http,
            generation: (string) $access->scope->activeRoleId,
        );
    }

    public function reResolve(ActorRef $actor, ContextProvenance $provenance): ActorContext
    {
        if ($provenance === ContextProvenance::Http && ($current = $this->current())->sameActor($actor)) {
            return $current;
        }

        if ($provenance === ContextProvenance::Worker && $actor->equals(new ActorRef('service', 'comms-social'))) {
            return $this->worker();
        }

        throw new UnresolvedActorException('Fresh authority for this SocKit principal is unavailable.');
    }

    private function worker(): ActorContext
    {
        $db = $this->database->connection('pgsql');
        $account = getenv('FLEXCRM_FEED_ACCOUNT_ID');
        $generation = getenv('FLEXCRM_FEED_TENANT_RECOVERY_GENERATION');
        if (PHP_SAPI !== 'cli' || $db->getConfig('username') !== 'comms_social_worker'
            || !is_string($account) || !FeedUuid::isCanonicalLower($account)
            || !is_string($generation) || $generation === '') {
            throw new UnresolvedActorException('SocKit worker identity is unavailable.');
        }

        PostgresIdentity::verify($db->getPdo(), $db->getDatabaseName(), 'comms_social_worker', restricted: true);

        return new ActorContext(new ActorRef('service', 'comms-social'), ActorKind::Service,
            new InstallationRef($account), AgeBand::Unknown, ContextProvenance::Worker, generation: $generation);
    }

    public function workerCanDeliver(ActorContext $actor, SurfaceRef $surface): bool
    {
        $company = explode(':', $surface->host->value, 2)[0];
        if ($surface->panel->value !== FeedPanelProvider::ID || $surface->host->type === 'holding'
            || !FeedUuid::isCanonicalLower($company)) {
            return false;
        }
        try {
            return $this->transaction->run($this->scopes->forCompany($company, $actor->installation->id), static fn (): bool => true);
        } catch (RuntimeException) {
            return false;
        }
    }

    public function access(): FeedAccess
    {
        $request = $this->container->bound('request') ? $this->container->make('request') : null;
        $access = $request instanceof Request ? $request->attributes->get(FeedAccess::class) : null;

        return $access instanceof FeedAccess ? $access
            : throw new UnresolvedActorException('SocKit requires an admitted feed principal.');
    }
}
