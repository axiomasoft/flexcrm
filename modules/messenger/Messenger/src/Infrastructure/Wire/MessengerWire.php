<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Wire;

use FlexChassis\Wire\Signing\WireHeaderConfig;

final class MessengerWire
{
    public static function headers(): WireHeaderConfig
    {
        return new WireHeaderConfig(
            'FlexCrm',
            'messenger',
            ['central', 'crm', 'files', 'messenger', 'feed', 'ai'],
            'central',
            signatureSuffix: 'Context-Sig',
            scopeIdClaim: 'company_id',
            scopeModeClaim: 'company_mode',
        );
    }
}
