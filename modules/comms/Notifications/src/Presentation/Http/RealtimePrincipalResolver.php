<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Presentation\Http;

use FlexCrm\Modules\Notifications\Domain\RealtimePrincipal;
use Illuminate\Http\Request;

interface RealtimePrincipalResolver
{
    public function resolve(Request $request): ?RealtimePrincipal;
}
