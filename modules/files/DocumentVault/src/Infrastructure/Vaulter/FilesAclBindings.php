<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter;

use Closure;
use FlexCrm\Modules\Collab\Infrastructure\Vaulter\DocumentEditHistory;
use FlexCrm\Modules\DocumentVault\Application\Actions\SelectRevisionAction;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Repositories\PgLegalHoldRepository;
use Vaulter\Drive\Contracts\Deletion\NodeDeletionGuard as VaultDeletionGuard;
use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexChassis\Runtime\Json\StrictJsonLexicalGuard;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Files\FilesDriveAdmission;
use FlexCrm\Files\FilesDrivePrincipal;
use FlexCrm\Modules\DocumentVault\Application\Dtos\ReadDrivePageInput;
use FlexCrm\Modules\DocumentVault\Domain\Problems\DocumentVaultProblems;
use FlexCrm\Modules\DocumentVault\Infrastructure\Http\DetachedVaultDownload;
use FlexCrm\Modules\DocumentVault\Infrastructure\Http\UploadVaultRevision;
use FlexCrm\Modules\DocumentVault\Infrastructure\Repositories\ReadNodeInspectorRepository;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\Repositories\VaulterDownloadRepository;
use FlexCrm\Modules\DocumentVault\Domain\Acl\SubjectDirectory;
use FlexCrm\Modules\DocumentVault\Infrastructure\Repositories\ReadDrivePageRepository;
use FlexCrm\Modules\DocumentVault\Presentation\Http\Middleware\FilesHttpBoundary;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Exceptions\Handler;
use Vaulter\Exceptions\Contracts\ProblemException;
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
use Vaulter\Drive\Profiles\ProfilePolicy;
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
            ? ($actor instanceof FilesDrivePrincipal && $actor->mayProjectCreate()
                && ($this->app->make(ReadProjectWriteScopeClient::class)->admitsWrite($actor, $scope)
                    || $this->app->make(ReadProjectWriteScopeClient::class)->admitsCreatePreview($actor, $scope)))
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
        if ($request->routeIs('vaulter.v1.files.download', 'vaulter.v1.files.revisions.download')) {
            return $this->download($request, $actor, $pages);
        }
        if ($request->routeIs('vaulter.v1.files.revisions.update', 'vaulter.v1.documents.revisions.update')) {
            // Pass only the signed release check to the custody middleware. No package write is exposed.
            return $this->app->make(ScopeVaulterDeletion::class)->handle($request, $next);
        }
        if ($request->routeIs('vaulter.v1.files.revisions.store')) {
            $node = $request->route('node');
            if ($capability !== FilesDrivePrincipal::WRITE || $actor->seatPoolEpoch === null
                || !is_string($node) || !$actor->mayUploadRevision($node)) {
                throw new AccessDeniedHttpException();
            }

            // The adapter verifies the held upload stream before entering any tenant frame.
            return $this->app->make(UploadVaultRevision::class)->handle($request, $actor);
        }
        if ($request->routeIs(
            'vaulter.v1.nodes.abilities', 'vaulter.v1.files.revisions.index', 'vaulter.v1.files.revisions.restore', 'vaulter.v1.trash.index',
            'vaulter.v1.nodes.copy', 'vaulter.v1.nodes.trash', 'vaulter.v1.nodes.restore',
            'vaulter.v1.grants.index', 'vaulter.v1.grants.store', 'vaulter.v1.grants.destroy',
            'vaulter.v1.shares.index', 'vaulter.v1.shares.store', 'vaulter.v1.shares.destroy',
        )) {
            return $this->inspector($request, $actor, $pages, $next);
        }
        if ($request->routeIs('vaulter.v1.documents.store', 'vaulter.v1.documents.revisions.index', 'vaulter.v1.documents.revisions.show')) {
            $write = $request->routeIs('vaulter.v1.documents.store');
            if ($write && (!$actor->can(FilesDrivePrincipal::WRITE) || $actor->seatPoolEpoch === null)) {
                throw new AccessDeniedHttpException();
            }
            $node = $write ? $request->input('parent_id') : $request->route('node');
            $drive = $write ? $request->route('drive') : $pages->driveOf($actor, $node);
            if (!is_string($drive) || !ReadDrivePageInput::uuid($drive)) {
                throw new NotFoundHttpException();
            }
            if ($write && $node === null) {
                $node = $pages->run($actor, static fn (Connection $db) => $db->table('files.v_drives')
                    ->where('tenant_id', $actor->scope->scopeId)->where('id', $drive)->value('root_node_id'));
            }
            if (!is_string($node) || !ReadDrivePageInput::uuid($node)) {
                throw new NotFoundHttpException();
            }
            $work = function (Connection $db) use ($actor, $pages, $drive, $node, $write, $request, $next): Response {
                $actor->assertCurrent($db);
                if (!$pages->candidates($db, $actor, $drive)->where('n.id', $node)->exists()
                    || $pages->resources($db, $actor, [$node], $request) === []) {
                    throw new NotFoundHttpException();
                }
                $response = $write ? $this->app->make(StateMachineSqlGuard::class)->runGuarded(
                    'vaulter.node.idempotency', ['files.v_idempotency_keys'], fn (): Response => $next($request), $db,
                ) : $next($request);
                if ($request->routeIs('vaulter.v1.documents.revisions.show') && $response instanceof JsonResponse && $response->isSuccessful()) {
                    $body = $response->getData(true);
                    if (($body['data']['type'] ?? null) === 'vaulter/rich-text' && $body['data']['id'] === $request->route('revision')) {
                        $body['data']['edits'] = DocumentEditHistory::read($db, $actor->scope->scopeId, $node, $body['data']);
                        $response->setData($body);
                    }
                }
                $actor->assertCurrent($db);
                $response->headers->set('Cache-Control', 'private, no-store');

                return $response;
            };

            return $write ? $this->app->make(ReadProjectWriteScopeClient::class)->room($actor->scope, $drive, $node, $work)
                : $pages->runForDrive($actor, $drive, $work);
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

    /** The package controllers retain their per-operation guards, preconditions and replay authorizers. */
    private function inspector(Request $request, FilesDrivePrincipal $actor, ReadDrivePageRepository $pages, Closure $next): Response
    {
        $read = $request->isMethod('GET');
        $publish = $request->routeIs('vaulter.v1.shares.store', 'vaulter.v1.shares.destroy');
        $required = $read ? FilesDrivePrincipal::READ : ($publish ? FilesDrivePrincipal::PUBLISH : FilesDrivePrincipal::WRITE);
        if (!$actor->can($required) || (!$read && $actor->seatPoolEpoch === null)) {
            throw new AccessDeniedHttpException();
        }
        $body = $this->inspectorInput($request);
        $node = $request->route('node');
        $trash = $request->routeIs('vaulter.v1.nodes.restore', 'vaulter.v1.nodes.trash');
        if ($request->routeIs('vaulter.v1.trash.index')) {
            $drive = $request->route('drive');
        } elseif (!is_string($node) || !ReadDrivePageInput::uuid($node)) {
            throw new NotFoundHttpException();
        } elseif ($trash) {
            // A retry can find the node on either side of the trash boundary. Vaulter checks
            // the actual state, destination and current Trash/Restore ability under the lock.
            $source = $pages->run($actor, static fn (Connection $db) => $db->table('files.v_nodes')
                ->where('tenant_id', $actor->scope->scopeId)->where('id', $node)
                ->first(['drive_id', 'trashed_at', 'trashed_from_parent_id']));
            $drive = $source?->drive_id;
        } else {
            $drive = $pages->driveOf($actor, $node);
        }
        if (!is_string($drive) || !ReadDrivePageInput::uuid($drive)) {
            throw new NotFoundHttpException();
        }
        $anchor = $node;
        if ($node === null) {
            $anchor = $pages->run($actor, static fn (Connection $db) => $db->table('files.v_drives')
                ->where('tenant_id', $actor->scope->scopeId)->where('id', $drive)->value('root_node_id'));
        } elseif ($trash && $source->trashed_at !== null) {
            $anchor = $body['destination_id'] ?? $source->trashed_from_parent_id;
        }
        if (!is_string($anchor) || !ReadDrivePageInput::uuid($anchor)) {
            throw new NotFoundHttpException();
        }
        $work = function (Connection $db) use ($actor, $request, $next, $drive, $node, $anchor, $body, $trash, $read): Response {
            $actor->assertCurrent($db);
            $inspector = $this->app->make(ReadNodeInspectorRepository::class);
            if ($trash) {
                $current = $db->table('files.v_nodes')->where('tenant_id', $actor->scope->scopeId)
                    ->where('drive_id', $drive)->where('id', $node)->first(['trashed_at', 'trash_root_id', 'trashed_from_parent_id']);
                if (!$current || ($current->trashed_at === null ? $anchor !== $node
                    : $current->trash_root_id !== $node || $anchor !== ($body['destination_id'] ?? $current->trashed_from_parent_id))) {
                    throw new NotFoundHttpException();
                }
            }
            [$item] = $inspector->visible($db, $actor, $drive, [$anchor], $request);
            if ($request->routeIs('vaulter.v1.nodes.abilities')) {
                if ($request->query() !== [] || $request->getContent() !== '' || $request->allFiles() !== []) {
                    throw new NotFoundHttpException();
                }
                $actor->assertCurrent($db);

                return new JsonResponse(['data' => ['abilities' => $item['abilities'], 'explain' => null]], 200,
                    ['Cache-Control' => 'private, no-store']);
            }
            if (isset($body['destination_id']) && $anchor !== $body['destination_id']) {
                $inspector->visible($db, $actor, $drive, [$body['destination_id']], $request);
            }
            if ($request->routeIs('vaulter.v1.grants.*', 'vaulter.v1.shares.*')) {
                $grants = $request->routeIs('vaulter.v1.grants.*');
                $profile = $inspector->handle($db, $actor, $drive)->profile();
                if (empty($item['abilities'][$grants ? 'manage' : 'share'])
                    || (!$grants && $profile->getKey() === 'personal')
                    || !$this->app->make(ProfilePolicy::class)->featureEnabled($profile, $grants ? 'grants' : 'share_links')) {
                    throw new AccessDeniedHttpException();
                }
                if ($request->routeIs('vaulter.v1.grants.store')) {
                    $this->requireRecipient($db, $actor, $body);
                }
            }
            if ($read) {
                $response = $next($request);
            } else {
                $tables = ['files.v_idempotency_keys'];
                // These two operations can reuse existing evidence for the same immutable bytes.
                if ($request->routeIs('vaulter.v1.files.revisions.restore', 'vaulter.v1.nodes.copy')) {
                    $tables[] = 'files.v_scan_obligations';
                }
                if ($request->routeIs('vaulter.v1.files.revisions.restore')) {
                    $tables[] = 'files.v_file_revisions';
                }
                $response = $this->app->make(StateMachineSqlGuard::class)->runGuarded(
                    $request->route()->getName(), $tables, fn (): Response => $next($request), $db,
                );
                if ($request->routeIs('vaulter.v1.grants.store')) {
                    // The runtime has SELECT only on the organization projection.
                    $this->requireRecipient($db, $actor, $body);
                }
            }
            $actor->assertCurrent($db);
            $response->headers->set('Cache-Control', 'private, no-store');

            return $response;
        };

        return $read ? $pages->runForDrive($actor, $drive, $work)
            : $this->app->make(ReadProjectWriteScopeClient::class)->room($actor->scope, $drive, $anchor, $work);
    }

    private function inspectorInput(Request $request): array
    {
        // Admission distinguishes Vaulter's sealed base64 cursors from the revision keyset.
        FilesDriveAdmission::validateNewQuery($request, $request->method(), $request->getPathInfo());
        $allowed = match ($request->route()->getName()) {
            'vaulter.v1.nodes.copy' => ['destination_id'],
            'vaulter.v1.nodes.restore' => ['destination_id', 'on_conflict'],
            'vaulter.v1.grants.store' => ['subject', 'role', 'scope', 'expires_at'],
            'vaulter.v1.shares.store' => ['role', 'scope', 'audience', 'expires_at'],
            default => [],
        };
        if ($allowed === [] && $request->getContent() === '') {
            return [];
        }
        if ($allowed === [] || !$request->isJson()) {
            throw new UnprocessableEntityHttpException();
        }
        $body = (new StrictJsonLexicalGuard())->decodeStrict($request->getContent());
        if (array_diff(array_keys($body), $allowed) || $body !== $request->json()->all()
            || ($request->routeIs('vaulter.v1.nodes.copy') && !isset($body['destination_id']))
            || (isset($body['destination_id']) && (!is_string($body['destination_id']) || !ReadDrivePageInput::uuid($body['destination_id'])))
            || ($request->routeIs('vaulter.v1.nodes.restore') && ($body['on_conflict'] ?? null) !== 'fail')) {
            throw new UnprocessableEntityHttpException();
        }
        if ($request->routeIs('vaulter.v1.shares.store')
            && (($body['audience'] ?? null) !== 'authenticated' || ($body['role'] ?? 'reader') !== 'reader'
                || ($body['scope'] ?? 'item') !== 'item' || !is_string($body['expires_at'] ?? null)
                || strtotime($body['expires_at']) <= time())) {
            throw new AccessDeniedHttpException();
        }

        return $body;
    }

    private function requireRecipient(Connection $db, FilesDrivePrincipal $actor, array $body): void
    {
        $subject = $body['subject'] ?? null;
        if (!is_array($subject) || ($subject['type'] ?? null) !== 'org_user' || !is_string($subject['id'] ?? null)
            || !ReadDrivePageInput::uuid($subject['id']) || !in_array($body['role'] ?? null, ['reader', 'commenter', 'writer'], true)
            || !$db->table('files.ref_org_users as u')->join('files.ref_org_members as m', 'u.id', '=', 'm.user_id')
                ->whereColumn('u.company_id', 'm.company_id')->where('u.company_id', $actor->scope->scopeId)
                ->where('u.id', $subject['id'])->where('u.is_active', true)->where('m.is_active', true)
                ->exists()) {
            throw new AccessDeniedHttpException();
        }
    }

    private function download(Request $request, FilesDrivePrincipal $actor, ReadDrivePageRepository $pages): Response
    {
        $node = $request->route('node');
        $revision = $request->route('revision');
        if ($request->query() !== [] || $request->getContent() !== '' || !is_string($node)
            || !ReadDrivePageInput::uuid($node)) {
            throw new NotFoundHttpException();
        }
        $allowed = $request->routeIs('vaulter.v1.files.revisions.download')
            ? is_string($revision) && ReadDrivePageInput::uuid($revision) && $actor->mayDownloadRevision($node, $revision)
            : $revision === null && $actor->mayDownloadCurrentNode($node);
        if (!$allowed) {
            throw new NotFoundHttpException();
        }
        try {
            $drive = $pages->driveOf($actor, $node);
            $blob = $pages->runForDrive($actor, $drive, function (Connection $db) use ($actor, $node, $drive, $pages, $request, $revision) {
                $query = $pages->candidates($db, $actor, $drive)->where('n.id', $node);
                $pages->published($query);
                if (!$query->exists() || $pages->resources($db, $actor, [$node], $request) === []) {
                    throw new NotFoundHttpException();
                }

                $downloads = $this->app->make(VaulterDownloadRepository::class);

                return $revision === null
                    ? $downloads->authorizeCurrent($actor, $node)['blob']
                    : $downloads->authorizeRevision($actor, $node, $revision)['blob'];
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

        return new DetachedVaultDownload($request, $actor, $node, $blob, $revision);
    }

    /** Enable the write-capable driver only in a host with signed Projects admission. */
    public static function registerProjectAdmission(Application $app): void
    {
        $app->scoped(ReadProjectWriteScopeClient::class);
        $app->bind(CrmEntityDriveProfile::class, static fn () => new CrmEntityDriveProfile('crm_bound'));
    }

    public static function register(Application $app): void
    {
        // Laravel renders controller exceptions before the route middleware unwinds.
        // Project only expected Vaulter refusals for the admitted owner request.
        $configureHandler = static function (ExceptionHandler $handler) use ($app): void {
            if (!$handler instanceof Handler) {
                return;
            }
            $handler->map(ProblemException::class, static function (ProblemException $failure) use ($app) {
                $request = $app->bound('request') ? $app->make('request') : null;
                $status = $failure->httpStatus();
                if ($request instanceof Request && $request->routeIs('vaulter.v1.*')
                    && $request->attributes->get(FilesDrivePrincipal::class) instanceof FilesDrivePrincipal
                    && $status >= 400 && $status < 500) {
                    return DocumentVaultProblems::fromCode($failure->problemCode(), $status);
                }

                return $failure;
            });
        };
        $app->afterResolving(ExceptionHandler::class, $configureHandler);
        if ($app->resolved(ExceptionHandler::class)) {
            $configureHandler($app->make(ExceptionHandler::class));
        }
        $config = $app->make('config');
        $defaultGuard = (string) $config->get('auth.defaults.guard', 'web');
        $config->set("auth.guards.{$defaultGuard}.driver", 'files_drive');
        $registerGuard = static function (object $auth): void {
            $auth->viaRequest('files_drive', static function (Request $request): ?FilesDrivePrincipal {
                $principal = $request->attributes->get(FilesDrivePrincipal::class);
                $scope = $request->attributes->get(ScopeContext::class);

                return $principal instanceof FilesDrivePrincipal && $scope instanceof ScopeContext
                    && $scope === $principal->scope && $principal->can($principal->capability) ? $principal : null;
            });
        };
        $app->afterResolving('auth', $registerGuard);
        if ($app->resolved('auth')) {
            $registerGuard($app->make('auth'));
        }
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
        $app->bind(FlexCrmNodeDeletionGuard::class, static fn (Application $app): FlexCrmNodeDeletionGuard => new FlexCrmNodeDeletionGuard(
            $app->make(PgLegalHoldRepository::class),
            $app->make(DrivePurgeUploadGuard::class),
        ));
        $app->bind(NodeDeletionGuard::class, FlexCrmNodeDeletionGuard::class);
        $app->bind(VaultDeletionGuard::class, FlexCrmNodeDeletionGuard::class);
        $app->when(SelectRevisionAction::class)->needs('$protectedProfiles')->give(ScopeVaulterDeletion::PROFILES);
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
