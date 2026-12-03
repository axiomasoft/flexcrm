<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Infrastructure\Repositories;

use DateTimeImmutable;
use FlexCrm\Modules\Identity\Application\Ports\IdentityRepository;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Identity\Domain\Problems\IdentityProblems;
use FlexCrm\Modules\Identity\Infrastructure\IdentityDatabase;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;

final readonly class PostgresIdentityRepository implements IdentityRepository
{
    public function __construct(private IdentityDatabase $database) {}

    public function create(string $email, string $name, ?string $phone, ?string $passwordHash): string
    {
        try {
            return (string) $this->database->connection()->table('identity.cp_identities')->insertGetId([
                'primary_email' => $email,
                'full_name' => $name,
                'phone' => $phone,
                'password_hash' => $passwordHash,
            ]);
        } catch (QueryException $error) {
            if (($error->errorInfo[0] ?? null) === '23505'
                && str_contains((string) ($error->errorInfo[2] ?? ''), 'uq_cp_identities_email_active')) {
                throw IdentityProblems::forCode('identity_email_exists', 409);
            }
            throw $error;
        }
    }

    public function findActiveById(string $identity): ?object
    {
        return $this->active($this->database->connection())->where('id', $identity)->first();
    }

    public function findActiveByEmail(string $email): ?object
    {
        return $this->active($this->database->connection())
            ->whereRaw('email_normalized = lower(btrim(?))', [$email])
            ->first();
    }

    public function lockActiveById(string $identity): object
    {
        return $this->active($this->database->connection())->where('id', $identity)->lockForUpdate()->first()
            ?? throw IdentityProblems::forCode('unauthenticated', 401);
    }

    public function lockActiveByEmail(string $email): ?object
    {
        return $this->active($this->database->connection())
            ->whereRaw('email_normalized = lower(btrim(?))', [$email])
            ->lockForUpdate()
            ->first();
    }

    public function incrementProfileVersion(string $identity, array $fields, DateTimeImmutable $updatedAt): int
    {
        $db = $this->database->connection();
        $this->active($db)->where('id', $identity)->increment('profile_version', 1, $fields + ['updated_at' => $updatedAt]);

        return (int) $this->active($db)->where('id', $identity)->value('profile_version');
    }

    public function updatePassword(string $identity, string $passwordHash, DateTimeImmutable $updatedAt): void
    {
        $db = $this->database->connection();
        $this->active($db)->where('id', $identity)->update([
            'password_hash' => $passwordHash,
            'password_changed_at' => $db->raw('pg_catalog.clock_timestamp()'),
            'updated_at' => $updatedAt,
        ]);
    }

    public function incrementGlobalRevocationEpoch(string $identity): int
    {
        $row = $this->database->connection()->selectOne(
            'UPDATE identity.cp_identities SET global_revocation_epoch = global_revocation_epoch + 1 WHERE id = ? RETURNING global_revocation_epoch',
            [$identity],
            false,
        );
        if ($row === null || !isset($row->global_revocation_epoch)) {
            throw IdentityProblems::forCode('identity_proof_unavailable', 503);
        }

        return (int) $row->global_revocation_epoch;
    }

    public function hasActiveWithGlobalEpoch(string $identity, int $globalEpoch): bool
    {
        return $this->active($this->database->connection())
            ->where('id', $identity)
            ->where('global_revocation_epoch', $globalEpoch)
            ->exists();
    }

    public function active(Connection $db): Builder
    {
        return $db->table('identity.cp_identities')->where('status', 'active')->whereNull('deleted_at');
    }
}
