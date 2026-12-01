<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeAiBridge\Presentation;

use FlexCrm\Modules\DocumentVault\Infrastructure\AiBridge\{OfficeExecutionScope, OfficePrincipal};
use FlexCrm\Modules\OfficeAiBridge\Application\{OfficeRunAuthority, ProjectOfficeStream};
use FlexCrm\Modules\OfficeAiBridge\Infrastructure\{ReverbOfficeStream, StreamEvents};
use Illuminate\Http\{JsonResponse, Request};
use Symfony\Component\HttpKernel\Exception\{AccessDeniedHttpException, BadRequestHttpException};

final readonly class OfficeSessionEvents
{
    public function __construct(
        private OfficeExecutionScope $scope,
        private OfficeRunAuthority $authority,
        private StreamEvents $events,
        private ReverbOfficeStream $reverb,
        private ProjectOfficeStream $projection,
    ) {}

    public function replay(Request $request, string $id): JsonResponse
    {
        $this->authorized($id);
        $raw = $request->query('after_seq', '0');
        $cursor = is_string($raw) && preg_match('/\A(?:0|[1-9][0-9]{0,18})\z/', $raw)
            ? filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]])
            : false;
        if ($cursor === false) {
            throw new BadRequestHttpException('invalid_after_seq');
        }
        $this->projection->project($id);

        return new JsonResponse(['events' => array_map(StreamEvents::frame(...), $this->events->after($id, $cursor))]);
    }

    public function authorizeChannel(Request $request, string $id): JsonResponse
    {
        $principal = $this->authorized($id);
        $channel = ReverbOfficeStream::channel($principal->scope->accountId, $id);
        $socket = $request->input('socket_id');
        if ($request->input('channel_name') !== $channel || !is_string($socket) || !preg_match('/\A[0-9]{1,20}\.[0-9]{1,20}\z/', $socket)) {
            throw new BadRequestHttpException('invalid_channel');
        }

        return new JsonResponse(['auth' => $this->reverb->authorize($socket, $channel)]);
    }

    private function authorized(string $session): OfficePrincipal
    {
        $principal = $this->scope->current();
        if (!$this->authority->mayReadSession($principal, $session)) {
            throw new AccessDeniedHttpException('office_session_forbidden');
        }

        return $principal;
    }
}
