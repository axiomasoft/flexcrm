<?php

declare(strict_types=1);

namespace FlexCrm\Modules\ExternalEgress\Presentation\Wire;

use FlexCrm\Modules\ExternalEgress\Infrastructure\Proxyma\WebhookProxymaWireEndpoint;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class DeliverWebhookWireController
{
    public const PATH = '/internal/v1/proxyma/deliver-webhook';
    public const OPERATION = 'ai.proxyma.deliver_webhook';

    public function __construct(private WebhookProxymaWireEndpoint $endpoint) {}

    public function __invoke(Request $request): Response
    {
        return ($this->endpoint)($request);
    }
}
