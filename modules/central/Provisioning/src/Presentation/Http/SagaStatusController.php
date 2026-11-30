<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Presentation\Http;

use FlexCrm\Modules\Provisioning\Contracts\ProvisioningProblem;
use FlexCrm\Modules\Provisioning\Application\ProvisionAccountHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use JsonException;
use RuntimeException;

final readonly class SagaStatusController
{
    public function __construct(private ProvisionAccountRequest $input, private ProvisionAccountHandler $accounts) {}

    public function __invoke(Request $request, string $id): JsonResponse
    {
        try {
            $this->input->status($request, $id);

            return new JsonResponse($this->accounts->status($id)->toArray(status: true), 200, ['Cache-Control' => 'no-store']);
        } catch (ProvisioningProblem $failure) {
            return ProvisionAccountRequest::problem($request, $failure);
        } catch (RuntimeException|JsonException) {
            return ProvisionAccountRequest::problem($request, ProvisionAccountRequest::unavailable());
        }
    }
}
