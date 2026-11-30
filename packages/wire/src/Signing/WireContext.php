<?php

declare(strict_types=1);

namespace FlexChassis\Wire\Signing;

use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Wire\WireError;

final readonly class WireContext
{
    public const string UUID_V7 = '/\A[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/';

    private function __construct(
        public string $accountId,
        public string $incarnation,
        public ?string $companyId,
        public ScopeMode $companyMode,
        public string $actorId,
        public ?string $activeRoleId,
        public ?string $activeRoleSlug,
        public int $roleRevision,
        public int $policyEpoch,
        public int $accessEpoch,
        public int $orgEpoch,
        public string $issuerCell,
        public string $audienceCell,
        public int $issuedAtUnixMs,
        public string $nonce,
        public int $hopCount,
    ) {}

    /** @param array<array-key, mixed> $claims */
    public static function fromClaims(
        array $claims,
        WireHeaderConfig $config,
        bool $accountLevel = false,
        bool $isResponse = false,
    ): self {
        if (count($claims) !== 16) {
            throw self::invalid();
        }
        $issuer = self::requiredString($claims, 'issuer_cell', '/\A[a-z][a-z0-9-]*\z/');
        $audience = self::requiredString($claims, 'audience_cell', '/\A[a-z][a-z0-9-]*\z/');
        if (!in_array($issuer, $config->cells, true) || !in_array($audience, $config->cells, true)) {
            throw self::invalid();
        }

        $companyId = self::nullableString($claims, 'company_id', self::UUID_V7);
        $roleId = self::nullableString($claims, 'active_role_id', self::UUID_V7);
        $roleSlug = self::nullableString($claims, 'active_role_slug', '/\A[a-z][a-z0-9_]{1,63}\z/');
        $accountLevelPeer = $isResponse ? $issuer === $config->controlPlaneCell : $audience === $config->controlPlaneCell;
        if (($companyId === null || $roleId === null || $roleSlug === null)
            && (!$accountLevel || !$accountLevelPeer)
        ) {
            throw self::invalid();
        }
        if (($roleId === null) !== ($roleSlug === null)) {
            throw self::invalid();
        }

        return new self(
            self::requiredString($claims, 'account_id', self::UUID_V7),
            self::requiredString($claims, 'incarnation', '/\A[A-Za-z0-9:._-]{1,128}\z/'),
            $companyId,
            ScopeMode::tryFrom(self::requiredString($claims, 'company_mode', '/\A[a-z_]+\z/')) ?? throw self::invalid(),
            self::requiredString($claims, 'actor_id', self::UUID_V7),
            $roleId,
            $roleSlug,
            self::integer($claims, 'role_revision'),
            self::integer($claims, 'policy_epoch', 1),
            self::integer($claims, 'access_epoch'),
            self::integer($claims, 'org_epoch'),
            $issuer,
            $audience,
            self::integer($claims, 'issued_at_unix_ms'),
            self::requiredString($claims, 'nonce', '/\A[0-9a-f]{16,32}\z/'),
            self::integer($claims, 'hop_count', 0, 2),
        );
    }

    /** @return array<string, int|string|null> */
    public function claims(): array
    {
        return [
            'account_id' => $this->accountId,
            'incarnation' => $this->incarnation,
            'company_id' => $this->companyId,
            'company_mode' => $this->companyMode->value,
            'actor_id' => $this->actorId,
            'active_role_id' => $this->activeRoleId,
            'active_role_slug' => $this->activeRoleSlug,
            'role_revision' => $this->roleRevision,
            'policy_epoch' => $this->policyEpoch,
            'access_epoch' => $this->accessEpoch,
            'org_epoch' => $this->orgEpoch,
            'issuer_cell' => $this->issuerCell,
            'audience_cell' => $this->audienceCell,
            'issued_at_unix_ms' => $this->issuedAtUnixMs,
            'nonce' => $this->nonce,
            'hop_count' => $this->hopCount,
        ];
    }

    /** @param array<array-key, mixed> $claims */
    private static function requiredString(array $claims, string $key, string $pattern): string
    {
        return self::nullableString($claims, $key, $pattern) ?? throw self::invalid();
    }

    /** @param array<array-key, mixed> $claims */
    private static function nullableString(array $claims, string $key, string $pattern): ?string
    {
        if (!array_key_exists($key, $claims)) {
            throw self::invalid();
        }
        $value = $claims[$key];
        if ($value !== null && (!is_string($value) || preg_match($pattern, $value) !== 1)) {
            throw self::invalid();
        }

        return $value;
    }

    /** @param array<array-key, mixed> $claims */
    private static function integer(array $claims, string $key, int $min = 0, int $max = 9_007_199_254_740_991): int
    {
        $value = $claims[$key] ?? null;
        if (!is_int($value) || $value < $min || $value > $max) {
            throw self::invalid();
        }

        return $value;
    }

    private static function invalid(): WireError
    {
        return new WireError('invalid_context', 401, 'Invalid Wire context claims.');
    }
}
