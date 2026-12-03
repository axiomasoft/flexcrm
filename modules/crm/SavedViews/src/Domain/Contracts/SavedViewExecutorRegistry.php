<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Domain\Contracts;

use FlexCrm\Sdk\Entity\EntityTypeKey;

/**
 * Registry resolving `SavedViewEntityExecutor` by `EntityTypeKey`.
 */
interface SavedViewExecutorRegistry
{
    public function register(SavedViewEntityExecutor $executor): void;

    public function resolve(EntityTypeKey $entityType): SavedViewEntityExecutor;
}
