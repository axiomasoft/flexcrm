<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Presentation\Http;

use FlexCrm\Modules\Provisioning\Contracts\ProvisioningProblem;
use FlexCrm\Modules\Provisioning\Application\ProvisionAccountHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use JsonException;
use RuntimeException;

final readonly class ProvisionAccountController
{
    public function __construct(private ProvisionAccountRequest $input, private ProvisionAccountHandler $accounts) {}

    public static function routes(Router $router): void
    {
        $router->post('/internal/v1/provisioning/accounts', self::class)->name('cp.provisioning.provision_account');
        $router->get('/internal/v1/provisioning/sagas/{id}', SagaStatusController::class)->name('cp.provisioning.get_saga');
        $router->getRoutes()->refreshNameLookups();
    }

    public function __invoke(Request $request): JsonResponse
    {
        try {
            $command = $this->input->command($request);
            $receipt = $this->accounts->admit($command, $request->headers->get('traceparent'));

            return new JsonResponse($receipt->toArray(), $receipt->completed() ? 200 : 202, ['Cache-Control' => 'no-store']);
        } catch (ProvisioningProblem $failure) {
            return ProvisionAccountRequest::problem($request, $failure);
        } catch (RuntimeException|JsonException) {
            return ProvisionAccountRequest::problem($request, ProvisionAccountRequest::unavailable());
        }
    }
}
