<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Infrastructure\Providers;

use Closure;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexChassis\Wire\Server\AuthorizerInterface;
use FlexChassis\Wire\Server\EpochFenceReaderInterface;
use FlexChassis\Wire\Server\WireKernel;
use FlexCrm\Files\FilesHttpTenantResolver;
use FlexCrm\Modules\Collab\Application\Revocation\Services\FourVectorPermissionVersionService;
use FlexCrm\Modules\Collab\Contracts\PermissionVersionBumper;
use FlexCrm\Modules\Collab\Domain\Collaboration\DocumentDriveRepository;
use FlexCrm\Modules\Collab\Domain\Revocation\ControlPublisher;
use FlexCrm\Modules\Collab\Domain\Revocation\PermissionVersionRunner;
use FlexCrm\Modules\Collab\Domain\Revocation\PermissionVersionsRepository;
use FlexCrm\Modules\Collab\Domain\Revocation\StalePermissionVersion;
use FlexCrm\Modules\Collab\Domain\Token\CollaborationTokenIssuer;
use FlexCrm\Modules\DocumentVault\Domain\Acl\SubjectDirectory;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use FlexCrm\Modules\Collab\Infrastructure\Persistence\Repositories\PgCollaborationDocumentRepository;
use FlexCrm\Modules\Collab\Infrastructure\Persistence\Repositories\PgPermissionVersionRunner;
use FlexCrm\Modules\Collab\Infrastructure\Persistence\Repositories\PgPermissionVersionsRepository;
use FlexCrm\Modules\Collab\Infrastructure\Persistence\Schema\CollaborationTables;
use FlexCrm\Modules\Collab\Infrastructure\Redis\RedisCollaborationControl;
use FlexCrm\Modules\Collab\Infrastructure\Vaulter\CollaborationSecretsInvariant;
use FlexCrm\Modules\Collab\Infrastructure\Vaulter\FilesRoomCredential;
use FlexCrm\Modules\Collab\Infrastructure\Vaulter\FilesRoomCredentials;
use FlexCrm\Modules\Collab\Infrastructure\Vaulter\HubCollaborationAdmission;
use FlexCrm\Modules\Collab\Infrastructure\Vaulter\OfficeCollabBindings;
use FlexCrm\Modules\Collab\Infrastructure\Vaulter\ReconcileCollaborationControlCommand;
use FlexCrm\Modules\Collab\Infrastructure\Vaulter\VaulterCollaborationTokenIssuer;
use FlexCrm\Modules\Collab\Presentation\Wire\BumpPermissionVersionWireHandler;
use FlexCrm\Modules\Collab\Presentation\Wire\ReadSceneSourceWireHandler;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use LogicException;
use Tenant\Data\Context\Selection;
use Throwable;
use Vaulter\Collaboration\CollaborationCallResolver;
use Vaulter\Collaboration\Configuration\CollaborationOptions;
use Vaulter\Collaboration\Http\Support\HubProtocol;

final class OfficeCollabServiceProvider extends ServiceProvider
{
    private const array HUB_TOKEN_PATHS = [
        '/api/vaulter/v1/collaboration/hub/authenticate',
        '/api/vaulter/v1/collaboration/hub/load',
        '/api/vaulter/v1/collaboration/hub/renew',
        '/api/vaulter/v1/collaboration/hub/append',
    ];

    private const array HUB_ONLY_PATHS = [
        '/api/vaulter/v1/collaboration/hub/compaction/lease',
        '/api/vaulter/v1/collaboration/hub/checkpoint',
        '/api/vaulter/v1/collaboration/hub/ownership/acquire',
        '/api/vaulter/v1/collaboration/hub/ownership/renew',
        '/api/vaulter/v1/collaboration/hub/commands/settle',
    ];

    private const string HUB_COMMANDS_NEXT_PATH = '/api/vaulter/v1/collaboration/hub/commands/next';
    private const string HUB_RECHECK_PATH = '/api/vaulter/v1/collaboration/hub/recheck';

