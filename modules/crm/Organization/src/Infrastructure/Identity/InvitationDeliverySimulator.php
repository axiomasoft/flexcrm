<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Infrastructure\Identity;

use FlexCrm\Modules\Organization\Application\Ports\CustodyEffectStore;
use Illuminate\Contracts\Cache\Factory;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Contracts\Foundation\Application;
use Throwable;

/** Testing-only provider. Its opaque handle and per-attempt receipts never contain the signed link. */
final readonly class InvitationDeliverySimulator
{
    public function __construct(
        private Application $app,
        private CustodyEffectStore $transactions,
        private Factory $cache,
        private Encrypter $cipher,
    ) {}

    /** @param array{id:string,delivery_handle:string,delivery_email:string,expires_at:string} $invitation */
    public function deliver(array $invitation, string $attempt, #[\SensitiveParameter] ?string $token): string
    {
        $this->transactions->refuseInsideTransaction();
        $directory = getenv('CRM_INVITATION_SIMULATOR_DIR');
        $ttl = strtotime($invitation['expires_at']) - time();
        if (!$this->app->environment('testing', 'local') || !$directory || !is_dir($directory) || $ttl < 1
            || (fileperms($directory) & 0007) !== 0
            || !preg_match('/^[a-f0-9]{8}$/D', (string) getenv('FLEXCRM_TEST_RUN_ID'))
            || !str_ends_with($invitation['delivery_email'], '.test')
            || $invitation['delivery_email'] !== getenv('CRM_INVITATION_SIMULATOR_RECIPIENT')) {
            return 'unconfirmed';
        }
        try {
            $cache = $this->cache->store('tenant');
            $key = 'org:invitation:delivery:'.$invitation['delivery_handle'];
            $receipt = $key.':'.$attempt;
            $lock = $cache->lock($key.':sending', 10);
            if (!$lock->get()) {
                return 'unconfirmed';
            }
            try {
                $prior = $cache->get($receipt);
                if (in_array($prior, ['sent', 'failed'], true)) {
                    return $prior;
                }
                if ($token !== null && !$cache->put($key, $this->cipher->encrypt($token, false), $ttl)) {
                    return 'unconfirmed';
                }
                $sealed = $cache->get($key);
                if (!is_string($sealed)) {
                    return 'unconfirmed';
                }
                // Only a provider decision can report a failed attempt. Unknown replies are recoverable by K.
                if (getenv('CRM_INVITATION_SIMULATOR_FAIL_FIRST') === '1'
                    && ($cache->add($key.':first', $attempt, $ttl) || $cache->get($key.':first') === $attempt)) {
                    return $cache->put($receipt, 'failed', $ttl) ? 'failed' : 'unconfirmed';
                }
                $message = json_encode(['invitation_token' => $this->cipher->decrypt($sealed, false)], JSON_THROW_ON_ERROR);
                $file = $directory.'/'.$invitation['id'].'.json';
                $temporary = $file.'.'.$attempt.'.tmp';
                try {
                    if (file_put_contents($temporary, $message, LOCK_EX) !== strlen($message)
                        || !chmod($temporary, 0640) || !rename($temporary, $file)) {
                        return 'unconfirmed';
                    }
                } finally {
                    if (is_file($temporary)) {
                        unlink($temporary);
                    }
                }

                return $cache->put($receipt, 'sent', $ttl) ? 'sent' : 'unconfirmed';
            } finally {
                $lock->release();
            }
        } catch (Throwable) {
            // Provider details and credentials must never reach application telemetry.
            return 'unconfirmed';
        }
    }
}
