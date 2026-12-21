<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Presentation\Wire;

use FlexChassis\Wire\Server\AuthzSnapshot;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\Server\WireKernel;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireRequest;
use FlexChassis\Wire\WireResult;
use FlexCrm\Modules\Collab\Application\Actions\ReadSceneSourceAction;
use FlexCrm\Modules\Collab\Application\Dtos\ReadSceneSourceInput;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Response;

final readonly class ReadSceneSourceWireHandler
{
    public const string PATH = '/internal/v1/collab/scenes/read-source';
    public const string OPERATION = 'files.scenes.read_source';

    public function __construct(
        private Container $container,
        private ReadSceneSourceAction $action,
    ) {}

    public static function operation(): WireOperation
    {
        return new WireOperation(self::OPERATION, 'POST', self::PATH, mutation: false);
    }

    public function __invoke(Request $request): Response
    {
        if (!$this->container->bound(WireKernel::class)) {
            return new JsonResponse(['code' => 'wire_unavailable'], 503);
        }

        $result = $this->container->make(WireKernel::class)->handle(
            new WireRequest($request->method(), $request->getPathInfo(), $request->headers->all(), $request->getContent()),
            self::operation(),
            $this->read(...),
        );

        return new Response($result->body, $result->status, $result->headers);
    }

    private function read(WireCall $call, ConnectionInterface $db, AuthzSnapshot $authorization): WireResult
    {
        $companyId = $call->context->scopeId;
        if (!is_string($companyId) || !Uuid::isValid($companyId) || $call->context->issuerCell !== 'crm') {
            throw new WireError('issuer_forbidden', 403, 'A verified CRM company scope is required.');
        }

        $raw = (array) $call->payload();
        try {
            $input = ReadSceneSourceInput::fromArray($raw);
        } catch (InvalidArgumentException $error) {
            throw new WireError('invalid_scene_source', 422, $error->getMessage());
        }

        $db->selectOne("SELECT pg_catalog.set_config('vaulter.tenant_id', ?, true)", [$companyId], false);
        $confirmed = $this->action->execute(
            $db,
            $companyId,
            $input,
            $call->context->accessEpoch,
            $call->context->roleRevision,
        );

        if ($confirmed === null) {
            throw new WireError('scene_source_unavailable', 404, 'Canvas shape or revision unavailable.');
        }

        return WireResult::applied((object) $confirmed);
    }
}