    public function register(): void
    {
        OfficeCollabBindings::configure($this->app);
        $this->app->extend(BroadcastManager::class, static fn (BroadcastManager $manager, Application $app): BroadcastManager => new class($app) extends BroadcastManager
        {
            public function queue($event): void
            {
                if (in_array($this->getDefaultDriver(), [null, '', 'null'], true)) {
                    return;
                }
                parent::queue($event);
            }
        });
        $this->app->bind(PermissionVersionBumper::class, FourVectorPermissionVersionService::class);
        $this->app->bind(PermissionVersionRunner::class, PgPermissionVersionRunner::class);
        $this->app->bind(PermissionVersionsRepository::class, PgPermissionVersionsRepository::class);
        $this->app->bind(DocumentDriveRepository::class, PgCollaborationDocumentRepository::class);
        $this->app->bind(ControlPublisher::class, RedisCollaborationControl::class);
        $this->app->bind(CollaborationTokenIssuer::class, VaulterCollaborationTokenIssuer::class);
        $this->app->bindIf('files.tenancy.http_admission', fn (): Closure => fn (Request $request): ?Selection => $this->admitHubSelection($request));
        $this->app->extend(SubjectDirectory::class, static fn (SubjectDirectory $inner, Application $app): SubjectDirectory => new readonly class($inner, $app) implements SubjectDirectory
        {
            public function __construct(private SubjectDirectory $inner, private Application $app) {}

            public function departments(string $company, string $user, string $activeRole): ?array
            {
                $room = $this->app->bound('request')
                    ? $this->app->make('request')->attributes->get(FilesRoomCredential::class)
                    : null;
                if (!$room instanceof FilesRoomCredential) {
                    return $this->inner->departments($company, $user, $activeRole);
                }
                if ($room->scope->scopeId !== $company
                    || $room->scope->actorId !== $user
                    || $room->scope->activeRoleId !== $activeRole) {
                    return null;
                }
                $db = $this->app->make(DatabaseManager::class)->connection('pgsql');
                try {
                    if (!$this->app->make(TenantSqlGuard::class)->context($db)
                        ->matchesTransactionIdentity(OfficeFilesTransactionContext::forCompany($room->scope))) {
                        return null;
                    }
                    $this->app->make(FourVectorPermissionVersionService::class)->assertCurrent(
                        $db, $company, $room->call->ref->driveId, $room->call->ref->nodeId,
                        $user, 'org_user', $room->version,
                    );
                } catch (LogicException|StalePermissionVersion) {
                    return null;
                }
                $rows = $db->select(<<<'SQL'
                    SELECT DISTINCT departments.id
                    FROM files.ref_org_users u
                    JOIN files.ref_org_companies c ON c.company_id = u.company_id
                    JOIN files.ref_acc_roles r ON r.company_id = u.company_id AND r.id = ? AND (?::text IS NULL OR r.slug = ?)
                    LEFT JOIN LATERAL (
                        SELECT ancestor.id
                        FROM files.ref_org_members m
                        JOIN files.ref_org_departments member ON member.company_id = m.company_id AND member.id = m.department_id
                        JOIN files.ref_org_departments ancestor ON ancestor.company_id = m.company_id
                            AND ancestor.path OPERATOR(ext.@>) member.path
                        WHERE m.company_id = u.company_id AND m.user_id = u.id AND m.is_active
                    ) departments ON true
                    WHERE u.company_id = ? AND u.id = ? AND u.is_active
                    ORDER BY departments.id
                    SQL, [$activeRole, $room->scope->activeRoleSlug, $room->scope->activeRoleSlug, $company, $user], false);

                return $rows === [] ? null : array_values(array_filter(array_map(static fn (object $row): ?string => $row->id, $rows)));
            }
        });
        $this->app->booted(fn () => OfficeCollabBindings::integrate($this->app));
    }

