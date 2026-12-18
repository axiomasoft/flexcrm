<?php

declare(strict_types=1);

namespace FlexCrm\Files;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Connection;
use PDO;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use WeakReference;

final readonly class FilesDrivePrincipal implements Authenticatable, Authorizable
{
    public const string READ = 'office_files.company_drive.read';
    public const string PERSONAL = 'office_files.company_drive.personal_state';
    public const string WRITE = 'office_files.company_drive.write';

    public function __construct(
        public ScopeContext $scope,
        public array $versions,
        private TenantSqlGuard $guard,
        private WeakReference $request,
        private string $queryHash,
        private int $expiresMs,
        private WireDeadlineBudget $budget,
        public string $capability,
        private string $method,
        private string $path,
        private string $contentHash,
        private ?string $mutationHeaderHash = null,
        public ?int $seatPoolEpoch = null,
        private bool $canCreatePreview = false,
    ) {
        $legacy = $method === 'GET' && $path === '/api/v1/drives' && $capability === self::READ;
        if (($canCreatePreview && !FilesDriveAdmission::isCreatePreview($method, $path))
            || FilesDriveAdmission::capability($method, $path) !== $capability || count($versions) !== ($legacy ? 8 : 10) || !UuidV7::isValid($versions['session_id'] ?? '')
            || !UuidV7::isValid($versions['assignment_id'] ?? '')) {
            throw new AccessDeniedHttpException();
        }
        foreach (['role_revision', 'session_epoch', 'access_epoch', 'org_scope_epoch', 'hierarchy_epoch', 'policy_epoch'] as $name) {
            if (!is_int($versions[$name] ?? null) || $versions[$name] < 1) {
                throw new AccessDeniedHttpException();
            }
        }
        if (!$legacy && (($versions['org_epoch'] ?? null) !== max($versions['org_scope_epoch'], $versions['hierarchy_epoch'])
            || !is_string($versions['role_slug'] ?? null) || $versions['role_slug'] === ''
            || $scope->activeRoleSlug !== $versions['role_slug'])) {
            throw new AccessDeniedHttpException();
        }
        if (!$legacy) {
            foreach (['role_revision', 'policy_epoch', 'access_epoch', 'org_epoch'] as $name) {
                if (($scope->extensionGucs['flexcrm.'.$name] ?? null) !== (string) $versions[$name]) {
                    throw new AccessDeniedHttpException();
                }
            }
        }
    }

    public function can($abilities, $arguments = []): bool
    {
        $request = $this->request->get();

        return $abilities === $this->capability && $arguments === []
            && $this->budget->remainingMs() > 0 && $this->expiresMs > microtime(true) * 1000
            && $request?->attributes->get(self::class) === $this
            && $request->attributes->get(ScopeContext::class) === $this->scope
            && $request->getRealMethod() === $this->method && $request->getPathInfo() === $this->path
            && $request->method() === $this->method
            && (FilesDriveAdmission::isUpload($this->method, $this->path) && $this->method === 'PATCH'
                || hash('sha256', $request->getContent()) === $this->contentHash)
            && ($this->mutationHeaderHash === null || FilesDriveAdmission::mutationHeaderHash($request) === $this->mutationHeaderHash)
            && $request->header('FlexCrm-Company-Id') === $this->scope->scopeId
            && $request->header('FlexCrm-Active-Role') === $this->scope->activeRoleId
            && hash('sha256', (string) $request->server->get('QUERY_STRING')) === $this->queryHash;
    }

    /** Presentation hint only: never authorizes a mutation. */
    public function mayAdvertiseCreate(): bool
    {
        return $this->canCreatePreview && $this->can(self::READ);
    }

    public function mayDownloadCurrentNode(string $nodeId): bool
    {
        return $this->path === '/api/vaulter/v1/files/'.$nodeId.'/download' && $this->can(self::READ);
    }

    /** Must be called in OfficeFilesTransactionContext immediately before the protected read. */
    public function assertCurrent(Connection $db): void
    {
        $pdo = $db->getRawPdo();
        $active = $this->guard->activeContextOrNull($db);
        if (!$this->can($this->capability) || !$pdo instanceof PDO || !$pdo->inTransaction()
            || $db->getName() !== 'pgsql' || $db->transactionLevel() < 1
            || !$active?->matchesTransactionIdentity(OfficeFilesTransactionContext::forCompany($this->scope))) {
            throw new AccessDeniedHttpException();
        }
        $versions = $this->versions;
        $check = $pdo->prepare('SELECT access.verify_files_drive_read_v1(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        if (!$check || !$check->execute([
            $this->scope->accountId, $this->scope->scopeId, $this->scope->actorId, $this->scope->activeRoleId,
            $versions['session_id'], $versions['assignment_id'], $versions['role_revision'], $versions['session_epoch'],
            $versions['access_epoch'], $versions['org_scope_epoch'], $versions['hierarchy_epoch'], $versions['policy_epoch'],
        ]) || $check->fetchColumn() !== true || !$this->can($this->capability)) {
            throw new AccessDeniedHttpException();
        }
    }

    public function getAuthIdentifierName(): string { return 'id'; }
    public function getAuthIdentifier(): string { return $this->scope->actorId; }
    public function getAuthPasswordName(): string { return ''; }
    public function getAuthPassword(): string { return ''; }
    public function getRememberTokenName(): string { return ''; }
    public function getRememberToken(): ?string { return null; }
    public function setRememberToken($value): never { throw new AccessDeniedHttpException(); }
}
