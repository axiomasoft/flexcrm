<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Presentation\Http\Omnichannel;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\Messenger\Application\Ports\Omnichannel\OmnichannelIngressQueue;
use FlexCrm\Modules\Messenger\Application\Services\Omnichannel\OmnichannelWebhookSignature;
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
            throw new DomainProblem(ProblemCategory::Validation, 'messenger.webhook_payload_too_large', 'Webhook payload too large.', httpStatusOverride: 413);
        }
        $id = $this->header($request, 'webhook-id');
        $time = $this->header($request, 'webhook-timestamp');
        $signature = $this->header($request, 'webhook-signature');
        if (!OmnichannelWebhookSignature::valid($id, $time, $body, $signature, $keys->forBinding($provider, $binding_key), time())) {
            throw new DomainProblem(ProblemCategory::Authentication, 'messenger.webhook_signature_invalid', 'Invalid webhook signature.');
        }
        try {
            $canonical = (new JcsCanonicalizer())->canonicalize($body);
        } catch (JsonException) {
            throw new DomainProblem(ProblemCategory::Validation, 'messenger.validation_failed', 'Invalid webhook JSON.');
        }
        if (!str_starts_with($canonical, '{')) {
            throw new DomainProblem(ProblemCategory::Validation, 'messenger.validation_failed', 'Webhook JSON must be an object.');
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
