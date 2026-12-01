<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Tests\Unit;

use FlexCrm\Modules\Messenger\MessengerServiceProvider;
use FlexCrm\Modules\Messenger\Tests\Support\MessengerApplication;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

require_once dirname(__DIR__).'/Support/MessengerApplication.php';

final class VendorMigrationLeakTest extends TestCase
{
    public function testOnlyHostMigrationsAreRegistered(): void
    {
        $app = MessengerApplication::boot();
        self::assertFalse($app->make('config')->get('packman.schema.auto_load_migrations'));
        self::assertSame([], $app->make('migrator')->paths());
        $provider = new ReflectionClass(MessengerServiceProvider::class);
        self::assertLessThanOrEqual(80, count(file($provider->getFileName())));
    }
}
