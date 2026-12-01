<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Contracts;

interface DigestMailer
{
    /**
     * Resolve the actor's current verified email and send only inbox links. The transport must deduplicate
     * per account, recipient, inbox ID and latest source event, including partial batch retries.
     *
     * @param non-empty-list<object{id: string, recipient_id: string, latest_source_event_id: string, category: string}> $items
     */
    public function deliver(string $account, string $recipient, array $items): void;
}
