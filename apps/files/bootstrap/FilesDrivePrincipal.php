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
use Illuminate\Http\Request;
use Throwable;
use PDO;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use WeakReference;

final readonly class FilesDrivePrincipal implements Authenticatable, Authorizable
{
    public const string READ = 'office_files.company_drive.read';
    public const string PERSONAL = 'office_files.company_drive.personal_state';
    public const string WRITE = 'office_files.company_drive.write';
    public const string PUBLISH = 'office_files.company_drive.publish';
    public const array INSPECTOR_READ_HINTS = ['properties', 'access', 'activity', 'preview', 'grants', 'shares', 'revisions'];
    private const array INSPECTOR_WRITE_HINTS = ['move', 'copy', 'trash', 'revision_add', 'revision_restore', 'grant_add', 'grant_revoke', 'share_add', 'share_revoke'];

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
        private ?array $revisionUpload = null,
        private array $inspectorHintList = [],
        private bool $canCreateProjection = false,
        private ?string $pointerHeaders = null,
    ) {
        $legacy = $method === 'GET' && $path === '/api/v1/drives' && $capability === self::READ;
        if ((($pointerHeaders !== null) !== str_starts_with($path, '/internal/'))
            || ($canCreatePreview && !FilesDriveAdmission::isCreatePreview($method, $path))
            || ($canCreateProjection && ($canCreatePreview || !FilesDriveAdmission::isCreateProjection($method, $path)))
            || (($revisionUpload !== null) !== (FilesDriveAdmission::isRevisionUpload($method, $path) || FilesDriveAdmission::isDocxImport($method, $path)))
            || ($inspectorHintList !== [] && !FilesDriveAdmission::isInspector($method, $path))
            || !self::validInspectorHints($inspectorHintList)
            || (FilesDriveAdmission::capability($method, $path) !== $capability
                && !(FilesDriveAdmission::isDocumentToken($method, $path) && $capability === self::WRITE && $seatPoolEpoch !== null))
            || count($versions) !== ($legacy ? 8 : 10) || !UuidV7::isValid($versions['session_id'] ?? '')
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

        if (!$request instanceof Request) {
            return false;
        }
        try {
            FilesDriveAdmission::validateNewQuery($request, $this->method, $this->path);
            FilesDriveAdmission::validateNewBody($request, $this->method, $this->path);
        } catch (Throwable) {
            return false;
        }

        return $abilities === $this->capability && $arguments === []
            && $this->budget->remainingMs() > 0 && $this->expiresMs > microtime(true) * 1000
            && $request?->attributes->get(self::class) === $this
            && $request->attributes->get(ScopeContext::class) === $this->scope
            && $request->getRealMethod() === $this->method && $request->getPathInfo() === $this->path
            && $request->method() === $this->method
            && (FilesDriveAdmission::isUpload($this->method, $this->path) && $this->method === 'PATCH'
                || ($this->revisionUpload !== null ? $this->matchesRevision($request) : hash('sha256', $request->getContent()) === $this->contentHash))
            && ($this->mutationHeaderHash === null || FilesDriveAdmission::mutationHeaderHash($request) === $this->mutationHeaderHash)
            && ($this->pointerHeaders !== null
                ? FilesDriveAdmission::pointerHeaders($request) === $this->pointerHeaders
                : $request->header('FlexCrm-Company-Id') === $this->scope->scopeId
                    && $request->header('FlexCrm-Active-Role') === $this->scope->activeRoleId)
            && hash('sha256', (string) $request->server->get('QUERY_STRING')) === $this->queryHash;
    }

    /** Presentation hint only: never authorizes a mutation. */
    public function mayAdvertiseCreate(): bool
    {
        return $this->canCreatePreview && $this->can(self::READ);
    }

    /** Match the canonical node representation for this request, without granting a command. */
    public function mayProjectCreate(): bool
    {
        return $this->mayAdvertiseCreate()
            || (FilesDriveAdmission::isUpload($this->method, $this->path) && $this->can(self::WRITE))
            || (FilesDriveAdmission::isDocumentCreate($this->method, $this->path) && $this->can(self::WRITE))
            || ($this->canCreateProjection && FilesDriveAdmission::isCreateProjection($this->method, $this->path)
                && $this->can($this->capability));
    }

    public static function validInspectorHints(mixed $hints): bool
    {
        if (!is_array($hints) || !array_is_list($hints) || !array_all($hints, static fn ($hint): bool => is_string($hint))) {
            return false;
        }
        $order = array_merge(self::INSPECTOR_READ_HINTS, self::INSPECTOR_WRITE_HINTS);

        return array_values(array_intersect($order, $hints)) === $hints;
    }

    /** Presentation hints apply only to this admitted inspector read. */
    public function inspectorHints(): array
    {
        return FilesDriveAdmission::isInspector($this->method, $this->path) && $this->can(self::READ)
            ? $this->inspectorHintList : [];
    }

    public function hasInspectorWriteHints(): bool
    {
        return array_intersect($this->inspectorHints(), self::INSPECTOR_WRITE_HINTS) !== [];
    }

    public function mayDownloadCurrentNode(string $nodeId): bool
    {
        return $this->path === '/api/vaulter/v1/files/'.$nodeId.'/download' && $this->can(self::READ);
    }

    public function mayDownloadRevision(string $nodeId, string $revisionId): bool
    {
        return $this->path === '/api/vaulter/v1/files/'.$nodeId.'/revisions/'.$revisionId.'/download' && $this->can(self::READ);
    }

    public function mayUploadRevision(string $nodeId): bool
    {
        return $this->path === '/api/vaulter/v1/files/'.$nodeId.'/revisions'
            && $this->method === 'POST' && $this->revisionUpload !== null && $this->can(self::WRITE);
    }

    private function matchesRevision(Request $request): bool
    {
        $upload = $this->revisionUpload;
        $file = $upload['file'];
        if ($request->files->all() !== ['file' => $upload['raw_file']] || $request->allFiles() !== ['file' => $file] || $request->request->all() !== [] || $request->query() !== []
            || $file->getClientOriginalName() !== $upload['descriptor']['original_name']
            || $file->getClientMimeType() !== $upload['descriptor']['client_mime']
            || $this->contentHash !== $upload['digest'] || !is_resource($upload['source']) || !is_resource($upload['snapshot'])) {
            return false;
        }
        clearstatcache(true, $file->getPathname());
        $pathStat = @stat($file->getPathname());
        $sourceStat = fstat($upload['source']);
        foreach (['dev', 'ino', 'size', 'mtime', 'ctime'] as $key) {
            if (($pathStat[$key] ?? null) !== $upload['stat'][$key] || ($sourceStat[$key] ?? null) !== $upload['stat'][$key]) {
                return false;
            }
        }

        return true;
    }

    /** Before the owner transaction, verify both the original file and its private snapshot. */
    public function revisionUploadStream(Request $request): mixed
    {
        if ($this->request->get() !== $request || $this->revisionUpload === null || !$this->can(self::WRITE)) {
            throw new AccessDeniedHttpException();
        }
        $upload = $this->revisionUpload;
        foreach ([$upload['source'], $upload['snapshot']] as $stream) {
            $hash = hash_init('sha256');
            if (!rewind($stream) || hash_update_stream($hash, $stream) !== $upload['descriptor']['size']
                || hash_final($hash) !== $upload['descriptor']['sha256'] || !rewind($stream)) {
                throw new AccessDeniedHttpException();
            }
        }
        if (!$this->can(self::WRITE)) {
            throw new AccessDeniedHttpException();
        }

        return $upload['snapshot'];
    }

    /**
     * Metadata of the signed private snapshot returned by revisionUploadStream.
     * The owner must first call revisionUploadStream to verify the bytes before its transaction.
     *
     * @return array{sha256: string, size: int, original_name: string, client_mime: string}
     */
    public function revisionUploadFacts(Request $request): array
    {
        if ($this->request->get() !== $request || $this->revisionUpload === null
            || !FilesDriveAdmission::isRevisionUpload($this->method, $this->path) || !$this->can(self::WRITE)) {
            throw new AccessDeniedHttpException();
        }

        return $this->revisionUpload['descriptor'];
    }

    /** Verified immutable upload bytes for the streaming DOCX owner before any transaction. */
    public function docxImportBytes(): string
    {
        $request = $this->request->get();
        if (!$request instanceof Request || !FilesDriveAdmission::isDocxImport($this->method, $this->path)) {
            throw new AccessDeniedHttpException();
        }
        $stream = $this->revisionUploadStream($request);
        $bytes = stream_get_contents($stream);
        if (!is_string($bytes) || strlen($bytes) !== $this->revisionUpload['descriptor']['size']) {
            throw new AccessDeniedHttpException();
        }

        return $bytes;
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
