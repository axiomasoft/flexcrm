<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Conversation\Actions;

use FlexCrm\Modules\Sales\Application\Conversation\Ports\ConversationRepository;
use Illuminate\Database\ConnectionInterface;
use LogicException;

final readonly class RouteConversationAction
{
    public function __construct(private ConversationRepository $conversations) {}

    /** @param list<string> $eligibleActors
     * @return array<string, mixed>|null
     */
    public function execute(ConnectionInterface $db, string $company, string $department, array $eligibleActors): ?array
    {
        if ($db->transactionLevel() < 1) {
            throw new LogicException('CRM mutations require an active tenant transaction.');
        }
        $eligibleActors = array_values(array_unique($eligibleActors));
        if ($eligibleActors === []) {
            return null;
        }
        sort($eligibleActors, SORT_STRING);
        $actor = $this->conversations->rotate($db, $company, $department, $eligibleActors);
        return $this->conversations->claimNext($db, $company, $actor, $department);
    }
}
