<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Presentation\Http\Controllers;

use FlexCrm\Modules\Access\Domain\Problems\AccessControlProblems;
use Brick\Math\BigInteger;
use FlexCrm\Modules\Access\Application\AccessExplainService;
use FlexCrm\Modules\Access\Presentation\Http\Requests\AccessRequestReader;
use FlexCrm\Modules\Access\Presentation\Http\Resources\AccessResource;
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
            throw AccessControlProblems::fromCode('invalid_cursor', 400);
        }

        return AccessResource::json($this->access->audit(AccessRequestReader::limit($request), $cursor));
    }
}
