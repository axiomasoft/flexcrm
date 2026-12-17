<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Tests\Unit;

use Chatom\ChatManager;
use Chatom\Configuration\ChatomOptions;
use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Schema\Internal\Steps\V1\CreateMembers;
use Chatom\Spaces\ChatSpaceProvider;
use FlexCrm\Modules\Messenger\Infrastructure\Chatom\ChatomSchemaMigration;
use FlexCrm\Modules\Messenger\Infrastructure\Chatom\VaulterPointerDriver;
use FlexCrm\Modules\Messenger\Tests\Support\MessengerApplication;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\DatabaseManager;
use LogicException;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

require_once dirname(__DIR__).'/Support/MessengerApplication.php';

final class ChatomConfigCacheTest extends TestCase
{
    public function testConfigCachePreservesTheClosedConfigAndStaticProviders(): void
    {
        $app = MessengerApplication::boot();
        $kernel = $app->make(Kernel::class);
        try {
            self::assertSame(0, MessengerApplication::withoutGlobalHandlers(static fn (): int => $kernel->call('config:cache')));
            $config = (require $app->getCachedConfigPath())['chatom'];
            $keys = (new ReflectionClass(ChatomOptions::class))->getConstant('ALLOWED_KEYS');
            self::assertCount(25, $config);
            self::assertSame([], array_diff(array_keys($config), $keys));
            self::assertTrue(array_is_list($config['spaces']));
            self::assertCount(3, $config['spaces']);
            foreach ($config['spaces'] as $provider) {
                self::assertTrue(is_subclass_of($provider, ChatSpaceProvider::class));
            }
            foreach ($config['channel_types'] as $definition) {
                self::assertArrayNotHasKey('preset', $definition);
            }
            self::assertFalse($config['route']['enabled']);
            self::assertInstanceOf(VaulterPointerDriver::class, $app->make(ChatManager::class)->storageDriver());
        } finally {
            $kernel->call('config:clear');
        }
    }

    public function testThePinnedVendorPlanCompilesWithoutAlterStatements(): void
    {
        $ddl = MessengerApplication::boot()->make(ChatomSchemaMigration::class)->statements();
        $create = array_filter($ddl, static fn (string $sql): bool => str_starts_with($sql, 'create table'));
        self::assertCount(44, $create);
        self::assertDoesNotMatchRegularExpression('/\balter table\b/i', implode("\n", $ddl));
        self::assertStringContainsString('notification_join_position', implode("\n", $ddl));
        self::assertStringNotContainsString('chatom_ent_members', implode("\n", $ddl));
        self::assertStringNotContainsString('chatom_omni_members', implode("\n", $ddl));
        self::assertSame('fcd56df2fb4a5ac5dc482141a0da6fc15495ba7409fbaf253cc961cb3d2f0afb',
            hash('sha256', implode("\n", $ddl)));
    }

    public function testTheBaselineRejectsAnUnapprovedStep(): void
    {
        $app = MessengerApplication::boot();
        $vendor = $app->make(CompiledSchema::class);
        $components = $vendor->components;
        $components['core']['steps']['2026_12_18_000999_unapproved_step'] = CreateMembers::class;
        $migration = new ChatomSchemaMigration($app->make(DatabaseManager::class),
            new CompiledSchema($components, $vendor->spaces, $vendor->applicable));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Chatom migration 34 differs from its approved baseline plan.');
        $migration->statements();
    }
}
