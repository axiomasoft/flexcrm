<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Consumers;

use FlexChassis\Outbox\Contracts\ConsumedDelivery;
use FlexChassis\Outbox\Contracts\ConsumerHandlerInterface;
use FlexCrm\Modules\DocumentVault\Domain\Acl\EntityAclProjectionRepository;
use FlexCrm\Modules\DocumentVault\Infrastructure\Wire\FetchEntityAclSnapshot;
use InvalidArgumentException;

final readonly class FilesEntityAclConsumer implements ConsumerHandlerInterface
{
    public function __construct(
        private VerifiedAclDeliveryContext $context,
        private FetchEntityAclSnapshot $snapshots,
        private EntityAclProjectionRepository $projections,
    ) {}

    public function consumerName(): string
    {
        return 'files';
    }

    public function handle(ConsumedDelivery $delivery): void
    {
        $event = $delivery->envelope;
        if ($event->eventType !== 'access.acl.changed') {
            return;
        }

        $payload = $event->payload;
        $type = $payload['resource_type'] ?? null;
        if (!in_array($type, ['crm_deal', 'vertical_object', 'cns_object'], true)) {
            return;
        }
        $type = $type === 'cns_object' ? 'vertical_object' : $type;
        $scope = $this->context->scope($delivery);
        $wire = $this->context->crm($delivery);
        $entity = $payload['resource_id'] ?? null;
        $epoch = $payload['entity_acl_epoch'] ?? null;
        if ($event->producerCell !== 'crm' || $event->routingScope !== 'intra_account'
            || $scope->accountId !== $event->accountId || $wire->accountId !== $event->accountId
            || $scope->incarnation !== $wire->incarnation
            || $scope->scopeId === null || $scope->scopeId !== $wire->companyId || $scope->scopeId !== $event->scopeId
            || $scope->scopeId !== ($payload['company_id'] ?? null) || !is_string($entity) || !is_int($epoch)) {
            throw new InvalidArgumentException('Files ACL delivery scope or epoch is invalid.');
        }

        $snapshot = $this->snapshots->execute($wire, $type, $entity, $epoch);
        $this->projections->apply($scope, $type, $entity, $snapshot);
    }
}
