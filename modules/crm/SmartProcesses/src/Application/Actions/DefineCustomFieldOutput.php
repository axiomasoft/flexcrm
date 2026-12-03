<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Application\Actions;

final readonly class DefineCustomFieldOutput
{
    public function __construct(
        public string $fieldDefinitionId,
        public string $entityTypeKey,
        public string $fieldUid,
        public string $fieldSlug,
        public string $fieldType,
        public bool $isIndexed,
        public bool $isUnique,
        public bool $isRequired,
        public int $optionsCount,
        public int $ddlStatementsExecuted = 0,
    ) {}
}
