<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Actions;

use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Json\JcsDigest;
use FlexCrm\Modules\DocumentVault\Domain\Contracts\DriveRepository;
use FlexCrm\Modules\DocumentVault\Domain\Contracts\UploadSessionRepository;
use FlexCrm\Modules\DocumentVault\Domain\Guards\FlexCrmDrivePermissionGuard;
use FlexCrm\Modules\DocumentVault\Domain\Problems\DocumentVaultProblems;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * Creates a TUS 1.0.0 upload session (`Wire #6`, `files.uploads.create_session`).
 *
 * Strictly zero S3 or ClamAV I/O inside DB TX (`<= 4 ms`); enforces 5 GiB ceiling, MIME allowlist,
 * storage quota (`507 quota_exceeded`), and `chunk_size_bytes = 4_194_304` (4 MiB).
 */
#[Operation(
    id: 'files.uploads.create_session',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::NONE,
    summary: 'Create a 4 MiB chunked TUS 1.0.0 upload session (0 S3/ClamAV I/O).',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/files/uploads/sessions', successStatus: 201)]
// Sub-cell logical caller (verticals) maps to canonical macro-cell (crm) per ExposeWire::ALLOWED_CALLER_CELLS; 2h TTL enforced via SESSION_TTL_SECONDS (IdempotencyPolicy lacks a 2h case).
#[ExposeWire(
    path: '/internal/v1/files/uploads/create-session',
    allowedCallers: ['messenger', 'feed', 'crm', 'ai', 'files'],
    mutation: true,
)]
#[RequiresPermission('files.node.create')]
#[RequiresEntitlement(quotaKey: 'storage.active_bytes', appSlot: 'plan:base')]
final readonly class CreateUploadSessionAction
{
    public const int MAX_BYTES = 5_368_709_120;
    public const int CHUNK_SIZE_BYTES = 4_194_304;
    public const int SESSION_TTL_SECONDS = 7_200;
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';
    private const string SHA256_PATTERN = '/\A[0-9a-f]{64}\z/';

    /** @var list<string> */
    private const array BLOCKED_MIME_TYPES = [
        'application/x-msdownload',
        'application/x-executable',
        'application/x-dosexec',
        'application/x-sh',
        'application/x-csh',
        'text/x-shellscript',
    ];

    public function __construct(
        private UploadSessionRepository $sessions,
        private DriveRepository $drives,
        private FlexCrmDrivePermissionGuard $guard = new FlexCrmDrivePermissionGuard(),
        private JcsCanonicalizer $jcs = new JcsCanonicalizer(),
    ) {}

    #[\NoDiscard]
    public function execute(CreateUploadSessionInput $input, OperationContext $ctx): CreateUploadSessionOutput
    {
        if (preg_match(self::UUID_PATTERN, $input->driveId) !== 1) {
            throw DocumentVaultProblems::fromCode('validation_failed', 422, detail: 'Invalid driveId UUID.');
        }
        if ($input->parentId !== null && preg_match(self::UUID_PATTERN, $input->parentId) !== 1) {
            throw DocumentVaultProblems::fromCode('validation_failed', 422, detail: 'Invalid parentId UUID.');
        }
        if (trim($input->name) === '' || iconv_strlen($input->name, 'UTF-8') > 255) {
            throw DocumentVaultProblems::fromCode('validation_failed', 422, detail: 'File name must be 1..255 characters.');
        }
        if ($input->byteSize <= 0) {
            throw DocumentVaultProblems::fromCode('validation_failed', 422, detail: 'byteSize must be positive.');
        }
        if ($input->byteSize > self::MAX_BYTES) {
            throw DocumentVaultProblems::fromCode('payload_too_large', 413, detail: 'Upload size exceeds 5 GiB ceiling.');
        }
        if ($input->sha256 !== null && preg_match(self::SHA256_PATTERN, strtolower($input->sha256)) !== 1) {
            throw DocumentVaultProblems::fromCode('validation_failed', 422, detail: 'Invalid SHA-256 hex digest.');
        }

        $mime = strtolower(trim($input->mimeType));
        if (preg_match('/\A[a-z0-9!#$&^_.+-]+\/[a-z0-9!#$&^_.+-]+\z/', $mime) !== 1
            || in_array($mime, self::BLOCKED_MIME_TYPES, true)) {
            throw DocumentVaultProblems::fromCode('mime_not_allowed', 415, detail: sprintf('MIME type "%s" is not permitted.', $input->mimeType));
        }

        if ($input->quotaRemainingBytes !== null && $input->byteSize > $input->quotaRemainingBytes) {
            throw DocumentVaultProblems::fromCode('quota_exceeded', 507, detail: 'Storage quota exceeded.');
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw DocumentVaultProblems::fromCode('scope_required', 403);
        $drive = $this->drives->findById($ctx->accountId->value, $companyId, $input->driveId);
        if ($drive === null) {
            throw DocumentVaultProblems::fromCode('drive_not_found', 404);
        }
        $this->guard->assertCanWriteDrive($drive, $ctx);

        $callerService = $ctx->callerCell ?? $input->callerService;
        $clientUploadKey = $input->clientUploadKey !== '' ? $input->clientUploadKey : ($ctx->idempotencyKey ?? $ctx->operationId->value);

        $jcsKey = JcsDigest::ofCanonical($this->jcs->canonicalizeValue([
            'account_id' => $ctx->accountId->value,
            'caller_service' => $callerService,
            'client_upload_key' => $clientUploadKey,
            'byte_size' => $input->byteSize,
            'sha256' => $input->sha256 !== null ? strtolower($input->sha256) : null,
        ]))->value;

        $session = $this->sessions->createSession(
            accountId: $ctx->accountId->value,
            companyId: $companyId,
            driveId: $input->driveId,
            parentId: $input->parentId,
            name: trim($input->name),
            byteSize: $input->byteSize,
            mimeType: $mime,
            expectedSha256: $input->sha256 !== null ? strtolower($input->sha256) : null,
            callerService: $callerService,
            clientUploadKey: $clientUploadKey,
            actorUserId: $ctx->actorUserId->value,
            chunkSizeBytes: self::CHUNK_SIZE_BYTES,
            jcsDigest: $jcsKey,
            ttlSeconds: self::SESSION_TTL_SECONDS,
        );

        return new CreateUploadSessionOutput(
            uploadId: (string) $session['upload_id'],
            uploadToken: (string) $session['upload_token'],
            expiresAt: (string) $session['expires_at'],
            chunkSizeBytes: self::CHUNK_SIZE_BYTES,
            jcsDigest: $jcsKey,
        );
    }
}

final readonly class CreateUploadSessionInput
{
    public function __construct(
        public string $driveId,
        public int $byteSize,
        public string $name = 'upload.bin',
        public string $mimeType = 'application/octet-stream',
        public ?string $parentId = null,
        public ?string $sha256 = null,
        public string $callerService = 'files',
        public string $clientUploadKey = '',
        public ?int $quotaRemainingBytes = null,
    ) {}
}

final readonly class CreateUploadSessionOutput
{
    public function __construct(
        public string $uploadId,
        public string $uploadToken,
        public string $expiresAt,
        public int $chunkSizeBytes,
        public string $jcsDigest,
    ) {}
}
