<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Omnichannel;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexChassis\Runtime\FileSecrets;
use Throwable;

final readonly class MountedOmnichannelWebhookKeys
{
    /** @return list<string> */
    public function forBinding(string $provider, string $bindingKey): array
    {
        if (!in_array($provider, ['telegram', 'whatsapp', 'email', 'telephony', 'webchat'], true)
            || preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $bindingKey) !== 1) {
            throw new DomainProblem(ProblemCategory::NotFound, 'messenger.webhook_binding_not_found', 'Omnichannel webhook binding not found.', legacyCode: 'webhook_binding_not_found');
        }
        try {
            $secrets = new FileSecrets((string) (getenv('COMMS_OMNICHANNEL_WEBHOOK_KEY_DIR') ?: '/run/secrets/comms/omnichannel'));
            $document = json_decode($secrets->read("{$provider}-{$bindingKey}.json"), true, 8, JSON_THROW_ON_ERROR);
            if (($document['enabled'] ?? null) !== true || !is_array($document['keys'] ?? null)
                || count($document['keys']) < 1 || count($document['keys']) > 2) {
                throw new DomainProblem(ProblemCategory::NotFound, 'messenger.webhook_binding_not_found', 'Omnichannel webhook binding not found.', legacyCode: 'webhook_binding_not_found');
            }
            $keys = [];
            foreach ($document['keys'] as $encoded) {
                $key = is_string($encoded) ? base64_decode($encoded, true) : false;
                if ($key === false || strlen($key) < 32) {
                    throw new DomainProblem(ProblemCategory::NotFound, 'messenger.webhook_binding_not_found', 'Omnichannel webhook binding not found.', legacyCode: 'webhook_binding_not_found');
                }
                $keys[] = $key;
            }

            return $keys;
        } catch (Throwable) {
            throw new DomainProblem(ProblemCategory::NotFound, 'messenger.webhook_binding_not_found', 'Omnichannel webhook binding not found.', legacyCode: 'webhook_binding_not_found');
        }
    }
}
