<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Presentation\Http\Controllers;

use Brick\Math\BigInteger;
use FlexCrm\Modules\AccessControl\Application\AccessExplainService;
use FlexCrm\Modules\AccessControl\Presentation\Http\Requests\AccessRequestReader;
use FlexCrm\Modules\AccessControl\Presentation\Http\Resources\AccessResource;
use FlexCrm\Modules\OrgStructure\Contracts\HttpProblemException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final readonly class AccessAuditController
{
    public function __construct(private AccessExplainService $access) {}

    public function __invoke(Request $request): JsonResponse
    {
        $cursor = $request->query('cursor');
        if ($cursor !== null && (!is_string($cursor) || preg_match('/\A[1-9][0-9]{0,18}\z/', $cursor) !== 1
            || BigInteger::of($cursor)->isGreaterThan('9223372036854775807'))) {
            throw new HttpProblemException('invalid_cursor', 400);
        }

        return AccessResource::json($this->access->audit(AccessRequestReader::limit($request), $cursor));
    }
}
