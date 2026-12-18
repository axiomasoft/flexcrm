<?php

declare(strict_types=1);

namespace FlexCrm\Messenger;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use PDO;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use WeakReference;

final readonly class MessengerAdmissionProof
{
    public function __construct(
        public MessengerAccess $access,
        private string $permission,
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

    public static function fingerprint(Request $request): array
    {
        $parts = [
            'method' => $request->getRealMethod(), 'path' => $request->getPathInfo(),
            'query_sha256' => hash('sha256', (string) $request->server->get('QUERY_STRING')),
            'body_sha256' => hash('sha256', $request->getContent()),
            'if_match_sha256' => hash('sha256', json_encode($request->headers->all('If-Match'), JSON_THROW_ON_ERROR)),
            'idempotency_key_sha256' => hash('sha256', json_encode($request->headers->all('Idempotency-Key'), JSON_THROW_ON_ERROR)),
        ];

        return $parts + ['request_sha256' => hash('sha256', implode("\n", $parts))];
    }

    private function current(): bool
    {
        $request = $this->request->get();

        return $this->budget->remainingMs() > 0 && $this->expiresMs > microtime(true) * 1000
            && $request?->attributes->get(MessengerAccess::class) === $this->access
            && $request->headers->all('FlexCrm-Company-Id') === [$this->access->companyId]
            && $request->headers->all('FlexCrm-Active-Role') === [$this->access->scope->activeRoleId]
            && count($request->headers->all('Authorization')) === 1
            && hash_equals($this->authorizationHash, hash('sha256', $request->header('Authorization')))
            && $request->method() === $request->getRealMethod()
            && self::fingerprint($request) === $this->fingerprint
            && $this->queryMatches($request);
    }

    private function queryMatches(Request $request): bool
    {
        parse_str((string) $request->server->get('QUERY_STRING'), $query);

        return $request->query->all() === $query;
    }

    /** Export only verified recipient context for a later owner recheck, never the bearer. */
    public function recipientReference(Connection $db, ScopeContext $scope): ?array
    {
        if ($this->permission !== 'notifications.inbox.view') {
            return null;
        }
        $this->assertCurrent($db, $scope);

        return $this->versions + [
            'role_id' => $scope->activeRoleId,
            'role_slug' => $scope->activeRoleSlug,
            'incarnation' => $scope->incarnation,
            'recovery_generation' => $scope->binding->recoveryGeneration,
        ];
    }

    public function assertCurrent(Connection $db, ScopeContext $scope): void
    {
        $pdo = $db->getRawPdo();
        if (!$this->current() || $scope !== $this->access->scope || !$pdo instanceof PDO || !$pdo->inTransaction()
            || $db->getName() !== 'pgsql' || $db->transactionLevel() < 1
            || !$this->guard->activeContextOrNull($db)?->matchesTransactionIdentity($scope)) {
            throw new AccessDeniedHttpException();
        }
        // Read the physical marker as messenger_runtime. The Access definer has no direct grant on it.
        $check = $pdo->prepare(<<<'SQL'
            SELECT access.verify_messenger_admission_v1(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, incarnation::text, recovery_generation::text)
              FROM public.tenant_binding
             WHERE singleton AND protocol = 'tenant.binding/1' AND owner_id = 'tenant-postgres'
               AND plane_kind = 'tenant_data' AND resource_ref = 'account:' || account_id::text AND account_id = ?
            SQL);
        $versions = $this->versions;
        if (!$check || !$check->execute([
            $scope->accountId, $scope->scopeId, $scope->actorId, $scope->activeRoleId,
            $versions['session_id'], $versions['assignment_id'], $versions['role_revision'], $versions['session_epoch'],
            $versions['access_epoch'], $versions['org_scope_epoch'], $versions['hierarchy_epoch'], $versions['policy_epoch'],
            $this->permission, $scope->accountId,
        ]) || $check->fetchColumn() !== true || !$this->current()) {
            throw new AccessDeniedHttpException();
        }
    }
}
