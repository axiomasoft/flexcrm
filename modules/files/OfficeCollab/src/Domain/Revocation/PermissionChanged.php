<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Domain\Revocation;

use InvalidArgumentException;

final readonly class PermissionChanged
{
    public function __construct(public string $company, public PermissionScope $scope, public int $version)
    {
        if (!PermissionScope::isUuid($company) || $version < 1 || $version > FourVector::MAX_COUNTER) {
            throw new InvalidArgumentException('Invalid collaboration control metadata.');
        }
    }

    /** @return array<string, int|string|null|array<string, int>> */
    public function controlFrame(): array
    {
        $frame = ['v' => 1, 'tenant_id' => $this->company, 'scope' => $this->scope->vector, 'drive_id' => null];

        return match ($this->scope->vector) {
            // The upstream global watermark spans tenants. Each socket rechecks its own tuple in Files.
            'global' => $frame,
            'drive' => array_replace($frame, ['drive_id' => $this->scope->target, 'permissions_version' => $this->version]),
            'node' => $frame + ['node_id' => $this->scope->target],
            'subject' => array_replace($frame, [
                'scope' => 'drive', 'type' => 'revoke_subject',
                'subject_type' => $this->scope->subjectType, 'subject_id' => $this->scope->target,
            ]),
        };
    }
}
