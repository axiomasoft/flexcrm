<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Infrastructure\Wire;

use CurlHandle;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Wire\Client\CurlWireTransport;
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexChassis\Wire\Client\WireTransportInterface;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireOutcome;
use FlexCrm\Modules\DocumentTemplates\Domain\Problems\DocumentTemplatesProblems;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\FilesWireReceiver;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use Throwable;

/**
 * Calls CRM Workflows to intersect safe artifact access with live envelope/party rights.
 * Always executes at tx level 0 and fails closed without returning partial decisions.
 */
final readonly class WorkflowsSigningSafeAccessClient
{
    public const string PATH = '/internal/v1/processes/signing/safe-access/check-batch';
    public const string OPERATION = 'workflows.signing.safe_access.check_batch';
    public const array ALLOWED_ACTIONS = ['read', 'verify', 'download'];

    public function __construct(
        private Application $app,
        private DatabaseManager $database,
        private ?WireTransportInterface $transport = null,
    ) {}

    /**
     * @param list<array{
     *   checkRef: string,
     *   sourceRef: array{nodeId: string, revisionKind: 'file'|'document', revisionId: string},
     *   sourceDigest: string,
     *   envelopeRef?: string,
     *   partyId?: string
     * }> $checks
     * @return array<string, bool> Map of checkRef => allowed
     */
    #[\NoDiscard]
    public function checkBatch(ScopeContext $scope, string $action, array $checks): array
    {
        if (!in_array($action, self::ALLOWED_ACTIONS, true) || $checks === [] || count($checks) > 50) {
            throw DocumentTemplatesProblems::fromCode('invalid_safe_access_batch', 422);
        }
        $seen = [];
        foreach ($checks as $item) {
            $ref = $item['checkRef'] ?? null;
            if (!is_string($ref) || $ref === '' || strlen($ref) > 128 || isset($seen[$ref])) {
                throw DocumentTemplatesProblems::fromCode('invalid_safe_access_batch', 422);
            }
            $source = $item['sourceRef'] ?? null;
            if (!is_array($source)
                || !self::isUuid($source['nodeId'] ?? null)
                || !self::isUuid($source['revisionId'] ?? null)
                || !in_array($source['revisionKind'] ?? null, ['file', 'document'], true)
                || !is_string($item['sourceDigest'] ?? null)
                || preg_match('/\A[0-9a-f]{64}\z/', $item['sourceDigest']) !== 1
                || (isset($item['envelopeRef']) && !self::isUuid($item['envelopeRef']))
                || (isset($item['partyId']) && !self::isUuid($item['partyId']))) {
                throw DocumentTemplatesProblems::fromCode('invalid_safe_access_batch', 422);
            }
            $seen[$ref] = true;
        }
        foreach ($this->database->getConnections() as $connection) {
            if ($connection->transactionLevel() !== 0) {
                throw DocumentTemplatesProblems::fromCode('signing_safe_unavailable', 503);
            }
        }

        try {
            $budget = WireDeadlineBudget::start(min(3000, $scope->statementTimeoutMs ?? 3000));
            $protocol = FilesWireReceiver::protocol($this->app);
            $client = new WireClient($protocol, $this->transport ?? $this->transport(), fn () => $this->database->getConnections());
            $receipt = $client->call(
                new WireOperation(self::OPERATION, 'POST', self::PATH, mutation: false),
                $this->context($scope),
                UuidV7::generate(),
                null,
                json_encode(['action' => $action, 'checks' => array_values($checks)], JSON_THROW_ON_ERROR),
                budget: $budget,
            );
            $data = $receipt->result->data;
            if ($receipt->result->outcome !== WireOutcome::Applied
                || $receipt->result->status !== 200
                || $receipt->replayed
                || $data === null
                || !is_array($data->checks ?? null)
                || count($data->checks) !== count($seen)
                || $budget->remainingMs() < 1) {
                throw DocumentTemplatesProblems::fromCode('signing_safe_unavailable', 503);
            }

            $decisions = [];
            foreach ($data->checks as $entry) {
                if (!is_object($entry)
                    || !is_string($entry->checkRef ?? null)
                    || !is_bool($entry->allowed ?? null)
                    || !isset($seen[$entry->checkRef])
                    || array_key_exists($entry->checkRef, $decisions)) {
                    throw DocumentTemplatesProblems::fromCode('signing_safe_unavailable', 503);
                }
                $decisions[$entry->checkRef] = $entry->allowed;
            }
            if (count($decisions) !== count($seen)) {
                throw DocumentTemplatesProblems::fromCode('signing_safe_unavailable', 503);
            }

            return $decisions;
        } catch (Throwable) {
            throw DocumentTemplatesProblems::fromCode('signing_safe_unavailable', 503);
        }
    }

    /**
     * @param array{purpose: 'signing', node: string, revision: string, revisionKind?: 'file'|'document', sourceDigest?: string, envelopeRef?: ?string} $inspected
     */
    #[\NoDiscard]
    public function checkDownload(ScopeContext $scope, array $inspected): bool
    {
        if (!isset($inspected['revisionKind'], $inspected['sourceDigest'])) {
            return false;
        }
        $check = [
            'checkRef' => 'stream',
            'sourceRef' => [
                'nodeId' => $inspected['node'],
                'revisionKind' => $inspected['revisionKind'],
                'revisionId' => $inspected['revision'],
            ],
            'sourceDigest' => $inspected['sourceDigest'],
        ];
        if (isset($inspected['envelopeRef']) && $inspected['envelopeRef'] !== null) {
            $check['envelopeRef'] = $inspected['envelopeRef'];
        }
        $decisions = $this->checkBatch($scope, 'download', [$check]);

        return ($decisions['stream'] ?? false) === true;
    }

    /**
     * @param array{nodeId: string, revisionKind: 'file'|'document', revisionId: string} $sourceRef
     */
    #[\NoDiscard]
    public function checkVerify(
        ScopeContext $scope,
        array $sourceRef,
        string $sourceDigest,
        string $envelopeRef,
        string $partyId,
    ): bool {
        $decisions = $this->checkBatch($scope, 'verify', [[
            'checkRef' => 'evidence',
            'sourceRef' => $sourceRef,
            'sourceDigest' => $sourceDigest,
            'envelopeRef' => $envelopeRef,
            'partyId' => $partyId,
        ]]);

        return ($decisions['evidence'] ?? false) === true;
    }

    private function context(ScopeContext $scope): WireContext
    {
        $request = $this->app->bound('request') ? $this->app->make('request') : null;
        $versions = [];
        foreach (['role_revision', 'policy_epoch', 'access_epoch', 'org_epoch'] as $name) {
            $key = 'flexcrm.'.$name;
            $value = $scope->extensionGucs[$key] ?? null;
            if ($value === null && $request?->attributes->get(ScopeContext::class) === $scope) {
                $value = $request->attributes->get($key);
            }
            $versions[$name] = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($versions[$name] === false) {
                throw DocumentTemplatesProblems::fromCode('signing_safe_unavailable', 503);
            }
        }

        return WireContext::fromClaims($versions + [
            'issuer_cell' => 'files',
            'audience_cell' => 'crm',
            'account_id' => $scope->accountId,
            'incarnation' => $scope->incarnation,
            'company_id' => $scope->scopeId,
            'company_mode' => $scope->scopeMode->value,
            'actor_id' => $scope->actorId,
            'active_role_id' => $scope->activeRoleId,
            'active_role_slug' => $scope->activeRoleSlug,
            'hop_count' => 0,
            'nonce' => bin2hex(random_bytes(16)),
            'issued_at_unix_ms' => (int) (microtime(true) * 1000),
        ], FilesWireReceiver::protocol($this->app)->headers);
    }

    private function transport(): CurlWireTransport
    {
        $origin = getenv('FLEXCRM_CRM_WIRE_ORIGIN');
        $ca = getenv('FLEXCRM_CRM_WIRE_CA');
        if (!is_string($origin) || !preg_match('#\Ahttps://[a-zA-Z0-9.-]+(?::[0-9]{1,5})?\z#D', $origin)
            || !is_string($ca) || !str_starts_with($ca, '/') || !is_file($ca)) {
            throw DocumentTemplatesProblems::fromCode('signing_safe_unavailable', 503);
        }

        return new CurlWireTransport(['crm' => $origin], static function (string $url) use ($ca): CurlHandle {
            $handle = curl_init($url);
            if (!$handle || !curl_setopt_array($handle, [CURLOPT_CAINFO => $ca, CURLOPT_MAXFILESIZE => 16384])) {
                throw DocumentTemplatesProblems::fromCode('signing_safe_unavailable', 503);
            }

            return $handle;
        });
    }

    private static function isUuid(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $value) === 1;
    }
}
