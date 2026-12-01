<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Infrastructure\Vaulter;

use RuntimeException;
use Vaulter\Collaboration\Configuration\CollaborationOptions;
use Vaulter\Collaboration\Security\SecretsInvariant;

final class CollaborationSecretsInvariant
{
    public static function assertValid(CollaborationOptions $options): void
    {
        $violation = new SecretsInvariant($options)->violation();
        if ($violation !== null || strlen($options->hubWebhookSecret()?->reveal() ?? '') < 32) {
            throw new RuntimeException('Collaboration requires distinct JWT keys and a webhook secret of at least 32 bytes each.');
        }
        if (!$options->strictProfile() || $options->mode() !== 'durable' || $options->hubTokenTtl() > 300
            || $options->controlTransport() !== 'redis' || $options->drainCacheStore() !== 'redis') {
            throw new RuntimeException('The Files collaboration profile must use strict, durable Redis control.');
        }
    }
}
