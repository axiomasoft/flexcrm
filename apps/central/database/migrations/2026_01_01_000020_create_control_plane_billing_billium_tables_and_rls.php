<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\MigrationDownGuard;
use FlexCrm\Modules\SaasBilling\Infrastructure\Repositories\BilliumSchemaInstaller;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

$installer = app(BilliumSchemaInstaller::class);

return new class($installer, $installer->loadMigrations()) extends Migration
{
    protected $connection = 'control_plane';

    /** @param list<Migration> $migrations */
    public function __construct(private readonly BilliumSchemaInstaller $installer, private readonly array $migrations) {}

    public function up(): void
    {
        $this->installer->install(DB::connection($this->getConnection()), $this->migrations);
    }

    public function down(): void
    {
        $connection = $this->getConnection();
        MigrationDownGuard::assertAllowed($connection);
        $this->installer->remove(DB::connection($connection));
    }
};
