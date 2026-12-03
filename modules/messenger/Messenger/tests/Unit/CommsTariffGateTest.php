<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Tests\Unit;

use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Messenger\Application\Pipeline\ValidateTariffEntitlementStage;
use PHPUnit\Framework\TestCase;

final class CommsTariffGateTest extends TestCase
{
    public function testBasicFeatureDenialDoesNotExemptAdministrativeActors(): void
    {
        $gate = $this->createStub(TariffGatePort::class);
        $gate->method('hasFeature')->willReturnCallback(static fn ($account, $key) => $key === 'comms.messenger.enabled');
        $stage = new ValidateTariffEntitlementStage($gate);
        self::assertFalse($stage->exemptsSuperAdmin());
        $stage->requireFeature('basic-account', ValidateTariffEntitlementStage::MESSENGER);

        foreach ([ValidateTariffEntitlementStage::VOICE, ValidateTariffEntitlementStage::WEBHOOKS, 'soc.announcements.requires_ack'] as $key) {
            try {
                $stage->requireFeature('basic-account', $key);
                self::fail('Basic plan unexpectedly admitted '.$key);
            } catch (DomainProblem $e) {
                self::assertSame(403, $e->httpStatus());
                self::assertSame('messenger.tariff_feature_disabled', $e->errorCode);
            }
        }
    }

    public function testGroupQuotaUsesExactDecimalComparison(): void
    {
        $gate = $this->createStub(TariffGatePort::class);
        $gate->method('limitFor')->willReturn('50');
        $stage = new ValidateTariffEntitlementStage($gate);
        $stage->requireCapacity('pro-account', 'soc.groups_max', 50, 500);
        try {
            $stage->requireCapacity('pro-account', 'soc.groups_max', 51, 500);
            self::fail('The plan quota was bypassed.');
        } catch (DomainProblem $e) {
            self::assertSame(402, $e->httpStatus());
            self::assertSame('messenger.quota_exceeded', $e->errorCode);
        }
    }
}
