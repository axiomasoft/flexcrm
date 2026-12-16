<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Infrastructure\Repositories;

use DateTimeImmutable;
use FlexCrm\Modules\Identity\Application\Ports\RegistrationRepository;
use FlexCrm\Modules\Identity\Infrastructure\IdentityDatabase;
use Illuminate\Database\Query\Builder;
use SensitiveParameter;

final readonly class PostgresRegistrationRepository implements RegistrationRepository
{
    public function __construct(private IdentityDatabase $database) {}

    public function enqueue(string $id, string $tokenDigest, string $ciphertext, DateTimeImmutable $expiresAt): void
    {
        $this->challenges()->insert([
            'id' => $id,
            'token_digest' => $tokenDigest,
            'ciphertext' => $ciphertext,
            'expires_at' => $expiresAt,
        ]);
    }

    public function lockPendingDelivery(DateTimeImmutable $now): ?array
    {
        $row = $this->challenges()->whereNull('sent_at')->whereNull('consumed_at')->where('expires_at', '>', $now)
            ->where(static fn (Builder $expired): Builder => $expired->whereNull('lease_until')->orWhere('lease_until', '<=', $now))
            ->orderBy('created_at')->orderBy('id')->lock('FOR UPDATE SKIP LOCKED')->first(['id', 'ciphertext']);

        return $row === null ? null : ['id' => $row->id, 'ciphertext' => $row->ciphertext];
    }

    public function lease(string $id, string $lease, DateTimeImmutable $until): void
    {
        $this->challenges()->where('id', $id)->update(['lease_id' => $lease, 'lease_until' => $until]);
    }

    public function completeDelivery(string $id, string $lease, DateTimeImmutable $now, bool $discard): void
    {
        $completion = ['sent_at' => $now, 'lease_id' => null, 'lease_until' => null];
        if ($discard) {
            $completion += ['consumed_at' => $now, 'ciphertext' => null];
        }
        $this->challenges()->where('id', $id)->where('lease_id', $lease)->whereNull('consumed_at')->update($completion);
    }

    public function pruneExpired(DateTimeImmutable $now): void
    {
        $db = $this->database->connection();
        $expired = $db->table('identity.cp_registration_challenges')->select('id')->where('expires_at', '<=', $now)
            ->orderBy('expires_at')->limit(500)->lock('FOR UPDATE SKIP LOCKED');
        $db->table('identity.cp_registration_challenges')->whereIn('id', $expired)->delete();
    }

    public function lockUnredeemed(string $tokenDigest, DateTimeImmutable $now): ?array
    {
        $row = $this->challenges()->where('token_digest', $tokenDigest)->whereNull('consumed_at')->where('expires_at', '>', $now)
            ->lock('FOR UPDATE NOWAIT')->first(['id', 'ciphertext']);

        return $row === null ? null : ['id' => $row->id, 'ciphertext' => $row->ciphertext];
    }

    public function consume(string $id, DateTimeImmutable $now): void
    {
        $this->challenges()->where('id', $id)->update([
            'consumed_at' => $now,
            'ciphertext' => null,
            'lease_id' => null,
            'lease_until' => null,
        ]);
    }

    public function emailInUse(string $email): bool
    {
        return $this->database->connection()->table('identity.cp_identities')->whereNull('deleted_at')
            ->whereRaw('email_normalized = pg_catalog.lower(pg_catalog.btrim(?))', [$email])->exists();
    }

    public function createVerified(string $email, string $fullName, #[SensitiveParameter] string $passwordHash, DateTimeImmutable $now): bool
    {
        return $this->database->connection()->selectOne(<<<'SQL'
            INSERT INTO identity.cp_identities (primary_email, full_name, password_hash, email_verified_at)
            VALUES (?, ?, ?, ?)
            ON CONFLICT (email_normalized) WHERE deleted_at IS NULL DO NOTHING
            RETURNING id
            SQL, [$email, $fullName, $passwordHash, $now], false) !== null;
    }

    private function challenges(): Builder
    {
        return $this->database->connection()->table('identity.cp_registration_challenges')->useWritePdo();
    }
}
