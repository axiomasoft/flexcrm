<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Media;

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
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use Illuminate\Database\DatabaseManager;
use RuntimeException;

final readonly class MessengerWireClient
{
    public function __construct(private WireClient $client, private WireHeaderConfig $headers) {}

    public static function fromEnvironment(DatabaseManager $database): self
    {
        $headers = new WireHeaderConfig('FlexCrm', 'messenger', ['central', 'crm', 'files', 'messenger', 'feed', 'ai'], 'central');
        $keys = new MountedWireKeys(new FileSecrets((string) (getenv('MESSENGER_WIRE_KEY_DIR') ?: getenv('COMMS_WIRE_KEY_DIR') ?: '/run/secrets/messenger/wire')));
        $transport = new CurlWireTransport([
            'files' => (string) getenv('FLEXCRM_FILES_WIRE_ORIGIN'),
            'crm' => (string) getenv('FLEXCRM_CRM_WIRE_ORIGIN'),
        ], curl_init(...), curl_exec(...));
        return new self(new WireClient(new WireProtocol($headers, $keys), $transport, $database->getConnections(...)), $headers);
    }

    /** @param array<string, mixed> $body */
    public function call(
        MessengerAccess $access,
        string $audience,
        WireOperation $operation,
        string $operationId,
        ?string $idempotencyKey,
        array $body,
    ): WireResult {
        $claims = $access->wireClaims ?? throw new DomainProblem(ProblemCategory::Unavailable, 'messenger.authority_unavailable', 'Messenger wire claims are unavailable.', legacyCode: 'messenger_authority_unavailable');
        $claims['audience_cell'] = $audience;
        try {
            $context = WireContext::fromClaims($claims, $this->headers);
            $receipt = $this->client->call(
                $operation,
                $context,
                $operationId,
                $idempotencyKey,
                json_encode($body, JSON_THROW_ON_ERROR),
                budget: WireDeadlineBudget::start(WireDeadlineBudget::CALLER_MIN_MS + 100),
            );

            return $receipt->result;
        } catch (RuntimeException | \InvalidArgumentException) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'messenger.authority_unavailable', 'Messenger wire call failed.', legacyCode: 'messenger_authority_unavailable');
        }
    }
}
