<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Conversation\Actions;

use DateTimeImmutable;
use FlexCrm\Modules\Sales\Application\Conversation\Ports\ConversationRepository;
use FlexCrm\Modules\Sales\Domain\Conversation\InboundConversation;
use Illuminate\Database\ConnectionInterface;
use LogicException;

final readonly class ResolveInboundConversationAction
{
    public function __construct(private ConversationRepository $conversations) {}

    /** @return array<string, mixed> */
    public function execute(ConnectionInterface $db, string $company, InboundConversation $input): array
    {
        if ($db->transactionLevel() < 1) {
            throw new LogicException('CRM mutations require an active tenant transaction.');
        }
        $current = $this->conversations->latestForUpdate($db, $company, $input);
        if ($current !== null && ($current['status'] === 'spam'
            || ($current['status'] !== 'closed' && !$current['has_terminal_deal']))) {
            return $this->conversations->recordInbound($db, $company, $input, $current, false);
        }
        if ($current !== null && !$current['has_terminal_deal'] && $current['closed_at'] !== null
            && $input->channel->canReopen(new DateTimeImmutable($current['closed_at']), $input->receivedAt)) {
            return $this->conversations->recordInbound($db, $company, $input, $current, true);
        }

        $contacts = $this->conversations->matchContacts($db, $company, $input);
        return $this->conversations->start($db, $company, $input, $current, $contacts)
            + ['needs_disambiguation' => count($contacts) > 1];
    }
}
