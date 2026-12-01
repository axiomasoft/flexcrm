<?php

declare(strict_types=1);

use FlexCrm\Modules\Messenger\Infrastructure\Chatom\ChatomSchemaMigration;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    protected $connection = 'pgsql';

    public function up(): void
    {
        app(ChatomSchemaMigration::class)->create();
    }

    public function down(): void
    {
        app(ChatomSchemaMigration::class)->drop();
    }
};
