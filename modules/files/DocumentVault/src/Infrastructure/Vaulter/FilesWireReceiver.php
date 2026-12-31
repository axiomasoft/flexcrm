<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter;

use FlexCMS\Runtime\FileSecrets;
use FlexCMS\Runtime\Wire\MountedWireKeys;
use FlexCMS\Wire\Signing\WireHeaderConfig;
use FlexCMS\Wire\WireProtocol;
use Illuminate\Contracts\Container\Container;

/**
 * The Files cell verifies a Wire call twice: once at admission and again inside WireKernel.
 * Both steps must use this protocol or a company-claim request cannot survive both checks.
 */
final class FilesWireReceiver
{
    public static function protocol(Container $app, bool $requireReadReplayProtection = true): WireProtocol
    {
        return new WireProtocol(
            new WireHeaderConfig(
                'FlexCrm',
                'files',
                ['central', 'crm', 'files', 'messenger', 'feed', 'ai'],
                'central',
                signatureSuffix: 'Context-Sig',
                scopeIdClaim: 'company_id',
                scopeModeClaim: 'company_mode',
            ),
            new MountedWireKeys(new FileSecrets(self::keyDirectory($app))),
            requireReadReplayProtection: $requireReadReplayProtection,
        );
    }

    public static function keyDirectory(Container $app): string
    {
        $configured = $app->make('config')->get('files.wire_key_directory');
        if (is_string($configured) && $configured !== '') {
            return $configured;
        }
        $env = getenv('FILES_WIRE_KEY_DIR');

        return is_string($env) && $env !== '' ? $env : '/run/secrets/files/wire';
    }
}
