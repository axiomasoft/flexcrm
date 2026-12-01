<?php

declare(strict_types=1);

use FlexCrm\Modules\Audit\Infrastructure\Repositories\AuditSchema;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    protected $connection = 'pgsql';

    public function up(): void
    {
        (new AuditSchema())->install();
    }

    public function down(): void
    {
        throw new LogicException('Audit history must be retired through the signed archive lifecycle.');
    }
};
