<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Application\Actions;

use FlexCrm\Sdk\Attributes\FromRoute;

final readonly class ManageProjectMembersInput
{
    public function __construct(
        #[FromRoute('projectId')]
        public string $projectId,
        public string $mutation,
        public string $userId,
        public string $projectRole = 'project_member',
        public string $guestScope = 'assigned_or_followed_only',
        public ?string $requiredAppSeat = null,
    ) {}
}
