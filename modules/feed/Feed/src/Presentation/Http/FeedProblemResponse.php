<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Presentation\Http;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Runtime\Http\{ProblemProjector, ProblemProjectorConfig};
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Http\Request;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Response;

final class FeedProblemResponse
{
    public static function register(Handler $handler): void
    {
        $projector = new ProblemProjector(new ProblemProjectorConfig(errorUrnPrefix: 'urn:flexcrm:error:'));
        $handler->renderable(static function (DomainProblem $error, Request $request) use ($projector): Response {
            $traceId = (string) ($request->headers->get('traceparent') ?: Uuid::uuid7()->toString());

            return $projector->toRestResponse($error, $traceId, $request->getPathInfo());
        });
    }
}
