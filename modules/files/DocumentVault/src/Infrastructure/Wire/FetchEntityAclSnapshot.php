<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Wire;

use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireOutcome;
use FlexCrm\Modules\DocumentVault\Domain\Acl\EntityAclSnapshot;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

final readonly class FetchEntityAclSnapshot
{
    public function __construct(private WireClient $wire) {}

    public function execute(WireContext $context, string $entityType, string $entity, int $minimumEpoch): EntityAclSnapshot
    {
        if ($context->issuerCell !== 'files' || $context->audienceCell !== 'crm' || $context->companyId === null
            || !in_array($entityType, ['crm_deal', 'vertical_object'], true) || !Str::isUuid($entity)) {
            throw new InvalidArgumentException('Invalid Files-to-CRM ACL snapshot scope.');
        }
        $result = $this->wire->call(
            new WireOperation('crm.access.fetch_entity_snapshot', 'POST', '/internal/v1/access/fetch-entity-snapshot', mutation: false),
            $context,
            (string) Str::uuid7(),
            null,
            json_encode(['entity_type' => $entityType, 'entity_id' => $entity], JSON_THROW_ON_ERROR),
            budget: WireDeadlineBudget::start(250),
        )->result;
        if ($result->outcome !== WireOutcome::Applied || $result->data === null) {
            throw new RuntimeException('CRM entity ACL snapshot is unavailable.');
        }

        return EntityAclSnapshot::fromWire($result->data, $minimumEpoch);
    }
}
