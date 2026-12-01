<?php

declare(strict_types=1);

use FlexCrm\Modules\Feed\Infrastructure\Repositories\FeedSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'pgsql';

    public function up(): void
    {
        (new FeedSchema())->create(DB::connection($this->connection));
    }

    public function down(): void
    {
        (new FeedSchema())->drop(DB::connection($this->connection));
    }
};
