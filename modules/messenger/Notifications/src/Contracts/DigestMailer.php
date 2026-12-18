<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Contracts;

interface DigestMailer
{
    /**
     * Resolve the actor's current verified email and send only inbox links. The operation ID is
     * stable across recovery. Return transferred, delivered or uncertain based on a real receipt.
     *
     * @param non-empty-list<object{id: string, recipient_id: string, latest_source_event_id: string, category: string}> $items
     */
    public function deliver(string $account, string $recipient, array $items, string $operationId): string;

    /** Query the same transport operation without repeating the delivery. */
    public function status(string $account, string $recipient, string $operationId): string;
}
