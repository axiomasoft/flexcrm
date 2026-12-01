<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter;

use FlexCrm\Modules\DocumentVault\Domain\Acl\AclCommitFence;
use Vaulter\Drive\Events\Access\EffectivePermissionsChanged;

final readonly class PublishVaulterAclFence
{
    public function __construct(private AclCommitFence $fence) {}

    public function handle(EffectivePermissionsChanged $event): void
    {
        if ($event->tenantId !== null && $event->actor->type === 'org_user' && $event->actor->id !== null) {
            $this->fence->publish($event->tenantId, (string) $event->actor->id);
        }
    }
}
