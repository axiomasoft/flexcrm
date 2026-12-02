<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Presentation\Http;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Feed\Domain\FeedAccess;
use Illuminate\Http\Request;

final readonly class FeedPrincipal
{
    /** @param (\Closure(Request): ?FeedAccess)|null $host */
    public function __construct(private ?\Closure $host = null) {}

    public function resolve(Request $request): FeedAccess
    {
        $access = $request->attributes->get(FeedAccess::class) ?? ($this->host)?->__invoke($request);
        if (!$access instanceof FeedAccess) {
            throw new DomainProblem(ProblemCategory::Authorization, 'feed.access_denied', 'Feed access denied.');
        }

        $request->attributes->set(FeedAccess::class, $access);

        return $access;
    }
}
