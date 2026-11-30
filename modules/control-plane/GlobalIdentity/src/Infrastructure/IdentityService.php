<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Infrastructure;

use FlexCrm\Modules\GlobalIdentity\Domain\IdentityProblem;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use SensitiveParameter;

final readonly class IdentityService
{
    public function __construct(private IdentityDatabase $database, private IdentityEvents $events) {}

    /** Called from the internal provisioning path. Contact details never resolve an existing identity. */
    public function create(string $email, string $name, ?string $phone, #[SensitiveParameter] ?string $password): string
    {
        try {
            return $this->database->connection()->table('identity.cp_identities')->insertGetId([
                'primary_email' => trim($email), 'full_name' => trim($name), 'phone' => $phone,
                'password_hash' => $password === null ? null : self::hash($password),
            ]);
        } catch (QueryException $error) {
            if (($error->errorInfo[0] ?? null) === '23505'
                && str_contains($error->errorInfo[2] ?? '', 'uq_cp_identities_email_active')) {
                throw new IdentityProblem('identity_email_exists', 409);
            }
            throw $error;
        }
    }

    public function active(Connection $db): Builder
    {
        return $db->table('identity.cp_identities')->where('status', 'active')->whereNull('deleted_at');
    }

    public function findByEmail(string $email): ?object
    {
        return $this->active($this->database->connection())->whereRaw('email_normalized = lower(btrim(?))', [$email])->first();
    }

    public function lock(Connection $db, string $identity): object
    {
        return $this->active($db)->where('id', $identity)->lockForUpdate()->first()
            ?? throw new IdentityProblem('unauthenticated', 401);
    }

    public function profile(string $identity): array
    {
        $row = $this->active($this->database->connection())->where('id', $identity)->first()
            ?? throw new IdentityProblem('unauthenticated', 401);

        return [
            'identity_id' => $row->id, 'profile_version' => (int) $row->profile_version,
            'full_name' => $row->full_name, 'email' => $row->primary_email, 'phone' => $row->phone,
            'locale' => $row->default_locale, 'timezone' => $row->timezone,
        ];
    }

    public function updateProfile(string $identity, array $changes): array
    {
        return $this->database->transaction(function (Connection $db) use ($identity, $changes): array {
            $this->lock($db, $identity);
            $fields = array_intersect_key($changes, array_flip(['full_name', 'phone', 'timezone']));
            if (array_key_exists('phone', $fields)) {
                $fields['phone_verified_at'] = null;
            }
            if (isset($changes['locale'])) {
                $fields['default_locale'] = $changes['locale'];
            }
            if ($fields !== []) {
                $this->active($db)->where('id', $identity)->increment('profile_version', 1, $fields + ['updated_at' => now()]);
                $version = (int) $this->active($db)->where('id', $identity)->value('profile_version');
                $this->events->append($db, 'identity.profile.synced', $identity, ['identity_id' => $identity, 'profile_version' => $version]);
            }

            return $this->profile($identity);
        });
    }

    public static function hash(#[SensitiveParameter] string $password): string
    {
        return password_hash($password, PASSWORD_ARGON2ID);
    }
}
