<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Application;

use FlexCrm\Modules\Organization\Application\Actions\SyncOrgUserAction;
use FlexCrm\Modules\Organization\Application\Ports\OrgTransactionPort;
use FlexCrm\Modules\Organization\Application\Ports\OrgUserRepositoryPort;
use FlexCrm\Modules\Organization\Application\Ports\ProfileLookupPort;

final readonly class OrgUserSyncService
{
    private SyncOrgUserAction $sync;

    public function __construct(
        OrgTransactionPort $tx,
        OrgUserRepositoryPort $users,
        ?ProfileLookupPort $profileLookup = null,
    ) {
        $this->sync = new SyncOrgUserAction($tx, $users, $profileLookup);
    }

    /**
     * @param  array{
     *     email?: string,
     *     phone?: ?string,
     *     full_name?: string,
     *     avatar_url?: ?string,
     *     locale?: string,
     *     timezone?: string
     * }  $attributes
     */
    public function syncProfile(string $identityId, int $profileVersion, array $attributes = [], ?string $eventAccountId = null): bool
    {
        return $this->sync->execute($identityId, $profileVersion, $attributes, $eventAccountId);
    }
}
