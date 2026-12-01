<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Presentation\Http\Omnichannel;

use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\Messenger\Application\Ports\Omnichannel\OmnichannelIngressQueue;
use FlexCrm\Modules\Messenger\Application\Services\Omnichannel\OmnichannelWebhookSignature;
use FlexCrm\Modules\Messenger\Domain\MessengerProblem;
use FlexCrm\Modules\Messenger\Infrastructure\Omnichannel\MountedOmnichannelWebhookKeys;
use Illuminate\Http\Request;
use JsonException;
use Symfony\Component\HttpFoundation\Response;

final readonly class OmnichannelWebhookController
{
    public function __invoke(Request $request, string $provider, string $binding_key,
        MountedOmnichannelWebhookKeys $keys, OmnichannelIngressQueue $queue): Response
    {
        $body = $request->getContent();
        if (strlen($body) > 8192) {
            throw new MessengerProblem(413, 'webhook_payload_too_large');
        }
        $id = $this->header($request, 'webhook-id');
        $time = $this->header($request, 'webhook-timestamp');
        $signature = $this->header($request, 'webhook-signature');
        if (!OmnichannelWebhookSignature::valid($id, $time, $body, $signature, $keys->forBinding($provider, $binding_key), time())) {
            throw new MessengerProblem(401, 'webhook_signature_invalid');
        }
        try {
            $canonical = (new JcsCanonicalizer())->canonicalize($body);
        } catch (JsonException) {
            throw new MessengerProblem(422, 'validation_failed');
        }
        if (!str_starts_with($canonical, '{')) {
            throw new MessengerProblem(422, 'validation_failed');
        }
        $queue->enqueue($provider, $binding_key, $id, $body);

        return new Response('OK');
    }

    private function header(Request $request, string $name): string
    {
        $values = $request->headers->all($name);

        return count($values) === 1 ? $values[0] : '';
    }
}
