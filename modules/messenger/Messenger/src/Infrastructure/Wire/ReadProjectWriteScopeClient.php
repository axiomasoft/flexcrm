<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Wire;

use CurlHandle;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Runtime\Wire\MountedWireKeys;
use FlexChassis\Wire\Client\{CurlWireTransport, WireClient, WireDeadlineBudget};
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\{WireOperation, WireOutcome, WireProtocol};
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use Illuminate\Database\DatabaseManager;
use Throwable;

final readonly class ReadProjectWriteScopeClient
{
    public const string PATH = '/internal/v1/projects/read-write-scope';
    public const string OPERATION = 'projects.workspace.read_write_scope';

    public function __construct(private WireClient $client) {}

    public static function fromEnvironment(DatabaseManager $database, ?string $directory): self
    {
        $directory = $directory ?: (getenv('MESSENGER_WIRE_KEY_DIR') ?: getenv('COMMS_WIRE_KEY_DIR') ?: '/run/secrets/messenger/wire');
        $origin = (string) getenv('FLEXCRM_CRM_WIRE_ORIGIN');
        $ca = (string) getenv('FLEXCRM_CRM_WIRE_CA');
        $transport = new CurlWireTransport(['crm' => $origin], static function (string $url) use ($ca): CurlHandle|false {
            if (!str_starts_with($url, 'https://') || !str_starts_with($ca, '/') || !is_file($ca)) {
                return false;
            }
            $curl = curl_init($url);

            return $curl && curl_setopt_array($curl, [CURLOPT_CAINFO => $ca, CURLOPT_MAXFILESIZE => 8192]) ? $curl : false;
        });
        $wire = new WireProtocol(MessengerWire::headers(), new MountedWireKeys(new FileSecrets($directory)));

        return new self(new WireClient($wire, $transport, $database->getConnections(...)));
    }

    /** @return array{allowed: bool, epoch: int, version: int} */
    public function decision(
        MessengerAccess $access, string $project, string $channel, bool $write, WireDeadlineBudget $budget, ?int $expectedEpoch = null,
        ?string $action = null, ?array $member = null,
    ): array {
        $claims = $access->wireClaims;
        if ($access->scope->scopeMode !== ScopeMode::Scoped || ($claims['issuer_cell'] ?? null) !== 'messenger'
            || ($claims['audience_cell'] ?? null) !== 'crm' || !$access->scope->activeRoleSlug
            || ($claims['active_role_slug'] ?? null) !== $access->scope->activeRoleSlug
            || array_any(['role_revision', 'policy_epoch', 'access_epoch', 'org_epoch'],
                static fn ($field) => !is_int($claims[$field] ?? null) || $claims[$field] < 1)) {
            throw new DomainProblem(ProblemCategory::Authorization, 'messenger.project_identity_required', 'Verified project authority required.');
        }

        $action ??= $write ? 'project.channel.send' : 'project.channel.read';
        if (!in_array($action, ['project.channel.read', 'project.channel.send', 'project.channel.edit', 'project.channel.delete',
            'project.channel.react', 'project.channel.membership'], true) || $write !== ($action !== 'project.channel.read')
            || (($action === 'project.channel.membership') !== ($member !== null))) {
            throw new DomainProblem(ProblemCategory::Authorization, 'messenger.project_scope_denied', 'Project access denied.');
        }
        $payload = ['projectId' => $project, 'resourceId' => $channel, 'action' => $action];
        if ($member !== null) {
            $payload += $member;
        }
        if ($expectedEpoch !== null) {
            $payload['expectedEpoch'] = $expectedEpoch;
        }
        try {
            $result = $this->client->call(
                new WireOperation(self::OPERATION, 'POST', self::PATH, mutation: false),
                WireContext::fromClaims($claims, MessengerWire::headers()),
                UuidV7::generate(), null, json_encode($payload, JSON_THROW_ON_ERROR), budget: $budget,
            )->result;
        } catch (Throwable) {
            throw self::unavailable();
        }

        $data = $result->data;
        $permission = $write ? 'writable' : 'readable';
        if (in_array($result->status, [403, 404, 409], true)) {
            throw new DomainProblem(ProblemCategory::Authorization, 'messenger.project_scope_denied', 'Project access denied.');
        }
        if ($result->outcome !== WireOutcome::Applied || $result->status !== 200 || $result->replayed
            || count((array) $data) !== 3 || !is_bool($data->{$permission} ?? null)
            || !is_int($data->aclEpoch ?? null) || $data->aclEpoch < 1
            || ($expectedEpoch !== null && $data->aclEpoch !== $expectedEpoch)
            || !is_int($data->projectVersion ?? null) || $data->projectVersion < 1 || !$budget->remainingMs()) {
            throw self::unavailable();
        }

        return ['allowed' => $data->{$permission}, 'epoch' => $data->aclEpoch, 'version' => $data->projectVersion];
    }

    private static function unavailable(): DomainProblem
    {
        return new DomainProblem(ProblemCategory::Unavailable, 'messenger.project_scope_unavailable', 'Projects authority unavailable.');
    }
}
