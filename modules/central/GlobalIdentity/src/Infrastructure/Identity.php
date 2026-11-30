<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Infrastructure;

use Illuminate\Foundation\Auth\User;
use Laravel\Sanctum\HasApiTokens;

final class Identity extends User
{
    use HasApiTokens;

    protected $connection = 'control_plane';
    protected $table = 'identity.cp_identities';
    protected $guarded = ['*'];
    protected $hidden = ['password_hash', 'mfa_secret', 'mfa_recovery_hashes'];
    public $incrementing = false;
    protected $keyType = 'string';

    public function getAuthPasswordName(): string
    {
        return 'password_hash';
    }

    public function getEmailForPasswordReset(): string
    {
        return $this->primary_email;
    }
}
