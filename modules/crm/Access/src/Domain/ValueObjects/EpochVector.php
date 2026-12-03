<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Domain\ValueObjects;

use InvalidArgumentException;

/**
 * Immutable 4-dimensional authorization epoch vector + AOT catalog hash prefix (`ADR-N16`, `S11`).
 *
 * Every epoch is strictly positive (`>= 1`); zero/missing epochs are rejected fail-closed.
 */
final readonly class EpochVector
{
    public const string CATALOG_HASH_PATTERN = '/\A[0-9a-f]{16}\z/';

    public function __construct(
        public int $revEpoch,
        public int $policyEpoch,
        public int $roleEpoch,
        public int $appSeatEpoch,
        public string $catalogHash = '0000000000000000',
    ) {
        if ($revEpoch < 1 || $policyEpoch < 1 || $roleEpoch < 1 || $appSeatEpoch < 1) {
            throw new InvalidArgumentException('All four authorization epochs (rev, policy, role, app_seat) must be >= 1.');
        }

        if (preg_match(self::CATALOG_HASH_PATTERN, $catalogHash) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'EpochVector catalogHash must be 16 lowercase hex chars, got "%s".',
                $catalogHash,
            ));
        }
    }

    public function equals(self $other): bool
    {
        return $this->revEpoch === $other->revEpoch
            && $this->policyEpoch === $other->policyEpoch
            && $this->roleEpoch === $other->roleEpoch
            && $this->appSeatEpoch === $other->appSeatEpoch
            && hash_equals($this->catalogHash, $other->catalogHash);
    }

    public function epochsMatch(self $other): bool
    {
        return $this->revEpoch === $other->revEpoch
            && $this->policyEpoch === $other->policyEpoch
            && $this->roleEpoch === $other->roleEpoch
            && $this->appSeatEpoch === $other->appSeatEpoch;
    }

    public function staleDimensionAgainst(self $actual): ?string
    {
        return match (true) {
            $this->revEpoch !== $actual->revEpoch => 'rev_epoch',
            $this->policyEpoch !== $actual->policyEpoch => 'policy_epoch',
            $this->roleEpoch !== $actual->roleEpoch => 'role_epoch',
            $this->appSeatEpoch !== $actual->appSeatEpoch => 'app_seat_epoch',
            !hash_equals($this->catalogHash, $actual->catalogHash) => 'catalog_hash',
            default => null,
        };
    }

    public function catalogRevisionString(): string
    {
        return sprintf('%d:%d:%s', $this->policyEpoch, $this->roleEpoch, $this->catalogHash);
    }

    /**
     * @return array{
     *     acc: string,
     *     cmp: string,
     *     role: string,
     *     rev: string,
     *     pol: string,
     *     rol: string,
     *     seat: string
     * }
     */
    public function toSaltDimensions(string $accountId, string $companyId, string $activeRoleId): array
    {
        return [
            'acc' => $accountId,
            'cmp' => $companyId,
            'role' => $activeRoleId,
            'rev' => (string) $this->revEpoch,
            'pol' => (string) $this->policyEpoch,
            'rol' => (string) $this->roleEpoch,
            'seat' => (string) $this->appSeatEpoch,
        ];
    }

    /**
     * @return array{
     *     rev_epoch: int,
     *     policy_epoch: int,
     *     role_epoch: int,
     *     app_seat_epoch: int,
     *     catalog_hash: string
     * }
     */
    public function toArray(): array
    {
        return [
            'rev_epoch' => $this->revEpoch,
            'policy_epoch' => $this->policyEpoch,
            'role_epoch' => $this->roleEpoch,
            'app_seat_epoch' => $this->appSeatEpoch,
            'catalog_hash' => $this->catalogHash,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            revEpoch: (int) ($data['rev_epoch'] ?? $data['rev'] ?? 0),
            policyEpoch: (int) ($data['policy_epoch'] ?? $data['pol'] ?? 0),
            roleEpoch: (int) ($data['role_epoch'] ?? $data['rol'] ?? 0),
            appSeatEpoch: (int) ($data['app_seat_epoch'] ?? $data['seat'] ?? 0),
            catalogHash: (string) ($data['catalog_hash'] ?? $data['cat'] ?? ''),
        );
    }
}
