<?php

declare(strict_types=1);

use FlexCrm\Modules\Notifications\Infrastructure\Repositories\NotificationSchema;
use FlexCrm\Modules\Notifications\Infrastructure\Repositories\RealtimeIntentSchema;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    protected $connection = 'pgsql';

    public function up(): void
    {
        (new RealtimeIntentSchema())->install();
        (new NotificationSchema())->install();
    }

    public function down(): void
    {
        (new NotificationSchema())->uninstall();
        (new RealtimeIntentSchema())->uninstall();
    }
};
