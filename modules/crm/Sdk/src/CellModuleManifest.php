<?php

declare(strict_types=1);

namespace FlexCrm\Sdk;

use Flex\Sdk\ModuleContract;
use FlexCrm\Sdk\Settings\ModuleSettingsContributor;

/**
 * FlexCRM macro-cell module manifest extending the platform ModuleContract.
 *
 * Implementations declare their owning macro-cell (`central|crm|files|messenger|feed|ai`)
 * while conforming strictly to the zero-I/O Flex\Sdk\ModuleContract.
 */
interface CellModuleManifest extends ModuleContract
{
    /**
     * Owning macro-cell: `central|crm|files|messenger|feed|ai`.
     */
    public function cellId(): string;

    /** @return list<class-string<ModuleSettingsContributor>> */
    public function settingsContributors(): array;
}
