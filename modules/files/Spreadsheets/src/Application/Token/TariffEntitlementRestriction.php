<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Application\Token;

use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexCrm\Modules\Spreadsheets\Domain\Problems\SpreadsheetsProblems;

final readonly class TariffEntitlementRestriction
{
    public const string FEATURE = 'vaulter.sheets';

    public function __construct(
        private SheetEntitlementReader $policy,
        private ?TariffGatePort $gate = null,
    ) {}

    public function requireFeature(string $accountId): void
    {
        $allowed = $this->gate !== null
            ? $this->gate->hasFeature($accountId, self::FEATURE)
            : $this->policy->allows($accountId);
        if (!$allowed) {
            throw SpreadsheetsProblems::fromCode('tariff_feature_disabled', 403);
        }
    }
}
