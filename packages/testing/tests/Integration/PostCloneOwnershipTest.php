<?php

declare(strict_types=1);

namespace FlexChassis\Testing\Tests;

use FlexChassis\Testing\ProvisioningScenarioTestCase;
use FlexChassis\Testing\TestGuardConfig;
use FlexChassis\Testing\TestResourceGuard;
use FlexChassis\Testing\TestRunJournal;
use FlexChassis\Testing\UnsafeDatabaseTargetException;

final class PostCloneOwnershipTest extends ProvisioningScenarioTestCase
{
    protected function guardConfig(): TestGuardConfig
    {
        return TestGuardConfig::forPrefix('flexcrm');
    }

    public function testRawCloneHasNoCommentButGuardedCloneIsStampedAndJournaled(): void
    {
        $config = $this->guardConfig();
        $run = $config->runId();
        $template = 'flexcrm_test_'.$run.'_tpl_v1';
        $raw = 'acc_'.bin2hex(random_bytes(8)).'_sim_'.$run;
        $stamped = 'acc_'.bin2hex(random_bytes(8)).'_sim_'.$run;
        $this->createDatabase($template);
        $pdo = $this->catalog->pdo();
        self::assertGreaterThanOrEqual(190000, (int) $pdo->query('SHOW server_version_num')->fetchColumn());

        $pdo->exec('CREATE DATABASE "'.$raw.'" WITH TEMPLATE "'.$template.'"');
        try {
            self::assertNull($this->catalog->ownership($raw)['comment']);
            try {
                $this->provisioner->drop($raw, $raw);
                self::fail('The raw clone was admitted for teardown.');
            } catch (UnsafeDatabaseTargetException $failure) {
                self::assertSame(99, $failure->getCode());
                self::assertNotNull($this->catalog->ownership($raw));
            }
        } finally {
            // Take ownership of the test's raw clone so teardown still passes the shared guard.
            $pdo->exec('COMMENT ON DATABASE "'.$raw.'" IS '.$pdo->quote($config->ownershipTag($run, 'account', getmypid())));
            $this->provisioner->drop($raw, $raw);
        }

        $this->createDatabase($stamped, $template);
        $entry = (new TestResourceGuard($config, $this->catalog))->assertOwnedDestructiveTarget($stamped);
        self::assertSame('account', $entry['kind']);
        self::assertSame(getmypid(), $entry['pid']);
        $found = false;
        foreach ((new TestRunJournal($config))->entries() as $journal) {
            if ($journal['run'] === $run && $journal['database'] === $stamped && $journal['oid'] === $entry['oid']) {
                $found = true;
                break;
            }
        }
        self::assertTrue($found);
    }
}
