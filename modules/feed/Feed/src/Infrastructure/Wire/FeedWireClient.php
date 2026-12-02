<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure\Wire;

use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Runtime\Wire\MountedWireKeys;
use FlexChassis\Wire\Client\CurlWireTransport;
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Wire\WireResult;
use FlexCrm\Modules\Feed\Contracts\FeedProblem;
use FlexCrm\Modules\Feed\Domain\FeedAccess;
use Illuminate\Database\DatabaseManager;

final readonly class FeedWireClient
{
    public function __construct(private WireClient $client, private WireHeaderConfig $headers) {}

    public static function fromEnvironment(DatabaseManager $database): self
    {
        $headers = new WireHeaderConfig('FlexCrm', 'comms', signatureSuffix: 'Context-Sig');
        $keys = new MountedWireKeys(new FileSecrets((string) (getenv('COMMS_WIRE_KEY_DIR') ?: '/run/secrets/comms/wire')));
        $transport = new CurlWireTransport([
            'crm' => (string) getenv('FLEXCRM_CRM_WIRE_ORIGIN'),
            'files' => (string) getenv('FLEXCRM_FILES_WIRE_ORIGIN'),
        ], curl_init(...), curl_exec(...));

        return new self(new WireClient(new WireProtocol($headers, $keys), $transport, $database->getConnections(...)), $headers);
    }

    /** @param array<string,mixed> $body */
    public function call(FeedAccess $access, string $cell, WireOperation $operation, string $operationId,
        ?string $idempotencyKey, array $body): WireResult
    {
        $claims = $access->wireClaims ?? throw new FeedProblem(503, 'feed-authority-unavailable');
        $claims['audience_cell'] = $cell;
        $context = WireContext::fromClaims($claims, $this->headers);
        $receipt = $this->client->call($operation, $context, $operationId, $idempotencyKey,
            json_encode($body, JSON_THROW_ON_ERROR));

        return $receipt->result;
    }
}
