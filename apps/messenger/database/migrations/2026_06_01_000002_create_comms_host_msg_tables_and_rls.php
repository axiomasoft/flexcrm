<?php

declare(strict_types=1);

use FlexCrm\Modules\Messenger\Infrastructure\Repositories\MessengerSchema;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    protected $connection = 'pgsql';

    public function up(): void
    {
        app(MessengerSchema::class)->create();
    }

    public function down(): void
    {
        app(MessengerSchema::class)->drop();
    }
};
