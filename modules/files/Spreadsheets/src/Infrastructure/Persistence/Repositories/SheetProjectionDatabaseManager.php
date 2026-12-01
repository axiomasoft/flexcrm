<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Infrastructure\Persistence\Repositories;

use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use LogicException;

final class SheetProjectionDatabaseManager extends DatabaseManager
{
    public function __construct(private readonly Connection $projection) {}

    public function connection($name = null): Connection
    {
        if ($name !== 'pgsql') {
            throw new LogicException('Workbook projections require the Files database configuration.');
        }

        return $this->projection;
    }
}
