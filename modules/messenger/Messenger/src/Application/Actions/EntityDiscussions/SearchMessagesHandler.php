<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Actions\EntityDiscussions;

use FlexChassis\Runtime\ConnectionHygiene;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityAclAuthority;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityMessageSearch;
use FlexCrm\Modules\Messenger\Application\Ports\MessengerTransaction;
use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityReference;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;

final readonly class SearchMessagesHandler
{
    public function __construct(
        private ConnectionHygiene $hygiene,
        private MessengerTransaction $transactions,
        private EntityMessageSearch $search,
        private EntityAclAuthority $authority,
    ) {}

    public function handle(MessengerAccess $access, string $query, int $limit): array
    {
        $this->hygiene->assertIdle();
        $limit = max(1, min($limit, 200));
        $candidates = $this->transactions->run($access->scope,
            fn () => $this->search->candidates($access, $query, min($limit * 4, 200)));
        $entities = [];
        foreach ($candidates as $candidate) {
            $entity = new EntityReference($candidate->entity_type, $candidate->entity_id);
            $entities[$entity->key()] = $entity;
        }
        $decisions = $entities === [] ? [] : $this->authority->checkBatch($access, array_values($entities));
        $approved = [];
        foreach ($candidates as $rank => $candidate) {
            if (($decisions[$candidate->entity_type.':'.$candidate->entity_id] ?? false) === true) {
                $approved[] = ['message_id' => $candidate->message_id, 'acl_version' => (int) $candidate->acl_version, 'rank' => $rank];
            }
        }

        return $approved === [] ? [] : $this->transactions->run($access->scope,
            fn () => $this->search->headlines($access, $query, $approved, $limit));
    }
}
