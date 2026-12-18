<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter;

use Closure;
use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexChassis\Runtime\Json\StrictJsonLexicalGuard;
use FlexCrm\Files\FilesDriveAdmission;
use FlexCrm\Files\FilesDrivePrincipal;
use FlexCrm\Modules\DocumentVault\Application\Dtos\ReadDrivePageInput;
use FlexCrm\Modules\DocumentVault\Domain\Problems\DocumentVaultProblems;
use FlexCrm\Modules\DocumentVault\Infrastructure\Http\DetachedVaultDownload;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\Repositories\VaulterDownloadRepository;
use FlexCrm\Modules\DocumentVault\Domain\Acl\SubjectDirectory;
use FlexCrm\Modules\DocumentVault\Infrastructure\Repositories\ReadDrivePageRepository;
use FlexCrm\Modules\DocumentVault\Presentation\Http\Middleware\FilesHttpBoundary;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Database\Connection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use FlexCrm\Modules\DocumentVault\Domain\Contracts\DriveRepository;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Repositories\PgDriveRepository;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Models\AccountRoleReference;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Models\ConstructionObjectReference;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Models\CrmDealReference;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Models\OrgCompanyReference;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Models\OrgDepartmentReference;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Models\OrgUserReference;
use FlexCrm\Modules\DocumentVault\Infrastructure\Wire\ReadProjectWriteScopeClient;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Vaulter\Drive\Access\ValueObjects\AccessScope;
use Vaulter\Drive\Exceptions\Files\ContentUnavailableException;
use Vaulter\Drive\Access\ValueObjects\Decision;
use Vaulter\Drive\Access\ValueObjects\Subject;
use Vaulter\Drive\Enums\Access\Effect;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Relations\Relation;
use Vaulter\AzGuard\AzGuardPermissionDriver;
use Vaulter\Contracts\Tenancy\ResolvesOwnerTenant;
use Vaulter\Drive\Contracts\Access\PermissionDriver;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\NodeDeletionGuard;

