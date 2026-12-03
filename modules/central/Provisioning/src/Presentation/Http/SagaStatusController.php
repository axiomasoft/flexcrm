<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Presentation\Http;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Provisioning\Application\ProvisionAccountHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use JsonException;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

final readonly class SagaStatusController
{
    public function __construct(private ProvisionAccountRequest $input, private ProvisionAccountHandler $accounts) {}

    public function __invoke(Request $request, string $id): Response
    {
        try {
            $this->input->status($request, $id);

            return new JsonResponse($this->accounts->status($id)->toArray(status: true), 200, ['Cache-Control' => 'no-store']);
        } catch (DomainProblem $failure) {
            return ProvisionAccountRequest::problem($request, $failure);
        } catch (RuntimeException|JsonException) {
            return ProvisionAccountRequest::problem($request, ProvisionAccountRequest::unavailable());
        }
    }
}
