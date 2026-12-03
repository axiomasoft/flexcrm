<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Settings\Application\Queries;

use FlexCrm\Sdk\Attributes\FromQuery;

final readonly class ResolveEffectiveSettingInput
{
    public function __construct(
        #[FromQuery]
        public string $settingKey,
        #[FromQuery]
        public ?string $departmentId = null,
        #[FromQuery]
        public ?string $deptPath = null,
        #[FromQuery]
        public ?string $targetRoleId = null,
        #[FromQuery]
        public ?string $targetUserId = null,
    ) {}
}
