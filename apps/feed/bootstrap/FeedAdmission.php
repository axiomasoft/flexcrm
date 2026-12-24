<?php

declare(strict_types=1);

namespace FlexCrm\Feed;

use Closure;
use FlexChassis\Kernel\Database\TransactionState;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexChassis\Runtime\Http\ContextRequestBoundaryMiddleware;
use FlexChassis\Runtime\Tenancy\CellAdmissionExchange;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\Feed\Application\Ports\FeedReadAdmission;
use FlexCrm\Modules\Feed\Domain\FeedAccess;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Tenant\Exceptions\Context\ContextDenied;
use Throwable;
use WeakReference;

final readonly class FeedAdmission
{
    private const string READ = 'feed.post.view';

    public function __construct(private Application $app, private JcsCanonicalizer $jcs) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->getRealMethod() !== 'GET' || $request->getPathInfo() !== '/api/v1/feed/posts'
            || !$request->headers->has('Authorization')) {
            return $next($request);
        }

        try {
            if ($this->app->bound(FeedReadAdmission::class) || $request->attributes->has(FeedAccess::class)) {
                throw new ContextDenied();
            }
            $proof = $this->admit($request);
        } catch (Throwable) {
            return ContextRequestBoundaryMiddleware::renderTenancyFailure(new ContextDenied(), $request, 'urn:flexcrm:error:');
        }

        try {
            $this->app->instance(FeedReadAdmission::class, $proof);
            $request->attributes->set(FeedAccess::class, $proof->access);

            return $next($request);
        } finally {
            $request->attributes->remove(FeedAccess::class);
            $this->app->forgetInstance(FeedReadAdmission::class);
        }
    }

    private function admit(Request $request): FeedAdmissionProof
    {
        $budget = WireDeadlineBudget::start(3000);
        foreach ($this->app->make('db')->getConnections() as $connection) {
            if (TransactionState::isOpen($connection)) {
                throw new ContextDenied();
            }
        }
        $tenant = FeedHttpTenantResolver::deployedBinding($this->app);
        $company = $request->header('FlexCrm-Company-Id');
        $role = $request->header('FlexCrm-Active-Role');
        if ($tenant === null || $tenant->resourceRef !== 'account:'.$tenant->accountId
            || $request->method() !== 'GET' || $request->headers->has('X-HTTP-Method-Override')
            || $request->getContent() !== ''
            || explode('?', $request->getRequestUri(), 2)[0] !== $request->getPathInfo()
            || count($request->headers->all('If-Match')) > 1 || count($request->headers->all('Idempotency-Key')) > 1
            || count($request->headers->all('Authorization')) !== 1
            || count($request->headers->all('FlexCrm-Company-Id')) !== 1
            || count($request->headers->all('FlexCrm-Active-Role')) !== 1
            || !UuidV7::isValid($company) || !UuidV7::isValid($role)
            || preg_match('/\ABearer ([a-zA-Z0-9._-]{1,16384})\z/', (string) $request->header('Authorization'), $auth) !== 1) {
            throw new ContextDenied();
        }

        $dir = $this->app['config']->get('feed.wire_key_directory');
        if (!is_string($dir) || $dir === '') {
            $dir = (string) (getenv('FEED_WIRE_KEY_DIR') ?: getenv('COMMS_WIRE_KEY_DIR') ?: '/run/secrets/feed/wire');
        }
        $fingerprint = CellAdmissionExchange::fingerprint($request);
        $exchange = new CellAdmissionExchange($this->jcs, 'flexcrm', 'FlexCrm-Admission-Sig', 'crm', 'company',
            getenv('FLEXCRM_CRM_WIRE_ORIGIN'), getenv('FLEXCRM_CRM_WIRE_CA'), $this->app->environment('local'));
        $proof = $exchange->verify($request, $tenant, 'feed', '/internal/v1/access/feed-admission', $dir, self::READ, $budget);
        $scope = new ScopeContext(
            gucPrefix: 'flexcrm', accountId: $tenant->accountId, incarnation: $tenant->incarnation,
            scopeId: $company, scopeMode: ScopeMode::Scoped, visibleScopeIds: [$company],
            actorId: $proof['actor_id'], activeRoleId: $role, searchPath: SchemaSearchPath::from(['feed', 'audit', 'integration', 'ext']),
            extensionGucs: ['feed.admission_permission' => self::READ],
            activeRoleSlug: $proof['active_role_slug'], scopeGucNoun: 'company', statementTimeoutMs: $budget->statementTimeoutMs(),
            binding: new TenantBindingExpectation($tenant->resourceRef, $tenant->incarnation, $tenant->recoveryGeneration),
        );

        return new FeedAdmissionProof(new FeedAccess($scope, [self::READ]), $proof['versions'], $this->app->make(TenantSqlGuard::class),
            WeakReference::create($request), $fingerprint, hash('sha256', $auth[0]), $proof['expires_ms'], $budget);
    }
}
