<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure\SocKit;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use Illuminate\Database\DatabaseManager;
use LogicException;
use SocKit\Operations\Data\CommandEnvelope;
use SocKit\Operations\OperationHandles;
use SocKit\Support\Data\{CommandKey, CommandNamespace};
use SocKit\Surfaces\Data\{SurfaceInstance, SurfaceRef};
use SocKit\Surfaces\Enums\SurfaceLifecycle;
use SocKit\Surfaces\SurfaceInstances;
use Throwable;

/**
 * Confirms a live SurfaceInstance exists before publication, and provisions
 * department surfaces via SurfaceInstances::create() under the dedicated
 * provisioner profile when absent.
 */
final readonly class EnsureFeedSurface
{
    public function __construct(
        private SurfaceInstances $surfaces,
        private OperationHandles $handles,
        private DatabaseManager $database,
    ) {}

    public function ensureLive(SurfaceRef $surface, ?string $provisionKey = null): SurfaceInstance
    {
        if ($this->database->connection('pgsql')->transactionLevel() !== 0) {
            throw new LogicException('EnsureFeedSurface::ensureLive() must run outside any open transaction.');
        }

        $handle = $this->handles->forSurface($surface);
        try {
            $instance = $this->surfaces->get($handle);
            if ($instance->lifecycle !== SurfaceLifecycle::Live) {
                throw new DomainProblem(ProblemCategory::Conflict, 'feed.surface_not_live', 'Feed surface is not live.');
            }

            return $instance;
        } catch (DomainProblem $e) {
            throw $e;
        } catch (Throwable) {
            if ($surface->host->type !== 'department' || $surface->kind->value !== 'flexcrm.department-feed'
                || $provisionKey === null || $provisionKey === '') {
                throw new DomainProblem(ProblemCategory::NotFound, 'feed.surface_missing', 'Feed surface does not exist.');
            }
        }

        $envelope = new CommandEnvelope(
            key: new CommandKey($provisionKey),
            namespace: new CommandNamespace($handle->actor->installation, $surface->panel, 'feed.surfaces', 'sockit.surfaces.create'),
            digest: $this->surfaces->digest($handle, 'create', null),
        );
        $result = $this->surfaces->create($handle, $envelope);
        if (!$result->isSuccess()) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'feed.surface_provision_failed', 'Department surface provisioning failed.');
        }

        $instance = $this->surfaces->get($handle);
        if ($instance->lifecycle !== SurfaceLifecycle::Live) {
            throw new DomainProblem(ProblemCategory::Conflict, 'feed.surface_not_live', 'Provisioned department surface is not live.');
        }

        return $instance;
    }
}
