<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Application\Actions;

use FlexCrm\Modules\Identity\Application\Ports\Clock;
use FlexCrm\Modules\Identity\Application\Ports\IdGenerator;
use FlexCrm\Modules\Identity\Application\Ports\PasswordResetDelivery;
use FlexCrm\Modules\Identity\Application\Ports\PasswordResetRepository;
use FlexCrm\Modules\Identity\Application\Ports\TransactionManager;

final readonly class DeliverPasswordResetAction
{
    public function __construct(
        private TransactionManager $transactions,
        private PasswordResetRepository $resets,
        private PasswordResetDelivery $delivery,
        private IdGenerator $ids,
        private Clock $clock,
    ) {}

    public function execute(): bool
    {
        $this->transactions->refuseInsideTransaction('password_reset_delivery_unavailable');
        $lease = $this->ids->uuidV7();
        $job = $this->transactions->transaction(function () use ($lease): ?array {
            $now = $this->clock->now();
            $row = $this->resets->lockNextPendingJob($now);
            if ($row === null) {
                return null;
            }
            $payload = $this->delivery->decryptPayload((string) $row->request_ciphertext);
            // A caller that lost a mail receipt can retry the same token. A new owner of the
            // address or a principal whose password has changed cannot inherit that token.
            $identity = $this->resets->findEligibleIdentityForReset($payload['email'], (string) $row->created_at);
            if ($row->identity_id !== null && ($identity?->id !== $row->identity_id
                || (int) $identity->global_revocation_epoch !== (int) $row->issued_global_epoch)) {
                $identity = null;
            }
            $this->resets->leaseJob(
                $row->id,
                $identity?->id,
                $identity !== null ? (int) $identity->global_revocation_epoch : null,
                $lease,
                $now->modify('+2 minutes'),
            );

            return [
                'id' => $row->id,
                'email' => $identity?->primary_email,
                'token' => $payload['token'],
            ];
        });
        if ($job === null) {
            return false;
        }
        if ($job['email'] !== null) {
            $this->delivery->sendResetEmail($job['email'], $job['token']);
        }
        $this->resets->markSent($job['id'], $lease, $this->clock->now());

        return true;
    }

    public function pruneExpired(): void
    {
        $this->resets->pruneExpired($this->clock->now());
    }
}
