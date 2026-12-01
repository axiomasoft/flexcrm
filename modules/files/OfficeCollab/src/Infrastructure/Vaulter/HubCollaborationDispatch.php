<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Infrastructure\Vaulter;

use FlexCrm\Modules\OfficeCollab\Application\Webhook\Actions\RunFencedHubRequestAction;
use FlexCrm\Modules\OfficeCollab\Domain\Collaboration\DocumentDriveRepository;
use FlexCrm\Modules\OfficeCollab\Domain\Revocation\FourVector;
use FlexCrm\Modules\OfficeCollab\Domain\Revocation\PermissionScope;
use FlexCrm\Modules\OfficeCollab\Domain\Revocation\StalePermissionVersion;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use JsonException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Vaulter\Collaboration\CollaborationHub;
use Vaulter\Collaboration\Drain\DrainState;
use Vaulter\Collaboration\Http\Controllers\Collaboration\HubAppendController;
use Vaulter\Collaboration\Http\Controllers\Collaboration\HubAuthenticateController;
use Vaulter\Collaboration\Http\Controllers\Collaboration\HubCheckpointController;
use Vaulter\Collaboration\Http\Controllers\Collaboration\HubCommandController;
use Vaulter\Collaboration\Http\Controllers\Collaboration\HubLoadController;
use Vaulter\Collaboration\Http\Controllers\Collaboration\HubRenewController;
use Vaulter\Collaboration\Http\Middleware\ResolveCollaborationCall;

final readonly class HubCollaborationDispatch
{
    public const string DRAIN_CHECKED = self::class.'.drain_checked';

    public function __construct(
        private Container $container,
        private FilesRoomCredentials $credentials,
        private RunFencedHubRequestAction $fence,
        private DrainState $drain,
        private DocumentDriveRepository $documents,
        private CollaborationHub $hub,
    ) {}

    public function execute(Request $request, string $operation): JsonResponse
    {
        $room = $this->credentials->verify($request->bearerToken());
        $controller = match ($operation) {
            'authenticate' => HubAuthenticateController::class,
            'load' => HubLoadController::class,
            'renew' => HubRenewController::class,
            'append' => HubAppendController::class,
            'checkpoint' => HubCheckpointController::class,
            'ownership.acquire', 'ownership.renew', 'commands.next', 'commands.settle' => HubCommandController::class,
            default => abort(403),
        };
        $command = $controller === HubCommandController::class || $controller === HubCheckpointController::class;
        $writes = $operation === 'append' || $command;
        $this->assertRequestFence($request, $room, $command, $operation);

        if ($writes) {
            $this->drain->assertAccepting();
        }
        $request->attributes->set(self::DRAIN_CHECKED, $writes);
        $request->attributes->set(ResolveCollaborationCall::ATTRIBUTE, $room->call);
        try {
            $response = $this->fence->execute($room, $writes, function () use ($request, $room, $operation, $controller, $command): JsonResponse {
                if ($command && !$this->hub->open($room->call, $room->call->room)->writable) {
                    throw new AccessDeniedHttpException();
                }
                if ($operation === 'commands.settle' && $request->input('kind') !== 'seed') {
                    $this->requireCommandOwner($request, $room);
                }
                $response = $this->container->make($controller)($request);
                $data = $response->getData(true);
                if ($operation === 'authenticate' && ($data['allowed'] ?? false) && ($data['profile'] ?? null) !== 'strict') {
                    throw new AccessDeniedHttpException('A strict collaboration room is required.');
                }
                if ($operation === 'renew' && is_string($data['token'] ?? null)) {
                    $data['token'] = $this->credentials->bindScope($data['token'], $room->scope);
                    $response->setData($data);
                }

                return $response;
            });
        } finally {
            $request->attributes->remove(self::DRAIN_CHECKED);
        }

        return $response;
    }

    private function assertRequestFence(Request $request, FilesRoomCredential $room, bool $command, string $operation): void
    {
        $call = $room->call;
        $documentKey = $operation === 'checkpoint' ? 'document' : 'document_id';
        if ($command && ($request->input($documentKey) !== $call->ref->nodeId
            || $request->input('generation') !== $call->ref->epoch)) {
            throw new AccessDeniedHttpException('The operation must match the admitted room.');
        }
        try {
            if ($command && !$request->hasAny(['pv', 'expected_pv'])) {
                throw new InvalidArgumentException('A signed room command fence is required.');
            }
            foreach (['pv', 'expected_pv'] as $name) {
                if ($request->has($name)) {
                    $this->assertMatchesToken($room, $request->input($name));
                }
            }
            $header = $request->headers->get('X-Vaulter-Permissions-Version');
            if ($header !== null) {
                $this->assertMatchesToken($room, json_decode($header, true, flags: JSON_THROW_ON_ERROR));
            }
        } catch (InvalidArgumentException|JsonException) {
            throw ValidationException::withMessages(['pv' => ['A complete signed permission vector is required.']]);
        }
        $request->merge(['pv' => $room->version->toArray()]);
    }

    private function assertMatchesToken(FilesRoomCredential $room, mixed $claim): void
    {
        if (FourVector::fromClaim($claim)->toArray() !== $room->version->toArray()) {
            throw new StalePermissionVersion('STALE_PERMISSION_VERSION');
        }
    }

    private function requireCommandOwner(Request $request, FilesRoomCredential $room): void
    {
        $id = $request->input('id');
        if (!PermissionScope::isUuid($id) || !$this->documents->commandBelongsTo(
            $room->call->tenant, $id, $room->call->ref->nodeId, $room->call->ref->epoch,
            $room->scope->actorId, 'org_user',
        )) {
            throw new AccessDeniedHttpException('The command does not belong to the admitted room principal.');
        }
    }
}
