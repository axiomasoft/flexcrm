<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Infrastructure\Persistence\Repositories;

use Illuminate\Database\DatabaseManager;
use LogicException;

final class SheetProjectionDatabaseManager extends DatabaseManager
{
    public function __construct(private readonly SheetProjectionBuildConnection $projection) {}

    public function connection($name = null): SheetProjectionBuildConnection
    {
        if ($name !== 'pgsql') {
            throw new LogicException('Workbook projections require the Files primary connection.');
        }

        return $this->projection;
    }
}
