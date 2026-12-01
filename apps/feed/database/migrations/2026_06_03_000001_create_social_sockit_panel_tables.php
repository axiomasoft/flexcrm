<?php

declare(strict_types=1);

use FlexCrm\Modules\Feed\Infrastructure\SocKit\SocKitPanelMigration;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'pgsql';

    public function up(): void
    {
        (new SocKitPanelMigration())->apply(DB::connection($this->connection), true);
    }

    public function down(): void
    {
        (new SocKitPanelMigration())->apply(DB::connection($this->connection), false);
    }
};