final readonly class FilesAclBindings implements PermissionDriver
{
    public function __construct(private EnumeratingAzGuardPermissionDriver $base, private Application $app) {}

    /** A project decision can only remove a veto. Vaulter must still resolve the node grants. */
    public function override(Authorizable $actor, AccessScope $scope): ?Effect
    {
        if ($scope->driveOwner->type !== ProjectDriveProfile::OWNER) {
            return $this->base->override($actor, $scope);
        }

        return $this->app->make(ReadProjectWriteScopeClient::class)->admits($actor, $scope) ? null : Effect::Deny;
    }

    public function canCreateIn(Authorizable $actor, AccessScope $scope): bool
    {
        return $scope->driveOwner->type === ProjectDriveProfile::OWNER
            ? ($this->app->make(ReadProjectWriteScopeClient::class)->admitsWrite($actor, $scope)
                || $this->app->make(ReadProjectWriteScopeClient::class)->admitsCreatePreview($actor, $scope))
            : $this->base->canCreateIn($actor, $scope);
    }

    public function subjectsFor(Authorizable $actor): array
    {
        $id = $this->app->make(ReadProjectWriteScopeClient::class)->admittedActor($actor);

        return $id === null ? $this->base->subjectsFor($actor) : [Subject::make('org_user', $id)];
    }

    public function resolve(Subject $subject, Authorizable $actor, AccessScope $scope): ?Decision
    {
        return $scope->driveOwner->type === ProjectDriveProfile::OWNER ? null : $this->base->resolve($subject, $actor, $scope);
    }

    /** The signed Files request principal is the authenticator for these exact Vaulter routes. */
    public function handle(Request $request, Closure $next): Response
    {
        $actor = $request->user();
        if (!$actor instanceof FilesDrivePrincipal) {
            return $this->app->make(Authenticate::class)->handle($request, $next);
        }
        $capability = FilesDriveAdmission::capability($request->method(), $request->getPathInfo());
        if ($capability === null || !$actor->can($capability)) {
            throw new AccessDeniedHttpException();
        }
        $pages = $this->app->make(ReadDrivePageRepository::class);
        if ($request->routeIs('vaulter.v1.nodes.index', 'vaulter.v1.nodes.search', 'vaulter.v1.nodes.starred')) {
            $starred = $request->routeIs('vaulter.v1.nodes.starred');
            $search = $request->routeIs('vaulter.v1.nodes.search');
            $allowed = $starred ? ['per_page', 'cursor'] : ($search ? ['per_page', 'cursor', 'q'] : ['per_page', 'cursor', 'parent']);
            $data = ReadDrivePageInput::query($request, $allowed);
            if ($search && trim($data['q'] ?? '') === '') {
                throw new UnprocessableEntityHttpException();
            }
            $input = new ReadDrivePageInput(
                $request->route('drive'), $data['parent'] ?? null, $data['q'] ?? null,
                cursor: $data['cursor'] ?? null, limit: ReadDrivePageInput::limit($data['per_page'] ?? '50', 200),
                sort: $starred ? 'starred' : 'name', starred: $starred,
            );
            $page = $pages->read($actor, $input, $request, $request->route()->getName());

            return new JsonResponse(['data' => $page['items'], 'meta' => ['next_cursor' => $page['nextCursor'], 'per_page' => $input->limit]],
                200, ['Cache-Control' => 'private, no-store']);
        }
        if ($request->routeIs('vaulter.v1.files.download')) {
            return $this->download($request, $actor, $pages);
        }
        if (!$request->routeIs('vaulter.v1.nodes.show', 'vaulter.v1.nodes.star', 'vaulter.v1.nodes.unstar',
            'vaulter.v1.nodes.update', 'vaulter.v1.folders.store')) {
            throw new AccessDeniedHttpException();
        }
        if ($request->query() !== []) {
            throw new UnprocessableEntityHttpException();
        }
        if ($request->routeIs('vaulter.v1.nodes.update', 'vaulter.v1.folders.store')) {
            $body = (new StrictJsonLexicalGuard())->decodeStrict($request->getContent());
            $allowed = $request->routeIs('vaulter.v1.folders.store') ? ['name', 'parent_id'] : ['name'];
            if (array_diff(array_keys($body), $allowed) || !is_string($body['name'] ?? null)) {
                throw new UnprocessableEntityHttpException();
            }
        } elseif ($request->getContent() !== '') {
            throw new UnprocessableEntityHttpException();
        }
        $node = $request->route('node');
        $drive = is_string($node) ? $pages->driveOf($actor, $node) : $request->route('drive');
        if (!is_string($drive) || !ReadDrivePageInput::uuid($drive)) {
            throw new NotFoundHttpException();
        }
        if ($request->routeIs('vaulter.v1.folders.store')) {
            $node = $request->input('parent_id') ?? $pages->run($actor, static fn (Connection $db) => $db->table('files.v_drives')
                ->where('tenant_id', $actor->scope->scopeId)->where('id', $drive)->value('root_node_id'));
        }
        if (!is_string($node) || !ReadDrivePageInput::uuid($node)) {
            throw new NotFoundHttpException();
        }
        $work = function (Connection $db) use ($actor, $pages, $drive, $node, $request, $next): Response {
            $actor->assertCurrent($db);
            $query = $pages->candidates($db, $actor, $drive)->where('n.id', $node);
            $pages->published($query);
            if (!$query->exists() || $pages->resources($db, $actor, [$node], $request) === []) {
                throw new NotFoundHttpException();
            }
            $response = $request->routeIs('vaulter.v1.nodes.update', 'vaulter.v1.folders.store')
                ? $this->app->make(StateMachineSqlGuard::class)->runGuarded(
                    'vaulter.node.idempotency', ['files.v_idempotency_keys'], fn (): Response => $next($request), $db,
                )
                : $next($request);
            $actor->assertCurrent($db);
            $response->headers->set('Cache-Control', 'private, no-store');

            return $response;
        };
        try {
            if ($capability === FilesDrivePrincipal::WRITE) {
                return $this->app->make(ReadProjectWriteScopeClient::class)->room($actor->scope, $drive, $node, $work);
            }

            return $pages->runForDrive($actor, $drive, $work);
        } catch (AccessDeniedHttpException) {
            throw new NotFoundHttpException();
        }
    }

    private function download(Request $request, FilesDrivePrincipal $actor, ReadDrivePageRepository $pages): Response
    {
        $node = $request->route('node');
        if ($request->query() !== [] || $request->getContent() !== '' || !is_string($node)
            || !ReadDrivePageInput::uuid($node) || !$actor->mayDownloadCurrentNode($node)) {
            throw new NotFoundHttpException();
        }
        try {
            $drive = $pages->driveOf($actor, $node);
            $blob = $pages->runForDrive($actor, $drive, function (Connection $db) use ($actor, $node, $drive, $pages, $request) {
                $query = $pages->candidates($db, $actor, $drive)->where('n.id', $node);
                $pages->published($query);
                if (!$query->exists() || $pages->resources($db, $actor, [$node], $request) === []) {
                    throw new NotFoundHttpException();
                }

                return $this->app->make(VaulterDownloadRepository::class)->authorizeCurrent($actor, $node)['blob'];
            });
        } catch (AccessDeniedHttpException) {
            throw new NotFoundHttpException();
        } catch (ContentUnavailableException) {
            $response = FilesHttpBoundary::project($request, DocumentVaultProblems::fromCode('content_unavailable', 423));
            $response->headers->set('Cache-Control', 'private, no-store');

            return $response;
        }
        if ($blob->wrappedKey === null || $blob->keyId === null) {
            throw new NotFoundHttpException();
        }
        $db = $this->app->make('db')->connection('pgsql');
        if ($db->transactionLevel() !== 0) {
            throw new NotFoundHttpException();
        }

        return new DetachedVaultDownload($request, $actor, $node, $blob);
    }

    /** Enable the write-capable driver only in a host with signed Projects admission. */
    public static function registerProjectAdmission(Application $app): void
    {
        $app->scoped(ReadProjectWriteScopeClient::class);
        $app->bind(CrmEntityDriveProfile::class, static fn () => new CrmEntityDriveProfile('crm_bound'));
    }

    public static function register(Application $app): void
    {
        $config = $app->make('config');
        $config->set('vaulter-drive.access.permission_driver', 'azguard_enumerating');
        $config->set('vaulter-drive.access.permission_drivers.azguard_enumerating', EnumeratingAzGuardPermissionDriver::class);
        $config->set('vaulter-drive.access.permission_drivers.crm_bound', self::class);
        $config->set('vaulter-azguard.guard', FlexCrmDrivePermissionGuard::class);
        $config->set('vaulter.routes.middleware.authenticated', [
            FilesHttpBoundary::class,
            ...array_map(static fn ($middleware) => $middleware === 'auth' ? self::class : $middleware,
                $config->get('vaulter.routes.middleware.authenticated', [])),
            ScopeVaulterDeletion::class,
        ]);
        $config->set('vaulter-drive.profiles', [
            'default' => PersonalDriveProfile::class,
            'providers' => [
                CompanyDriveProfile::class, DepartmentDriveProfile::class,
                CrmEntityDriveProfile::class, VerticalObjectDriveProfile::class,
            ],
        ]);

        $app->bind(DriveRepository::class, PgDriveRepository::class);
        $app->bind(ResolvesOwnerTenant::class, FlexCrmVaulterTenantResolver::class);
        $app->scoped(EnumeratingAzGuardPermissionDriver::class, static fn (Application $app) => new EnumeratingAzGuardPermissionDriver(
            $app->make(AzGuardPermissionDriver::class),
            $app->make(RequireProjectedSubjects::class),
            $app->make(FlexCrmDrivePermissionGuard::class),
            $app->make(SubjectDirectory::class),
            $app->make(FlexCrmVaulterTenantResolver::class),
        ));
        $app->bind(PermissionDriver::class, EnumeratingAzGuardPermissionDriver::class);
        $app->bind(NodeDeletionGuard::class, FlexCrmNodeDeletionGuard::class);
    }

    public static function morphs(): void
    {
        Relation::enforceMorphMap([
            'org_user' => OrgUserReference::class,
            'acc_role' => AccountRoleReference::class,
            'org_company' => OrgCompanyReference::class,
            'org_department' => OrgDepartmentReference::class,
            ProjectDriveProfile::OWNER => ProjectDriveProfile::class,
            'crm_deal' => CrmDealReference::class,
            'cns_object' => ConstructionObjectReference::class,
        ]);
    }
}
