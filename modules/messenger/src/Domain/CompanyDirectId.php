<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Domain;

use Ramsey\Uuid\Uuid;

final class CompanyDirectId
{
    public const string NS_FLEXCRM_COMPANY_DM = '69dff847-2e95-5e1a-ae82-7091deb75d48';

    public static function forParticipants(string $company, string $first, string $second): string
    {
        $participants = [strtolower($first), strtolower($second)];
        sort($participants, SORT_STRING);

        return Uuid::uuid5(self::NS_FLEXCRM_COMPANY_DM, strtolower($company).'|'.implode('|', $participants))->toString();
    }
}
