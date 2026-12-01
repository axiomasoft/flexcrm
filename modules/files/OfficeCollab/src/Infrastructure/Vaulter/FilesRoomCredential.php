<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Infrastructure\Vaulter;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\OfficeCollab\Domain\Revocation\FourVector;
use Vaulter\Collaboration\CollaborationCall;

final readonly class FilesRoomCredential
{
    public function __construct(public CollaborationCall $call, public ScopeContext $scope, public FourVector $version) {}
}
