<?php

declare(strict_types=1);

namespace FlexCrm\Feed;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Runtime\Tenancy\CellAdmissionExchange;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexCrm\Modules\Feed\Application\Ports\FeedReadAdmission;
use FlexCrm\Modules\Feed\Domain\FeedAccess;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use PDO;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use WeakReference;

final readonly class FeedAdmissionProof implements FeedReadAdmission
{
    public function __construct(
        public FeedAccess $access,
        private array $versions,
        private TenantSqlGuard $guard,
        private WeakReference $request,
        private array $fingerprint,
        private string $authorizationHash,
        private int $expiresMs,
        private WireDeadlineBudget $budget,
    ) {
        if (count($versions) !== 8 || !UuidV7::isValid($versions['session_id'] ?? '')
            || !UuidV7::isValid($versions['assignment_id'] ?? '')) {
            throw new AccessDeniedHttpException();
        }
        foreach (['role_revision', 'session_epoch', 'access_epoch', 'org_scope_epoch', 'hierarchy_epoch', 'policy_epoch'] as $name) {
            if (!is_int($versions[$name] ?? null) || $versions[$name] < 1) {
                throw new AccessDeniedHttpException();
            }
        }
    }

    private function current(): bool
    {
        $request = $this->request->get();

        return $this->budget->remainingMs() > 0 && $this->expiresMs > microtime(true) * 1000
            && $request?->attributes->get(FeedAccess::class) === $this->access
            && $request->headers->all('FlexCrm-Company-Id') === [$this->access->companyId()]
            && $request->headers->all('FlexCrm-Active-Role') === [$this->access->scope->activeRoleId]
            && count($request->headers->all('Authorization')) === 1
            && hash_equals($this->authorizationHash, hash('sha256', $request->header('Authorization')))
            && $request->method() === $request->getRealMethod()
            && CellAdmissionExchange::fingerprint($request) === $this->fingerprint
            && $this->queryMatches($request);
    }

    private function queryMatches(Request $request): bool
    {
        parse_str((string) $request->server->get('QUERY_STRING'), $query);

        return $request->query->all() === $query;
    }

    public function permits(FeedAccess $access, string $feature): bool
    {
        return $feature === 'soc.feed.enabled' && $access === $this->access && $this->current();
    }

    public function assertCurrent(Connection $db, ScopeContext $scope): void
    {
        $pdo = $db->getRawPdo();
        if (!$this->current() || $scope !== $this->access->scope || !$pdo instanceof PDO || !$pdo->inTransaction()
            || $db->getName() !== 'pgsql' || $db->transactionLevel() < 1
            || !$this->guard->activeContextOrNull($db)?->matchesTransactionIdentity($scope)) {
            throw new AccessDeniedHttpException();
        }
        $check = $pdo->prepare('SELECT access.verify_feed_surface_read_v1(?, ?, ?, ?, NULL, ?, ?, ?, ?, ?, ?, ?, ?)');
        $versions = $this->versions;
        if (!$check || !$check->execute([
            $scope->accountId, $scope->scopeId, $scope->actorId, $scope->activeRoleId,
            $versions['session_id'], $versions['assignment_id'], $versions['role_revision'], $versions['session_epoch'],
            $versions['access_epoch'], $versions['org_scope_epoch'], $versions['hierarchy_epoch'], $versions['policy_epoch'],
        ]) || $check->fetchColumn() !== true || !$this->current()) {
            throw new AccessDeniedHttpException();
        }
    }
}