    private function admitHubSelection(Request $request): ?Selection
    {
        $path = $request->getPathInfo();
        $isToken = in_array($path, self::HUB_TOKEN_PATHS, true);
        $isHubOnly = in_array($path, self::HUB_ONLY_PATHS, true);
        $isCommandsNext = $path === self::HUB_COMMANDS_NEXT_PATH;
        $isRecheck = $path === self::HUB_RECHECK_PATH;
        if ((!$isToken && !$isHubOnly && !$isCommandsNext && !$isRecheck)
            || !$request->isMethod('POST')
            || $request->query->count() !== 0
            || $request->getRequestUri() !== $path) {
            return null;
        }

        try {
            HubProtocol::require($request);
            $rawBody = $request->getContent();
            $ts = $request->header(CollaborationCallResolver::TIMESTAMP_HEADER);
            $sig = $request->header(CollaborationCallResolver::SIGNATURE_HEADER);

            $cache = $this->app->make('cache');
            $previousDriver = $cache->getDefaultDriver();
            try {
                $cache->setDefaultDriver('central');
                if (!$this->app->make(CollaborationCallResolver::class)->verifyHub($ts, $sig, $rawBody)) {
                    return null;
                }
            } finally {
                $cache->setDefaultDriver($previousDriver);
            }

            $request->attributes->set(
                HubCollaborationAdmission::PREVERIFIED_HMAC_ATTR,
                hash('sha256', ($ts ?? '')."\n".($sig ?? '')."\n".$rawBody),
            );

            $deployed = FilesHttpTenantResolver::deployedBinding($this->app);
            if ($deployed === null) {
                return null;
            }

            $matchesDeployed = static fn (FilesRoomCredential $room): bool => $room->scope->binding !== null
                && $room->scope->accountId === $deployed->accountId
                && $room->scope->incarnation === $deployed->incarnation
                && $room->scope->binding->resourceRef === $deployed->resourceRef
                && $room->scope->binding->recoveryGeneration === $deployed->recoveryGeneration;

            $decoded = $rawBody === '' ? [] : json_decode($rawBody, true, flags: JSON_THROW_ON_ERROR);
            if (!is_array($decoded)) {
                return null;
            }

            $credentials = $this->app->make(FilesRoomCredentials::class);
            $bearer = $request->bearerToken();
            $needsToken = $isToken
                || (($isCommandsNext || $isHubOnly) && is_string($bearer) && $bearer !== '');

            if ($needsToken) {
                if (!$matchesDeployed($credentials->verify($bearer))) {
                    return null;
                }
            } elseif ($isRecheck) {
                $connections = $decoded['connections'] ?? null;
                if (!is_array($connections) || !array_is_list($connections) || $connections === [] || count($connections) > 200) {
                    return null;
                }
                foreach ($connections as $entry) {
                    $token = is_array($entry) ? ($entry['token'] ?? null) : null;
                    if (!is_string($token) || $token === '') {
                        continue;
                    }
                    try {
                        $room = $credentials->verify($token);
                    } catch (AuthenticationException) {
                        continue;
                    }
                    if (!$matchesDeployed($room)) {
                        return null;
                    }
                }
            }

            return $deployed->toSelection();
        } catch (Throwable) {
            return null;
        }
    }

    public function boot(TenantSqlGuard $guard, Router $routes): void
    {
        RateLimiter::for('vaulter-collab-hub', static fn (Request $request): Limit => Limit::perMinute(600)->by((string) $request->ip()));
        CollaborationSecretsInvariant::assertValid(CollaborationOptions::fromArray(config('vaulter-collaboration')));
        $role = (string) config('database.connections.pgsql.username');
        $this->registerTenantGuards($guard, $role);
        $this->registerRoutes($routes);
        $this->bindWireKernel();
        $this->commands([ReconcileCollaborationControlCommand::class]);
        $this->scheduleReconciliation($role);
    }

    private function registerTenantGuards(TenantSqlGuard $guard, string $role): void
    {
        if (in_array($role, ['office_files_migrator', 'office_files_maintenance'], true)) {
            return;
        }
        foreach (CollaborationTables::TABLES as $table) {
            $guard->register('pgsql', 'files', $table, 'tenant_id');
        }
    }

    private function registerRoutes(Router $routes): void
    {
        if ($this->app->routesAreCached()) {
            return;
        }
        EditorProEndpointCatalog::registerCollabTokenRoute($routes, $this->app);
        $routes->post(BumpPermissionVersionWireHandler::PATH, BumpPermissionVersionWireHandler::class)
            ->middleware(['api'])->name(BumpPermissionVersionWireHandler::OPERATION);
        $routes->post(ReadSceneSourceWireHandler::PATH, ReadSceneSourceWireHandler::class)
            ->middleware(['api'])->name(ReadSceneSourceWireHandler::OPERATION);
    }

    private function bindWireKernel(): void
    {
        if ($this->app->bound(AuthorizerInterface::class) && $this->app->bound(EpochFenceReaderInterface::class)) {
            $this->app->bindIf(WireKernel::class, fn ($app) => OfficeCollabBindings::wireKernel(
                $app, $app->make(Request::class), $app->make(AuthorizerInterface::class), $app->make(EpochFenceReaderInterface::class),
            ));
        }
    }

    private function scheduleReconciliation(string $role): void
    {
        if ($role === 'office_files_worker') {
            $this->callAfterResolving(Schedule::class, static fn (Schedule $schedule) =>
                $schedule->command(ReconcileCollaborationControlCommand::class)->everySecond());
        }
    }
}
