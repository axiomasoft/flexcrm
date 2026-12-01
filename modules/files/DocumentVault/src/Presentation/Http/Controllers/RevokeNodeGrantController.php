<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Presentation\Http\Controllers;

use Illuminate\Http\Response;
use Vaulter\Drive\Http\Controllers\Access\RevokeGrantController;

final readonly class RevokeNodeGrantController
{
    public function __construct(private RevokeGrantController $revoke) {}

    public function __invoke(RevokeNodeGrantRequest $request, string $node): Response
    {
        return ($this->revoke)($request, $node, $request->grantId());
    }
}
