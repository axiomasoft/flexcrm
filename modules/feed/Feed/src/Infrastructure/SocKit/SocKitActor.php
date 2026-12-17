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
    public const string READER = 'feed.sockit.verified_reader';

    public function __construct(
        private Container $container,
        private DatabaseManager $database,
        private FeedWorkerScope $scopes,
        private FeedTransaction $transaction,
    ) {}

    public function current(): ActorContext
    {
        if ($this->reading()) {
            $access = $this->access();
            if ($this->database->connection('pgsql')->getConfig('username') === 'feed_worker') {
                return new ActorContext(
                    new ActorRef('service', 'feed-surface-reader'),
                    ActorKind::Service,
                    new InstallationRef($access->accountId()),
                    AgeBand::Unknown,
                    ContextProvenance::Worker,
                    onBehalfOf: new ActorRef('user', $access->actorId()),
                    generation: (string) $access->scope->activeRoleId,
                );
            }
        } else {
            try {
                $access = $this->access();
            } catch (UnresolvedActorException) {
                return $this->worker();
            }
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
        if ($this->reading() || $provenance === ContextProvenance::Http) {
            $current = $this->current();
            if ($current->provenance === $provenance && $current->sameActor($actor)) {
                return $current;
            }
            throw new UnresolvedActorException('SocKit principal does not match the verified scope.');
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
        if (PHP_SAPI !== 'cli' || $db->getConfig('username') !== 'feed_worker'
            || !is_string($account) || !FeedUuid::isCanonicalLower($account)
            || !is_string($generation) || $generation === '') {
            throw new UnresolvedActorException('SocKit worker identity is unavailable.');
        }

        PostgresIdentity::verify($db->getPdo(), $db->getDatabaseName(), 'feed_worker', restricted: true);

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

    public function reading(): bool
    {
        return $this->container->bound(self::READER);
    }

    public function canReadSurface(ActorContext $actor, SurfaceRef $surface): bool
    {
        return $this->reading()
            && $surface->panel->value === FeedPanelProvider::ID
            && $surface->kind->value === 'flexcrm.company-feed'
            && $surface->host->type === 'company'
            && $surface->host->value === $this->access()->companyId()
            && $actor == $this->current();
    }

    /** @return array{FeedAccess, array<string, mixed>} */
    public function reader(bool $refresh = false): array
    {
        $reader = $this->reading() ? $this->container->make(self::READER) : null;
        $verified = $reader instanceof \Closure ? $reader($refresh) : null;
        if (!is_array($verified) || !($verified[0] ?? null) instanceof FeedAccess || !is_array($verified[1] ?? null)) {
            throw new UnresolvedActorException('Expired or unverified SocKit reader.');
        }

        return $verified;
    }

    public function access(): FeedAccess
    {
        if ($this->reading()) {
            return $this->reader()[0];
        }
        $request = $this->container->bound('request') ? $this->container->make('request') : null;
        $access = $request instanceof Request ? $request->attributes->get(FeedAccess::class) : null;

        return $access instanceof FeedAccess ? $access
            : throw new UnresolvedActorException('SocKit requires an admitted feed principal.');
    }
}
