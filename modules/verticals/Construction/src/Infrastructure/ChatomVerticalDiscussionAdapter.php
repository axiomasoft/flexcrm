<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Infrastructure;

use Flex\Wire\Client\WireClient;
use Flex\Kernel\Json\JcsCanonicalizer;
use Flex\Kernel\Json\JcsDigest;
use Flex\Wire\Signing\WireContext;
use Flex\Wire\WireError;
use Flex\Wire\WireOperation;
use Flex\Wire\WireOutcome;
use Illuminate\Support\Str;

final readonly class ChatomVerticalDiscussionAdapter
{
    public function __construct(private WireClient $wire, private JcsCanonicalizer $jcs) {}

    public function ensureWorkOrderChannel(WireContext $context, string $operationId, string $workOrderId): string
    {
        if ($context->audienceCell !== 'comms' || $context->issuerCell !== 'crm') {
            throw new WireError('tenant_scope_mismatch', 403, 'Invalid discussion Wire context.');
        }
        $body = $this->jcs->canonicalize(json_encode([
            'entity_type' => 'vertical_record', 'entity_id' => $workOrderId,
        ], JSON_THROW_ON_ERROR), true);
        $receipt = $this->wire->call(new WireOperation(
            'comms.comms.ensure_entity_channel', 'POST', '/internal/v1/comms/ensure-entity-channel',
        ), $context, $operationId, JcsDigest::ofCanonical($body)->value, $body);
        $channel = $receipt->result->data->channel_id ?? null;
        if ($receipt->result->outcome !== WireOutcome::Applied || !is_string($channel) || !Str::isUuid($channel)) {
            throw new WireError('construction_discussion_unconfirmed', 503, 'Discussion operation is unconfirmed.');
        }
        return $channel;
    }
}
