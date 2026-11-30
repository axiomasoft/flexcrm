<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Infrastructure;

use FlexChassis\Outbox\Intent\UuidV7;
use FlexCrm\Modules\GlobalIdentity\Domain\IdentityProblem;
use FlexCrm\Modules\GlobalIdentity\Domain\ResetToken;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Notification;
use SensitiveParameter;

final readonly class PasswordResets
{
    public function __construct(
        private IdentityDatabase $database,
        private IdentityService $identities,
        private RevocationService $revocations,
        private Encrypter $cipher,
    ) {}

    /** Identical synchronous work for all addresses. The queue contains encrypted, short-lived data. */
    public function request(string $email): void
    {
        $id = UuidV7::generate();
        $token = ResetToken::issue($id, $this->cipher->getKey());
        $this->database->connection()->table('identity.cp_identities_password_resets')->insert([
            'id' => $id, 'request_ciphertext' => $this->cipher->encrypt(['email' => $email, 'token' => $token]),
            'token_digest' => hash('sha256', $token), 'expires_at' => now()->addMinutes(30),
        ]);
    }

    public function deliverNext(): bool
    {
        $this->database->refuseInsideTransaction('password_reset_delivery_unavailable');
        $lease = UuidV7::generate();
        $job = $this->database->transaction(function (Connection $db) use ($lease): ?object {
            $jobs = $db->table('identity.cp_identities_password_resets');
            $job = $jobs->whereNull('sent_at')->where('expires_at', '>', now())
                ->where(static fn ($query) => $query->whereNull('lease_until')->orWhere('lease_until', '<=', now()))
                ->orderBy('created_at')->lock('FOR UPDATE SKIP LOCKED')->first();
            if ($job === null) {
                return null;
            }
            $payload = $this->cipher->decrypt($job->request_ciphertext);
            // A caller that lost a mail receipt can retry the same token. A new owner of the
            // address or a principal whose password has changed cannot inherit that token.
            $identity = $this->identities->active($db)->whereRaw('email_normalized = lower(btrim(?))', [$payload['email']])
                ->where('created_at', '<=', $job->created_at)
                ->where(static fn ($query) => $query->whereNull('password_changed_at')->orWhere('password_changed_at', '<', $job->created_at))
                ->first();
            if ($job->identity_id !== null && ($identity?->id !== $job->identity_id
                || (int) $identity->global_revocation_epoch !== (int) $job->issued_global_epoch)) {
                $identity = null;
            }
            $db->table('identity.cp_identities_password_resets')->where('id', $job->id)->update([
                'identity_id' => $identity?->id, 'issued_global_epoch' => $identity?->global_revocation_epoch,
                'lease_id' => $lease, 'lease_until' => now()->addMinutes(2),
            ]);

            return (object) ['id' => $job->id, 'identity' => $identity, 'token' => $payload['token']];
        });
        if ($job === null) {
            return false;
        }
        if ($job->identity !== null) {
            $user = (new Identity())->forceFill(['primary_email' => $job->identity->primary_email]);
            $mail = (new ResetPassword($job->token))->toMail($user);
            Notification::route('mail', $user->primary_email)->notify(new PasswordResetMail($mail));
        }
        $this->database->connection()->table('identity.cp_identities_password_resets')->where('id', $job->id)
            ->where('lease_id', $lease)->update(['sent_at' => now(), 'request_ciphertext' => '', 'lease_until' => null]);

        return true;
    }

    public function pruneExpired(): void
    {
        $this->database->connection()->table('identity.cp_identities_password_resets')->where('expires_at', '<=', now())->delete();
    }

    public function redeem(string $email, #[SensitiveParameter] string $token, #[SensitiveParameter] string $password): void
    {
        if (!ResetToken::authentic($token, $this->cipher->getAllKeys())) {
            throw self::invalid();
        }
        $hash = IdentityService::hash($password);
        $this->database->transaction(function (Connection $db) use ($email, $token, $hash): void {
            $current = $this->identities->active($db)->whereRaw('email_normalized = lower(btrim(?))', [$email])->lockForUpdate()->first();
            if ($current === null) {
                throw self::invalid();
            }
            $tokens = $db->table('identity.cp_identities_password_resets')->where('identity_id', $current->id);
            $row = (clone $tokens)->where('token_digest', hash('sha256', $token))
                ->where('issued_global_epoch', $current->global_revocation_epoch)->where('expires_at', '>', now())->first();
            if ($row === null) {
                throw self::invalid();
            }
            $this->replacePassword($db, $current->id, $hash, 'password_reset');
        });
    }

    public function change(string $identity, #[SensitiveParameter] string $current, #[SensitiveParameter] string $password): void
    {
        $hash = IdentityService::hash($password);
        $this->database->transaction(function (Connection $db) use ($identity, $current, $hash): void {
            $user = $this->identities->lock($db, $identity);
            if (!password_verify($current, $user->password_hash ?? '')) {
                throw new IdentityProblem('password_confirmation_required', 403);
            }
            $this->replacePassword($db, $identity, $hash, 'password_updated');
        });
    }

    private function replacePassword(Connection $db, string $identity, string $hash, string $reason): void
    {
        $this->identities->active($db)->where('id', $identity)->update([
            'password_hash' => $hash, 'password_changed_at' => $db->raw('pg_catalog.clock_timestamp()'), 'updated_at' => now(),
        ]);
        $db->table('identity.cp_identities_password_resets')->where('identity_id', $identity)->delete();
        $this->revocations->global($db, $identity, $reason);
    }

    private static function invalid(): IdentityProblem
    {
        return new IdentityProblem('invalid_reset_token', 422);
    }
}
