<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Infrastructure\Repositories;

use DateTimeImmutable;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\PersonalAccessTokenRepositoryPort;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\Identity;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\IdentityDatabase;
use Illuminate\Support\Carbon;

final readonly class PostgresPersonalAccessTokenRepository implements PersonalAccessTokenRepositoryPort
{
    public function __construct(private IdentityDatabase $database) {}

    public function insertToken(array $attributes): void
    {
        $this->database->connection()->table('identity.cp_identities_pat')->insert(
            ['tokenable_type' => Identity::class] + $attributes,
        );
    }

    public function listByIdentityAndAccount(string $identity, string $account, int $limit = 200): array
    {
        $rows = $this->database->connection()
            ->table('identity.cp_identities_pat')
            ->where('tokenable_id', $identity)
            ->where('account_id', $account)
            ->orderBy('id')
            ->limit($limit)
            ->get([
                'id as token_id',
                'name',
                'principal_type',
                'account_id',
                'company_id',
                'active_role_id',
                'abilities',
                'expires_at',
                'revoked_at',
                'last_used_at',
            ]);

        return $rows->map(static function (object $row): array {
            $result = (array) $row;
            $result['abilities'] = json_decode((string) $row->abilities, true, flags: JSON_THROW_ON_ERROR);
            foreach (['expires_at', 'revoked_at', 'last_used_at'] as $field) {
                $result[$field] = $result[$field] === null ? null : Carbon::parse($result[$field])->toIso8601String();
            }

            return $result;
        })->all();
    }

    public function findActiveToken(string $tokenId, string $identity, string $account, DateTimeImmutable $now): ?object
    {
        return $this->database->connection()
            ->table('identity.cp_identities_pat')
            ->where('id', $tokenId)
            ->where('tokenable_id', $identity)
            ->where('account_id', $account)
            ->whereNull('revoked_at')
            ->where('expires_at', '>', $now)
            ->first();
    }

    public function hasLiveToken(
        string $tokenId,
        string $identity,
        string $account,
        string $company,
        string $role,
        int $issuedAccountEpoch,
        DateTimeImmutable $now,
    ): bool {
        return $this->database->connection()
            ->table('identity.cp_identities_pat')
            ->where([
                'id' => $tokenId,
                'tokenable_id' => $identity,
                'account_id' => $account,
                'company_id' => $company,
                'active_role_id' => $role,
                'issued_account_epoch' => $issuedAccountEpoch,
            ])
            ->whereNull('revoked_at')
            ->where('expires_at', '>', $now)
            ->exists();
    }

    public function markRevoked(string $tokenId, string $identity, string $account, DateTimeImmutable $revokedAt): bool
    {
        return $this->database->connection()
            ->table('identity.cp_identities_pat')
            ->where('id', $tokenId)
            ->where('tokenable_id', $identity)
            ->where('account_id', $account)
            ->whereNull('revoked_at')
            ->update(['revoked_at' => $revokedAt]) === 1;
    }
}
