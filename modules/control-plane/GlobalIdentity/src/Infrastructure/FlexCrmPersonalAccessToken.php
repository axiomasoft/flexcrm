<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Infrastructure;

use Laravel\Sanctum\PersonalAccessToken;

final class FlexCrmPersonalAccessToken extends PersonalAccessToken
{
    protected $connection = 'control_plane';
    protected $table = 'identity.cp_identities_pat';
    protected $fillable = [];
    protected $guarded = ['*'];
    protected $keyType = 'string';
    public $incrementing = false;

    public static function findToken($token)
    {
        if (!is_string($token) || preg_match('/\Aflx_pat_[a-f0-9]{64}\z/', $token) !== 1) {
            return null;
        }

        return static::query()->where('token', hash('sha256', $token))->whereNull('revoked_at')->first();
    }
}
