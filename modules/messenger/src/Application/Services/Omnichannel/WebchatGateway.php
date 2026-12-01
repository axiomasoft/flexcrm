<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Services\Omnichannel;

use Closure;
use FlexChassis\Runtime\ConnectionHygiene;

final readonly class WebchatGateway
{
    public function __construct(private ExternalMessageGuard $guard, private ConnectionHygiene $hygiene) {}

    /** @param Closure(array): void $publish Publishes only to the authenticated visitor session. */
    public function deliver(array $message, Closure $publish): void
    {
        $this->hygiene->assertIdle();
        $this->guard->enforce($message['metadata'] ?? []);
        $publish(['id' => $message['id'], 'body' => $message['body']]);
    }
}
