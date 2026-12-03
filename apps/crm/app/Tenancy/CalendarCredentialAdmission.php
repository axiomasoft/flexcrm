<?php

declare(strict_types=1);

namespace App\Tenancy;

use Closure;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Calendar\Contracts\CalendarCredentialRouting;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Calendar\Domain\Problems\CalendarProblems;
use FlexCrm\Modules\Organization\Contracts\AccessProof;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgAccessProof;
use Illuminate\Contracts\Cache\Factory;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Tenant\Data\Context\ExtensionRef;
use Tenant\Data\Context\IsolationIdentity;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Context\Selection;
use Tenant\Data\Verification\BindingExpectation;
use Tenant\Exceptions\Context\ContextDenied;
use Tenant\Exceptions\Context\ContextUnavailable;

final readonly class CalendarCredentialAdmission implements CalendarCredentialRouting
{
    public function __construct(private Factory $cache, private Container $app) {}

    public function booking(string $token, ScopeContext $scope): void
    {
        $this->remember('booking', $token, $scope, '0');
    }

    public function dav(string $password, ScopeContext $scope): void
    {
        $proof = $this->app->make('request')->attributes->get(AccessProof::REQUEST_ATTRIBUTE);
        if (!$proof instanceof AccessProof || $proof->sessionKey() === null
            || $proof->accountId() !== $scope->accountId || $proof->companyId() !== $scope->scopeId
            || $proof->roleId() !== $scope->activeRoleId || $proof->actorId() !== $scope->actorId
            || !$proof->allows('cal.dav.use')) {
            throw CalendarProblems::denied();
        }
        $this->remember('dav', $password, $scope, (string) $proof->orgEpoch(), [
            'principalType' => $proof->principalType(), 'principalId' => $proof->principalId(),
            'accessEpoch' => $proof->accessEpoch(), 'policyEpoch' => $proof->policyEpoch(),
            'roleRevision' => $proof->roleRevision(), 'sessionEpoch' => $proof->sessionEpoch(),
            'sessionKey' => $proof->sessionKey(),
        ]);
    }

    public function handle(Request $request, Closure $next): Response
    {
        $path = $request->getPathInfo();
        if ($path === '/.well-known/caldav' && in_array($request->method(), ['GET', 'HEAD'], true)) {
            return new RedirectResponse('/caldav/', 301);
        }
        $booking = preg_match('~\A/api/v1/public/booking/([0-9a-f]{64})/(slots|hold|confirm)\z~', $path, $parts) === 1;
        $dav = $path === '/caldav' || str_starts_with($path, '/caldav/');
        if (!$booking && !$dav) {
            return $next($request);
        }

        $headers = ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer'];
        if ($dav && !$request->isSecure()) {
            return new Response(status: 403, headers: $headers);
        }
        $secret = $booking ? $parts[1] : $request->getPassword();
        $kind = $booking ? 'booking' : 'dav';

        try {
            $hint = is_string($secret) && preg_match('/\A[0-9a-f]{64}\z/', $secret) === 1
                ? $this->cache->store('central')->get(self::key($kind, $secret)) : null;
            if (!is_array($hint) || ($dav && $request->getUser() !== $hint['scope']['actorId'])) {
                throw new ContextDenied();
            }
            $selection = $this->selection($hint);
            if ($dav) {
                $request->attributes->set(AccessProof::REQUEST_ATTRIBUTE, self::davProof($hint));
            }
        } catch (ContextDenied) {
            return $dav ? new Response(status: 401, headers: $headers + ['WWW-Authenticate' => 'Basic realm="FlexCRM CalDAV"'])
                : new Response(status: 404, headers: $headers);
        } catch (ContextUnavailable) {
            return new Response(status: 503, headers: $headers);
        }

        $request->attributes->set(self::class, $selection);

        return $next($request);
    }

    private function remember(string $kind, string $secret, ScopeContext $scope, string $orgEpoch, array $proof = []): void
    {
        if ($scope->scopeId === null || $scope->actorId === null || $scope->activeRoleId === null || $scope->activeRoleSlug === null
            || !$this->cache->store('central')->forever(self::key($kind, $secret), [
                'account' => $scope->accountId, 'incarnation' => $scope->incarnation, 'proof' => $proof,
                'scope' => ['companyId' => $scope->scopeId, 'companyMode' => 'scoped', 'actorId' => $scope->actorId,
                    'activeRoleId' => $scope->activeRoleId, 'activeRoleSlug' => $scope->activeRoleSlug, 'orgEpoch' => $orgEpoch],
            ])) {
            throw CalendarProblems::fromCode('cal.unavailable', 503, 'Calendar credential routing is unavailable.');
        }
    }

    private function selection(array $hint): Selection
    {
        $account = $hint['account'];
        $route = $this->cache->store('central')->get('tenant-route:v1:'.$account);
        if (!is_array($route) || ($route['state'] ?? null) !== 'active'
            || !is_string($route['resource_ref'] ?? null) || !is_string($route['route_revision'] ?? null)
            || !is_string($route['incarnation'] ?? null)) {
            throw new ContextUnavailable();
        }
        if ($route['incarnation'] !== $hint['incarnation']) {
            throw new ContextDenied();
        }

        return Selection::tenant(
            new IsolationIdentity('account', $account), new ProfileRef('laravel-pg-database', 1),
            [new ExtensionRef(OrgScopeExtensionDecoder::TYPE, OrgScopeExtensionDecoder::VERSION, true, $hint['scope'])],
            new BindingExpectation($route['resource_ref'], $route['incarnation'], $route['route_revision']),
        );
    }

    private static function davProof(array $hint): AccessProof
    {
        $scope = $hint['scope'];
        $proof = $hint['proof'];

        return new OrgAccessProof($hint['account'], $scope['companyId'], $scope['actorId'], $scope['activeRoleId'],
            $proof['principalType'], $proof['principalId'], $proof['accessEpoch'], $proof['policyEpoch'],
            (int) $scope['orgEpoch'], ['cal.dav.use'], ['cal.dav.use'], $proof['sessionEpoch'], $proof['roleRevision'],
            $proof['sessionKey']);
    }

    private static function key(string $kind, string $secret): string
    {
        return 'calendar:credential:v1:'.$kind.':'.hash('sha256', $secret);
    }
}
