<?php

declare(strict_types=1);

namespace FlexCrm\Modules\ExternalEgress\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Proxyma\Domain\Budget\Gcra;

final class ProxymaTenantKeyRlsAndGcraCircuitBreakerTest extends TestCase
{
    public function testSbisBudgetAllowsThreeImmediateClaimsThenDefersForSixSeconds(): void
    {
        $gcra = new Gcra(6_000_000, 3);
        $now = 100_000_000;
        $tat = null;
        for ($claim = 0; $claim < 3; $claim++) {
            self::assertSame($now, $gcra->eligibleAt($tat, $now));
            $tat = $gcra->advance($tat, $now);
        }
        self::assertSame($now + 6_000_000, $gcra->eligibleAt($tat, $now));
    }
}
