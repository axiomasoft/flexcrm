<?php

declare(strict_types=1);

use Laravel\Fortify\Features;

return [
    'guard' => 'web',
    'passwords' => 'identities',
    'username' => 'email',
    'prefix' => 'api/v1/auth',
    'views' => false,
    'features' => class_exists(Features::class) ? [
        Features::resetPasswords(),
        Features::updatePasswords(),
        Features::twoFactorAuthentication(['confirm' => true, 'confirmPassword' => true]),
    ] : ['reset-passwords', 'update-passwords', 'two-factor-authentication'],
];
