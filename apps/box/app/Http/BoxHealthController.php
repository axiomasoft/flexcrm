<?php

declare(strict_types=1);

namespace FlexCrm\Box\Http;

use Illuminate\Http\JsonResponse;

final class BoxHealthController
{
    public function __invoke(): JsonResponse
    {
        return new JsonResponse([
            'status' => 'ok',
            'topology' => 'modular-box',
        ]);
    }
}
