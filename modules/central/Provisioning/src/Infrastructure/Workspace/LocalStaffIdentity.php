<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Infrastructure\Workspace;

use Illuminate\Database\PostgresConnection;
use PDO;

/** Only used by the local Compose stack. Does not send email or attach existing identities. */
final readonly class LocalStaffIdentity
{
    private PostgresConnection $control;

    public function __construct()
    {
        abort_unless(app()->environment('local') && getenv('DEV_WORKSPACE_DB_PASSWORD'), 403);
        $pdo = new PDO('pgsql:host=postgres;port=5432;dbname=flexcrm_control;sslmode=require;connect_timeout=5',
            'cp_runtime', getenv('DEV_WORKSPACE_DB_PASSWORD'), [PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_PERSISTENT => false]);
        $this->control = new PostgresConnection($pdo);
    }

    public function prepare(string $id, string $name, string $email, #[\SensitiveParameter] string $password): void
    {
        $hash = password_hash($password, PASSWORD_ARGON2ID);
        $created = $this->control->table('identity.cp_identities')->insertOrIgnore([
            'id' => $id, 'primary_email' => $email, 'full_name' => $name, 'password_hash' => $hash,
            'status' => 'locked', 'default_locale' => 'ru', 'timezone' => 'Europe/Moscow', 'profile_version' => 1,
            'global_revocation_epoch' => 1, 'mfa_enabled' => false,
        ]);
        if (! $created) {
            $pending = $this->control->table('identity.cp_identities')->where('id', $id)
                ->where('email_normalized', $email)->whereIn('status', ['locked', 'active'])->whereNull('deleted_at')->first(['password_hash']);
            abort_unless($pending && password_verify($password, $pending->password_hash), 409);
        }
    }

    public function activate(string $id, string $account, string $company): void
    {
        $this->control->transaction(function () use ($id, $account, $company) {
            $status = $this->control->table('identity.cp_identities')->where('id', $id)->whereNull('deleted_at')->lockForUpdate()->value('status');
            if ($status === 'active') {
                abort_unless($this->control->table('identity.cp_identity_accounts')->where('identity_id', $id)
                    ->where('account_id', $account)->where('last_company_id', $company)->where('membership_status', 'active')->exists(), 409);

                return;
            }
            $changed = $this->control->table('identity.cp_identities')->where('id', $id)->where('status', 'locked')
                ->whereNull('deleted_at')->update(['status' => 'active', 'updated_at' => now()]);
            abort_unless($changed === 1, 409);
            $this->control->table('identity.cp_identity_accounts')->insert(['identity_id' => $id, 'account_id' => $account,
                'last_company_id' => $company, 'is_owner' => false, 'membership_status' => 'active']);
        });
    }
}
