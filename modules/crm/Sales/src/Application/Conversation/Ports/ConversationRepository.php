<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Conversation\Ports;

use FlexCrm\Modules\Sales\Domain\Conversation\InboundConversation;
use Illuminate\Database\ConnectionInterface;

interface ConversationRepository
{
    /** @return list<array<string, mixed>> */
    public function page(ConnectionInterface $db, string $company, ?string $department, ?string $after): array;

    /** @return array<string, mixed>|null */
    public function claimNext(ConnectionInterface $db, string $company, string $actor, ?string $department): ?array;

    /** @return array<string, mixed>|null */
    public function claim(ConnectionInterface $db, string $company, string $actor, ?string $department, string $id, int $version): ?array;

    /** @return array<string, mixed>|null */
    public function latestForUpdate(ConnectionInterface $db, string $company, InboundConversation $input): ?array;

    /** @return list<string> */
    public function matchContacts(ConnectionInterface $db, string $company, InboundConversation $input): array;

    /** @param list<string> $contacts @return array<string, mixed> */
    public function start(ConnectionInterface $db, string $company, InboundConversation $input, ?array $previous, array $contacts): array;

    /** @return array<string, mixed> */
    public function recordInbound(ConnectionInterface $db, string $company, InboundConversation $input, array $current, bool $reopen): array;

    /** @param non-empty-list<string> $eligibleActors */
    public function rotate(ConnectionInterface $db, string $company, string $department, array $eligibleActors): string;
}
