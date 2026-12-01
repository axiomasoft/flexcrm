<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Tests\Unit;

use FlexChassis\Kernel\Ports\TariffGatePort;
use FlexCrm\Modules\Messenger\Application\Pipeline\ValidateTariffEntitlementStage;
use FlexCrm\Modules\Messenger\Domain\MessengerProblem;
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
            } catch (MessengerProblem $e) {
                self::assertSame(403, $e->status);
                self::assertSame('tariff_feature_disabled', $e->problemCode);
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
        } catch (MessengerProblem $e) {
            self::assertSame(402, $e->status);
            self::assertSame('quota_exceeded', $e->problemCode);
        }
    }
}
