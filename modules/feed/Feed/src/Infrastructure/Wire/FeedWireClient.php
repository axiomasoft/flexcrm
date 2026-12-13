<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure\Wire;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Runtime\Wire\MountedWireKeys;
use FlexChassis\Wire\Client\CurlWireTransport;
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Wire\WireResult;
use FlexCrm\Modules\Feed\Domain\FeedAccess;
use Illuminate\Database\DatabaseManager;

final readonly class FeedWireClient
{
    public function __construct(private WireClient $client, private WireHeaderConfig $headers) {}

    public static function fromEnvironment(DatabaseManager $database): self
    {
        $headers = new WireHeaderConfig(
            'FlexCrm',
            'feed',
            ['central', 'crm', 'files', 'messenger', 'feed', 'ai'],
            'central',
            signatureSuffix: 'Context-Sig',
            scopeIdClaim: 'company_id',
            scopeModeClaim: 'company_mode',
        );
        $keys = new MountedWireKeys(new FileSecrets((string) (getenv('FEED_WIRE_KEY_DIR') ?: '/run/secrets/feed/wire')));
        $transport = new CurlWireTransport([
            'crm' => (string) getenv('FLEXCRM_CRM_WIRE_ORIGIN'),
            'files' => (string) getenv('FLEXCRM_FILES_WIRE_ORIGIN'),
            'messenger' => (string) getenv('FLEXCRM_MESSENGER_WIRE_ORIGIN'),
        ], curl_init(...), curl_exec(...));

        return new self(new WireClient(new WireProtocol($headers, $keys), $transport, $database->getConnections(...)), $headers);
    }

    /** @param array<string,mixed> $body */
    public function call(
        FeedAccess $access,
        string $cell,
        WireOperation $operation,
        string $operationId,
        ?string $idempotencyKey,
        array $body,
        ?WireDeadlineBudget $budget = null,
    ): WireResult {
        $claims = $access->wireClaims ?? throw new DomainProblem(ProblemCategory::Unavailable, 'feed.authority_unavailable', 'Feed wire claims are unavailable.');
        $claims['audience_cell'] = $cell;
        $context = WireContext::fromClaims($claims, $this->headers);
        $receipt = $this->client->call(
            $operation,
            $context,
            $operationId,
            $idempotencyKey,
            json_encode($body, JSON_THROW_ON_ERROR),
            budget: $budget ?? WireDeadlineBudget::start(WireDeadlineBudget::CALLER_MIN_MS + 100),
        );

        return $receipt->result;
    }
}
