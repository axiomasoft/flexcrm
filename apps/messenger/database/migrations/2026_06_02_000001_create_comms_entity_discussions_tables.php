<?php

declare(strict_types=1);

use FlexCrm\Modules\Messenger\Infrastructure\Repositories\EntityDiscussions\EntityDiscussionsSchema;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        (new EntityDiscussionsSchema())->install();
    }

    public function down(): void
    {
        (new EntityDiscussionsSchema())->uninstall();
    }
};
