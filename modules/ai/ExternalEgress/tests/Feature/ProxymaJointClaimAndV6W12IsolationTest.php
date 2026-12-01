<?php

declare(strict_types=1);

namespace FlexCrm\Modules\ExternalEgress\Tests\Feature;

use LogicException;
use PHPUnit\Framework\TestCase;
use Packman\Config\Exceptions\InvalidConfiguration;
use Proxyma\Configuration\ProxymaOptions;
use Proxyma\Domain\Execution\CommitLatch;

final class ProxymaJointClaimAndV6W12IsolationTest extends TestCase
{
    public function testSavepointReleaseDoesNotOpenTheLatch(): void
    {
        $latch = new CommitLatch('tenant', 'construction-operation', hrtime(true));
        $latch->onSavepointReleased();
        self::assertFalse($latch->isCommitted());
        $this->expectException(LogicException::class);
        $latch->markOutermostCommitted(1);
    }

    public function testRolledBackLatchCannotAuthorizeASend(): void
    {
        $latch = new CommitLatch('tenant', 'construction-operation', hrtime(true));
        $latch->markRolledBack();
        self::assertFalse($latch->isCommitted());
        $this->expectException(LogicException::class);
        $latch->markOutermostCommitted(0);
    }

    public function testConfigCannotBootWithoutMandatoryHealth(): void
    {
        $config = require dirname(__DIR__, 5).'/apps/ai/config/proxyma.php';
        $config['safety']['health'] = 'optional';
        $this->expectException(InvalidConfiguration::class);
        ProxymaOptions::fromArray($config);
    }

    public function testMigrationAddsOnlyNarrowCrmPrivileges(): void
    {
        $migration = file_get_contents(dirname(__DIR__, 5).'/apps/ai/database/migrations/2026_09_06_000001_add_ai_pxm_construction_claim_send_locked_v1.php');
        self::assertIsString($migration);
        self::assertStringContainsString('SECURITY DEFINER', $migration);
        self::assertStringContainsString('SET search_path = pg_catalog, ai_pxm, pg_temp', $migration);
        self::assertStringContainsString('REVOKE ALL ON FUNCTION ai_pxm.claim_send_locked_v1', $migration);
        self::assertStringNotContainsString('CREATE TABLE', $migration);
        self::assertDoesNotMatchRegularExpression('/GRANT\s+(?:SELECT|INSERT|UPDATE|DELETE|ALL)\b/i', $migration);
    }
}
