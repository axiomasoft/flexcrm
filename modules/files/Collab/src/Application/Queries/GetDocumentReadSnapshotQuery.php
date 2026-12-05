<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Application\Queries;

use Closure;
use FlexCrm\Modules\Collab\Domain\Problems\CollabProblems;
use FlexCrm\Modules\Collab\Domain\Revocation\PermissionScope;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * Wire #10 (`files.documents.get_read_snapshot`) — fetches an authorized snapshot from `vaulter-collab-hub`
 * outside write DB transactions, enforces 4-Vector Fence + FLS, and issues an AEAD `read_token` (TTL <= 900s).
 */
#[Operation(
    id: 'files.documents.get_read_snapshot',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    summary: 'Read a document snapshot from vaulter-collab-hub with AEAD read_token (TTL <= 900s).',
)]
#[ExposeWire(
    path: '/internal/v1/files/documents/get-read-snapshot',
    allowedCallers: ['ai', 'crm'],
    mutation: false,
)]
#[RequiresPermission('collab.document.view')]
#[RequiresEntitlement(appSlot: 'addon:collab')]
final readonly class GetDocumentReadSnapshotQuery
{
    public const int MAX_READ_TOKEN_TTL_SECONDS = 900;
    public const int MAX_EXCERPT_BYTES = 16_384;
    public const int MAX_LIMIT = 20;

    /**
     * @param Closure(string, string, string, ?string, int, OperationContext): ?array<string, mixed> $hubSnapshotFetcher
     * @param ?Closure(): int $clockSeconds
     * @param ?Closure(): bool $isTransactionOpen
     */
    public function __construct(
        private Closure $hubSnapshotFetcher,
        private string $aeadKey = '',
        private ?Closure $isTransactionOpen = null,
        private ?Closure $clockSeconds = null,
    ) {}

    #[\NoDiscard]
    public function execute(GetDocumentReadSnapshotInput $input, OperationContext $ctx): GetDocumentReadSnapshotOutput
    {
        if ($this->isTransactionOpen !== null && ($this->isTransactionOpen)()) {
            throw CollabProblems::fromCode('transaction_active_during_io', 503, retryable: true, detail: 'S04 violation: hub snapshot RPC requires zero open DB transactions.');
        }

        if (! PermissionScope::isUuid($input->nodeId)) {
            throw CollabProblems::fromCode('validation_failed', 422, detail: 'Valid node_id UUID is required.');
        }

        if ($input->limit < 1 || $input->limit > self::MAX_LIMIT) {
            throw CollabProblems::fromCode('validation_failed', 422, detail: sprintf('Snapshot limit must be between 1 and %d.', self::MAX_LIMIT));
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw CollabProblems::fromCode('scope_required', 403);
        $snapshot = ($this->hubSnapshotFetcher)(
            $ctx->accountId->value,
            $companyId,
            strtolower($input->nodeId),
            $input->cursor,
            $input->limit,
            $ctx,
        );

        if ($snapshot === null) {
            throw CollabProblems::fromCode('document_not_found', 404, detail: 'Collaborative document not found.');
        }

        if (($snapshot['access_denied'] ?? false) === true) {
            throw CollabProblems::fromCode('access_denied', 403, detail: 'Actor lacks read access to collaborative document.');
        }

        $snapshotCompany = is_string($snapshot['company_id'] ?? null) ? strtolower($snapshot['company_id']) : '';
        if (! PermissionScope::isUuid($snapshotCompany) || $snapshotCompany !== strtolower($companyId)) {
            throw CollabProblems::fromCode('scope_required', 403, detail: 'Document snapshot load requires a company proof bound to the active company.');
        }

        if (($snapshot['cursor_out_of_range'] ?? false) === true) {
            throw CollabProblems::fromCode('cursor_out_of_range', 416, detail: 'Requested snapshot cursor is out of range.');
        }

        $excerpt = mb_strcut((string) ($snapshot['excerpt'] ?? ''), 0, self::MAX_EXCERPT_BYTES, 'UTF-8');
        $revisionId = (string) ($snapshot['revision_id'] ?? '00000000-0000-7000-8000-000000000001');
        $ttl = min(self::MAX_READ_TOKEN_TTL_SECONDS, max(1, (int) ($snapshot['ttl_seconds'] ?? self::MAX_READ_TOKEN_TTL_SECONDS)));
        $now = $this->clockSeconds !== null ? ($this->clockSeconds)() : time();

        $token = self::sealReadToken(
            key: self::resolveAeadKey($this->aeadKey),
            accountId: $ctx->accountId->value,
            companyId: $companyId,
            actorUserId: $ctx->actorUserId->value,
            nodeId: strtolower($input->nodeId),
            revisionId: $revisionId,
            issuedAt: $now,
            ttlSeconds: $ttl,
            pvDigest: (string) ($snapshot['pv_digest'] ?? 'v1'),
        );

        return new GetDocumentReadSnapshotOutput(
            excerpt: $excerpt,
            readToken: $token,
            expiresAt: gmdate('Y-m-d\TH:i:s\Z', $now + $ttl),
            revisionId: $revisionId,
        );
    }

    public static function sealReadToken(
        string $key,
        string $accountId,
        string $companyId,
        string $actorUserId,
        string $nodeId,
        string $revisionId,
        int $issuedAt,
        int $ttlSeconds = self::MAX_READ_TOKEN_TTL_SECONDS,
        string $pvDigest = 'v1',
    ): string {
        if ($ttlSeconds < 1 || $ttlSeconds > self::MAX_READ_TOKEN_TTL_SECONDS) {
            throw CollabProblems::fromCode('invalid_read_token_ttl', 422, detail: 'AEAD read_token TTL must be strictly <= 900 seconds.');
        }

        $claims = json_encode([
            'v' => 1,
            'acc' => strtolower($accountId),
            'cmp' => strtolower($companyId),
            'act' => strtolower($actorUserId),
            'nod' => strtolower($nodeId),
            'rev' => $revisionId,
            'pvd' => $pvDigest,
            'iat' => $issuedAt,
            'exp' => $issuedAt + $ttlSeconds,
        ], JSON_THROW_ON_ERROR);

        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $aad = strtolower($accountId).'|'.strtolower($companyId).'|'.strtolower($nodeId);
        $cipher = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($claims, $aad, $nonce, self::resolveAeadKey($key));

        return rtrim(strtr(base64_encode($nonce.$cipher), '+/', '-_'), '=');
    }

    /**
     * @return array{acc: string, cmp: string, act: string, nod: string, rev: string, pvd: string, iat: int, exp: int}
     */
    #[\NoDiscard]
    public static function verifyReadToken(
        string $token,
        string $key,
        OperationContext $ctx,
        string $nodeId,
        int $now,
    ): array {
        $resolvedKey = self::resolveAeadKey($key);
        $companyId = $ctx->activeCompanyId?->value ?? throw CollabProblems::fromCode('scope_required', 403);
        $raw = base64_decode(strtr($token, '-_', '+/'), true);
        $nonceLen = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
        if ($raw === false || strlen($raw) <= $nonceLen) {
            throw CollabProblems::fromCode('invalid_read_token', 401, detail: 'Malformed AEAD read_token.');
        }

        $nonce = substr($raw, 0, $nonceLen);
        $cipher = substr($raw, $nonceLen);
        $aad = strtolower($ctx->accountId->value).'|'.strtolower($companyId).'|'.strtolower($nodeId);
        $plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt($cipher, $aad, $nonce, $resolvedKey);
        if ($plain === false) {
            throw CollabProblems::fromCode('invalid_read_token', 401, detail: 'AEAD read_token authentication failed.');
        }

        try {
            $claims = json_decode($plain, true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw CollabProblems::fromCode('invalid_read_token', 401, detail: 'Corrupted AEAD read_token claims.');
        }

        if (! is_array($claims)
            || ($claims['acc'] ?? null) !== strtolower($ctx->accountId->value)
            || ($claims['cmp'] ?? null) !== strtolower($companyId)
            || ($claims['act'] ?? null) !== strtolower($ctx->actorUserId->value)
            || ($claims['nod'] ?? null) !== strtolower($nodeId)
            || ! is_int($claims['iat'] ?? null)
            || ! is_int($claims['exp'] ?? null)) {
            throw CollabProblems::fromCode('access_denied', 403, detail: 'AEAD read_token principal or resource binding mismatch.');
        }

        if (($claims['exp'] - $claims['iat']) > self::MAX_READ_TOKEN_TTL_SECONDS || $claims['exp'] <= $now) {
            throw CollabProblems::fromCode('read_token_expired', 401, detail: 'AEAD read_token has expired (> 900s).');
        }

        return $claims;
    }

    public static function resolveAeadKey(string $key): string
    {
        if (trim($key) === '') {
            throw CollabProblems::fromCode('aead_key_missing', 503, detail: 'AEAD read_token encryption key is not configured.');
        }

        if (strlen($key) === SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES) {
            return $key;
        }

        return hash('sha256', $key, true);
    }
}

final readonly class GetDocumentReadSnapshotInput
{
    public function __construct(
        public string $nodeId,
        public ?string $cursor = null,
        public int $limit = 20,
    ) {}
}

final readonly class GetDocumentReadSnapshotOutput
{
    public function __construct(
        public string $excerpt,
        public string $readToken,
        public string $expiresAt,
        public string $revisionId,
    ) {}
}
