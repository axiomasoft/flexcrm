<?php

declare(strict_types=1);

namespace FlexChassis\Testing;

use PHPUnit\Framework\TestCase;
use RuntimeException;

abstract class ProvisioningScenarioTestCase extends TestCase
{
    /** @var list<string> */
    private array $created = [];

    protected GuardedPostgresProvisioner $provisioner;
    protected PostgresCatalog $catalog;

    abstract protected function guardConfig(): TestGuardConfig;

    protected function setUp(): void
    {
        parent::setUp();
        $guard = $this->guardConfig();
        $host = self::environment('TEST_PGHOST');
        $guard->assertEnvironmentAndHost($host);
        $guard->runId();
        $this->catalog = (new PostgresAdmin(
            $host, self::environment('TEST_PGPORT'), self::environment('TEST_PGMAINTENANCE_DB'),
            self::environment('TEST_PGUSERNAME'), getenv('TEST_PGPASSWORD') ?: '',
        ))->catalog();
        $this->provisioner = new GuardedPostgresProvisioner($guard, $this->catalog, new TestRunJournal($guard));
    }

    final protected function createDatabase(string $name, string $template = 'template0'): void
    {
        $this->provisioner->create($name, $template);
        $this->created[] = $name;
    }

    protected function tearDown(): void
    {
        try {
            foreach (array_reverse($this->created) as $name) {
                $this->provisioner->drop($name, $name);
            }
        } finally {
            parent::tearDown();
        }
    }

    private static function environment(string $name): string
    {
        $value = getenv($name);
        if ($value === false || $value === '') {
            throw new RuntimeException('Required PostgreSQL acceptance variable missing: '.$name);
        }
        return $value;
    }
}
