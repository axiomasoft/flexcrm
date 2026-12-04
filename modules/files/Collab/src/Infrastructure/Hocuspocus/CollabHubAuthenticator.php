<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Infrastructure\Hocuspocus;

use Closure;
use FlexCrm\Modules\Collab\Domain\Problems\CollabProblems;
use FlexCrm\Modules\Collab\Domain\Revocation\FourVector;

/**
 * Hocuspocus v4 (`vaulter-collab-hub`) `onAuthenticate` authenticator and `strict_profile` guard (`E8.2`).
 */
final readonly class CollabHubAuthenticator
{
    public const string ROOM_NAME_PATTERN = '/\A[A-Za-z0-9_-]{24,256}\z/';
    public const int BROWSER_CLIENT_ID_MIN = 0;
    public const int BROWSER_CLIENT_ID_MAX = 4_294_967_295; // 2^32 - 1
    public const int SERVER_CLIENT_ID_BASE = 8_589_934_592; // 1 << 33

    /**
     * @param ?Closure(): int $redisMonotonicSeq
     * @param ?Closure(string, string, string): FourVector $currentVectorResolver
     */
    public function __construct(
        private ?Closure $redisMonotonicSeq = null,
        private ?Closure $currentVectorResolver = null,
    ) {}

    /**
     * Authenticates a Hocuspocus v4 `onAuthenticate` connection request.
     *
     * @param array<string, mixed> $claims
     */
    #[\NoDiscard]
    public function onAuthenticate(array $claims): CollabAuthenticatedSession
    {
        $roomName = (string) ($claims['room_name'] ?? $claims['documentName'] ?? '');
        if (preg_match(self::ROOM_NAME_PATTERN, $roomName) !== 1) {
            throw CollabProblems::fromCode(
                'invalid_room_name',
                403,
                detail: 'Hocuspocus room name must match /^[A-Za-z0-9_-]{24,256}$/.',
            );
        }

        $strictProfile = (bool) ($claims['strict_profile'] ?? true);
        if (! $strictProfile) {
            throw CollabProblems::fromCode(
                'strict_profile_required',
                403,
                detail: 'Hocuspocus vaulter-collab-hub requires strict_profile = true.',
            );
        }

        $companyId = (string) ($claims['company_id'] ?? '');
        $driveId = (string) ($claims['drive_id'] ?? '');
        $nodeId = (string) ($claims['node_id'] ?? '');

        try {
            $claimedPv = FourVector::fromClaim($claims['pv'] ?? null);
        } catch (\InvalidArgumentException) {
            throw CollabProblems::fromCode('invalid_permission_vector', 403, detail: 'A complete 4-vector pv claim is required.');
        }

        if ($this->currentVectorResolver !== null) {
            $currentPv = ($this->currentVectorResolver)($companyId, $driveId, $nodeId);
            if ($claimedPv->toArray() !== $currentPv->toArray()) {
                throw CollabProblems::fromCode(
                    'stale_permission_version',
                    409,
                    detail: 'STALE_PERMISSION_VERSION: 4-vector pv mismatch on onAuthenticate.',
                );
            }
        }

        $clientKind = strtolower((string) ($claims['client_kind'] ?? 'browser'));
        if ($clientKind === 'server') {
            $clientId = isset($claims['client_id'])
                ? $this->validateServerClientId((int) $claims['client_id'])
                : $this->allocateServerClientId();
        } else {
            $clientId = $this->validateBrowserClientId($claims['client_id'] ?? null);
        }

        $ability = strtolower((string) ($claims['ability'] ?? 'read'));
        $legalHoldActive = (bool) ($claims['legal_hold_active'] ?? false);
        $readOnly = $legalHoldActive || ! in_array($ability, ['write', 'edit', 'admin'], true);

        return new CollabAuthenticatedSession(
            roomName: $roomName,
            companyId: $companyId,
            driveId: $driveId,
            nodeId: $nodeId,
            clientKind: $clientKind,
            clientId: $clientId,
            strictProfile: true,
            readOnly: $readOnly,
            legalHoldActive: $legalHoldActive,
            canCompact: ! $readOnly,
            canDeleteVersions: ! $readOnly,
            pv: $claimedPv,
        );
    }

    public function validateBrowserClientId(mixed $clientId): int
    {
        if (! is_int($clientId) || $clientId < self::BROWSER_CLIENT_ID_MIN || $clientId > self::BROWSER_CLIENT_ID_MAX) {
            throw CollabProblems::fromCode(
                'invalid_client_id',
                422,
                detail: 'Browser clientID under strict_profile must be within [0 .. 2^32 - 1].',
            );
        }

        return $clientId;
    }

    #[\NoDiscard]
    public function allocateServerClientId(?int $monotonicSeq = null): int
    {
        $seq = $monotonicSeq ?? ($this->redisMonotonicSeq !== null ? ($this->redisMonotonicSeq)() : 1);
        if ($seq < 1) {
            throw CollabProblems::fromCode('invalid_client_id', 422, detail: 'Server clientID monotonic sequence must be >= 1.');
        }

        return self::SERVER_CLIENT_ID_BASE + $seq;
    }

    public function validateServerClientId(int $clientId): int
    {
        if ($clientId < self::SERVER_CLIENT_ID_BASE) {
            throw CollabProblems::fromCode(
                'invalid_client_id',
                422,
                detail: 'Server clientID under strict_profile must be >= (1 << 33).',
            );
        }

        return $clientId;
    }

    public function assertMutationAllowed(CollabAuthenticatedSession $session, string $operation = 'mutate'): void
    {
        if ($session->legalHoldActive) {
            throw CollabProblems::fromCode(
                'blocked_by_legal_hold',
                423,
                detail: sprintf('Active LegalHold forbids "%s" and enforces readOnly = true.', $operation),
            );
        }

        if ($session->readOnly) {
            throw CollabProblems::fromCode(
                'read_only_session',
                403,
                detail: sprintf('Read-only session forbids "%s" (compaction and version deletion disabled).', $operation),
            );
        }
    }
}

final readonly class CollabAuthenticatedSession
{
    public function __construct(
        public string $roomName,
        public string $companyId,
        public string $driveId,
        public string $nodeId,
        public string $clientKind,
        public int $clientId,
        public bool $strictProfile,
        public bool $readOnly,
        public bool $legalHoldActive,
        public bool $canCompact,
        public bool $canDeleteVersions,
        public FourVector $pv,
    ) {}
}
