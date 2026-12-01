<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Presentation;

use FlexChassis\Wire\Signing\WireContext;
use FlexCrm\Modules\AgentRuntime\Application\Actions\ApproveToolPreviewAction;
use FlexCrm\Modules\AgentRuntime\Contracts\RuntimeFailure;
use FlexCrm\Modules\AgentRuntime\Infrastructure\Security\SignedApprovalAuthenticator;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\{JsonResponse, Request};

final readonly class ApproveConfirmationController
{
    public function __construct(private SignedApprovalAuthenticator $authentication, private Container $container) {}

    public function __invoke(Request $request, string $previewId): JsonResponse
    {
        try {
            if (!preg_match(WireContext::UUID_V7, $previewId)) {
                throw new RuntimeFailure(403, 'confirmation_unavailable');
            }
            $proof = $this->authentication->authenticate($previewId, $request->header('Authorization'), time());
            if ($request->getContent() !== '' && $request->getContent() !== '{}') {
                throw new RuntimeFailure(400, 'unexpected_approval_body');
            }
            $result = $this->container->make(ApproveToolPreviewAction::class)->execute($previewId, $proof);

            return new JsonResponse($result['body'], $result['status'], ['Cache-Control' => 'no-store']);
        } catch (RuntimeFailure $error) {
            return new JsonResponse(['code' => $error->reason], $error->status, ['Cache-Control' => 'no-store']);
        }
    }
}
