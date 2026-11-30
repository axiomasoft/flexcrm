<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Presentation\Http\Controllers;

use Brick\Math\BigInteger;
use FlexCrm\Modules\AccessControl\Application\AccessExplainService;
use FlexCrm\Modules\AccessControl\Presentation\Http\Resources\AccessResource;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Requests\OrgProblem;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Requests\OrgRequest;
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
            throw new OrgProblem('invalid_cursor', 400);
        }

        return AccessResource::json($this->access->audit(OrgRequest::limit($request), $cursor));
    }
}
