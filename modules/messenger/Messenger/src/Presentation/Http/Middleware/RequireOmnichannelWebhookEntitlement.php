<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Presentation\Http\Middleware;

use Closure;
use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexChassis\Runtime\FileSecrets;
use FlexCrm\Modules\Messenger\Application\Pipeline\ValidateTariffEntitlementStage;
use FlexCrm\Modules\Messenger\Application\Services\Omnichannel\OmnichannelWebhookSignature;
use Illuminate\Http\Request;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final readonly class RequireOmnichannelWebhookEntitlement
{
    public function __construct(private ValidateTariffEntitlementStage $tariffs) {}

    public function handle(Request $request, Closure $next): Response
    {
        $body = $request->getContent();
        if (strlen($body) > 8192) {
            throw new DomainProblem(ProblemCategory::Validation, 'messenger.webhook_payload_too_large', 'Webhook payload too large.', httpStatusOverride: 413);
        }
        $provider = $request->route('provider');
        $binding = $request->route('binding_key');
        if (!in_array($provider, ['telegram', 'whatsapp', 'email', 'telephony', 'webchat'], true)
            || !is_string($binding) || preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $binding) !== 1) {
            throw new DomainProblem(ProblemCategory::NotFound, 'messenger.webhook_binding_not_found', 'Webhook binding not found.');
        }
        try {
            $secrets = new FileSecrets((string) (getenv('MESSENGER_OMNICHANNEL_WEBHOOK_KEY_DIR') ?: getenv('COMMS_OMNICHANNEL_WEBHOOK_KEY_DIR') ?: '/run/secrets/messenger/omnichannel'));
            $document = json_decode($secrets->read("{$provider}-{$binding}.json"), true, 8, JSON_THROW_ON_ERROR);
            $account = $document['account_id'] ?? null;
            if (($document['enabled'] ?? null) !== true || !is_string($account) || !Uuid::isValid($account)
                || !is_array($document['keys'] ?? null) || !array_is_list($document['keys'])
                || count($document['keys']) < 1 || count($document['keys']) > 2) {
                throw new \UnexpectedValueException('Invalid webhook binding metadata.');
            }
            $keys = [];
            foreach ($document['keys'] as $value) {
                $key = is_string($value) ? base64_decode($value, true) : false;
                if ($key === false || strlen($key) < 32) {
                    throw new \UnexpectedValueException('Invalid webhook binding key.');
                }
                $keys[] = $key;
            }
        } catch (Throwable) {
            throw new DomainProblem(ProblemCategory::NotFound, 'messenger.webhook_binding_not_found', 'Webhook binding not found.');
        }
        $header = static function (string $name) use ($request): string {
            $values = $request->headers->all($name);

            return count($values) === 1 ? $values[0] : '';
        };
        if (!OmnichannelWebhookSignature::valid($header('webhook-id'), $header('webhook-timestamp'), $body,
            $header('webhook-signature'), $keys, time())) {
            throw new DomainProblem(ProblemCategory::Authentication, 'messenger.webhook_signature_invalid', 'Invalid webhook signature.');
        }
        $this->tariffs->requireFeature($account, ValidateTariffEntitlementStage::WEBHOOKS);

        return $next($request);
    }
}
