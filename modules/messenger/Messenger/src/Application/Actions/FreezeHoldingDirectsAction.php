<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Actions;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Messenger\Application\Ports\ChannelRepository;
use FlexCrm\Modules\Messenger\Application\Ports\MessengerTransaction;
use FlexCrm\Modules\Messenger\Domain\HoldingDirectPolicyDowngraded;
use LogicException;

final readonly class FreezeHoldingDirectsAction
{
    public function __construct(private MessengerTransaction $transactions, private ChannelRepository $channels) {}

    public function handle(HoldingDirectPolicyDowngraded $event): void
    {
        $this->execute($event->workerScope);
    }

    public function execute(ScopeContext $workerScope): int
    {
        if (!$workerScope->scopeMode->isSystem()) {
            throw new LogicException('Freezing holding direct channels requires the Comms settings worker.');
        }

        return $this->transactions->run($workerScope, $this->channels->freezeHoldingDirects(...));
    }
}
