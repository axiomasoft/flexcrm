<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Application\Actions;

use FlexCrm\Modules\Identity\Application\Ports\Clock;
use FlexCrm\Modules\Identity\Application\Ports\IdGenerator;
use FlexCrm\Modules\Identity\Application\Ports\RegistrationDelivery;
use FlexCrm\Modules\Identity\Application\Ports\RegistrationRepository;
use FlexCrm\Modules\Identity\Application\Ports\TransactionManager;

final readonly class DeliverRegistrationAction
{
    public function __construct(
        private TransactionManager $transactions,
        private RegistrationRepository $registrations,
        private RegistrationDelivery $delivery,
        private IdGenerator $ids,
        private Clock $clock,
    ) {}

    public function execute(): bool
    {
        $this->transactions->refuseInsideTransaction('registration_delivery_unavailable');
        $lease = $this->ids->uuidV7();
        $job = $this->transactions->transaction(function () use ($lease): ?array {
            $now = $this->clock->now();
            $job = $this->registrations->lockPendingDelivery($now);
            if ($job === null) {
                return null;
            }
            $this->registrations->lease($job['id'], $lease, $now->modify('+2 minutes'));

            return ['id' => $job['id']] + $this->delivery->decrypt($job['ciphertext']);
        });
        if ($job === null) {
            return false;
        }
        $discard = $this->registrations->emailInUse($job['email']);
        if (!$discard) {
            $this->delivery->send($job['email'], $job['token']);
        }
        $this->registrations->completeDelivery($job['id'], $lease, $this->clock->now(), $discard);

        return true;
    }

    public function pruneExpired(): void
    {
        $this->registrations->pruneExpired($this->clock->now());
    }
}
