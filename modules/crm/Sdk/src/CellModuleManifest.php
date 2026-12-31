<?php

declare(strict_types=1);

namespace FlexCrm\Sdk;

use FlexCMS\Sdk\ModuleContract;

/**
 * FlexCRM macro-cell module manifest extending the platform ModuleContract.
 *
 * Implementations declare their owning macro-cell (`central|crm|files|messenger|feed|ai`)
 * while conforming strictly to the zero-I/O FlexCMS\Sdk\ModuleContract.
 */
interface CellModuleManifest extends ModuleContract
{
    /**
     * Owning macro-cell: `central|crm|files|messenger|feed|ai`.
     */
    public function cellId(): string;
}
