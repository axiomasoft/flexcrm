<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Wire;

use Closure;
use FlexChassis\Kernel\Database\ExternalIoGuard;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Runtime\Wire\MountedWireKeys;
use FlexChassis\Wire\Client\CurlWireTransport;
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexChassis\Wire\Client\WireTransportInterface;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireOutcome;
use FlexChassis\Wire\WireProtocol;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityAuthorityResolver;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Ramsey\Uuid\Uuid;
use stdClass;
use Throwable;

/**
 * Signed Wire client of the crm EntityAuthority `POST /internal/v1/entities/authority/resolve-access-batch`.
 *
 * - Caller budget: the parent deadline must keep >= 201 ms, otherwise NO Wire RPC is sent (504 problem); the
 *   propagated `FlexCrm-Deadline-Remaining-Ms` is the parent remainder minus the 50 ms hop overhead (chassis
 *   WireDeadlineBudget), never narrowed to a fixed 30..150 ms window.
 * - Identity travels only in the signed `FlexCrm-Context` header; the body carries `purpose` + `items`.
 * - S04: refused inside any open PG transaction (ExternalIoGuard + WireClient::refuseInsideTransaction).
 * - Anti-oracle: hidden answers must have empty actions and null lifecycle/URN, otherwise the reply is rejected.
 */
final readonly class WireEntityAuthorityClient implements EntityAuthorityResolver
{
    public const string OPERATION = 'entities.resolve_access_batch';

    public const string PATH = '/internal/v1/entities/authority/resolve-access-batch';

    public const string AUDIENCE_CELL = 'crm';

    /** Entity type domains owned by the crm cell EntityAuthority. */
    private const string CRM_OWNED_KEY_PATTERN = '/^(?:sales|tasks|projects|org|sp|vert(?:_[a-z0-9_]+)?)\.[a-z][a-z0-9_]{1,47}$/D';

    private const string UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';

    private const array PURPOSES = ['discussion_bind', 'drive_bind', 'feed_attach', 'rag_citation', 'relation_link'];

    /**
     * @param Closure(): iterable<ConnectionInterface> $activeConnections every instantiated DB connection (S04 probe)
     */
    public function __construct(
        private WireProtocol $protocol,
        private WireTransportInterface $transport,
        private Closure $activeConnections,
    ) {}

    public static function fromEnvironment(DatabaseManager $database): self
    {
        $headers = new WireHeaderConfig('FlexCrm', 'messenger', ['central', 'crm', 'files', 'messenger', 'feed', 'ai'], 'central');
        $keys = new MountedWireKeys(new FileSecrets((string) (getenv('MESSENGER_WIRE_KEY_DIR') ?: '/run/secrets/messenger/wire')));
        $transport = new CurlWireTransport([
            self::AUDIENCE_CELL => (string) getenv('FLEXCRM_CRM_WIRE_ORIGIN'),
        ], curl_init(...), curl_exec(...));

        return new self(new WireProtocol($headers, $keys), $transport, $database->getConnections(...));
    }

    public function resolveAccessBatch(MessengerAccess $access, string $purpose, array $refs, int $parentRemainingMs): array
    {
        // 1. Caller admission strictly before any I/O: no Wire RPC below 201 ms, and no clamping of the budget.
        if ($parentRemainingMs < self::CALLER_MIN_BUDGET_MS) {
            throw new DomainProblem(
                category: ProblemCategory::Timeout,
                errorCode: 'messenger.entity_authority_budget_exhausted',
                detail: sprintf('Parent deadline budget %d ms is below the %d ms EntityAuthority caller minimum.', $parentRemainingMs, self::CALLER_MIN_BUDGET_MS),
                context: ['remaining_ms' => $parentRemainingMs, 'required_ms' => self::CALLER_MIN_BUDGET_MS],
                retryable: true,
                httpStatusOverride: 504,
            );
        }
        if (! in_array($purpose, self::PURPOSES, true)) {
            throw new DomainProblem(ProblemCategory::Validation, 'messenger.validation_failed', 'Unknown EntityAuthority purpose.');
        }

        // 2. S04: external I/O is forbidden inside any open database transaction.
        foreach (($this->activeConnections)() as $connection) {
            ExternalIoGuard::assertOutsideTransaction($connection, 'wire:'.self::AUDIENCE_CELL.'.'.self::OPERATION);
        }

        $items = [];
        foreach ($refs as $ref) {
            $type = $ref['type'];
            $id = $ref['id'];
            if (preg_match(self::CRM_OWNED_KEY_PATTERN, $type) !== 1 || preg_match(self::UUID_PATTERN, $id) !== 1) {
                continue;
            }
            $item = ['type' => $type, 'id' => $id];
            if (isset($ref['min_acl_version'])) {
                $item['min_acl_version'] = max(0, (int) $ref['min_acl_version']);
            }
            $items[$type.':'.$id] = $item;
        }
        if ($items === []) {
            return [];
        }
        if ($access->wireClaims === null) {
            throw self::unavailable();
        }

        // 3. Budget propagation: the chassis deducts the 50 ms hop overhead from the parent remainder.
        $budget = WireDeadlineBudget::start($parentRemainingMs);
        $client = new WireClient($this->protocol, $this->transport, $this->activeConnections);
        $claims = array_replace($access->wireClaims, ['audience_cell' => self::AUDIENCE_CELL, 'company_mode' => ScopeMode::Scoped->value]);

        $decisions = [];
        foreach (array_chunk($items, self::MAX_BATCH_ITEMS, preserve_keys: true) as $chunk) {
            try {
                $receipt = $client->call(
                    new WireOperation(self::OPERATION, 'POST', self::PATH, mutation: false),
                    WireContext::fromClaims($claims, $this->protocol->headers),
                    (string) Uuid::uuid7(),
                    null,
                    json_encode(['purpose' => $purpose, 'items' => array_values($chunk)], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                    budget: $budget,
                );
            } catch (DomainProblem $problem) {
                throw $problem;
            } catch (Throwable) {
                throw self::unavailable();
            }
            $results = $receipt->result->outcome === WireOutcome::Applied ? ($receipt->result->data->results ?? null) : null;
            if (! is_array($results)) {
                throw self::unavailable();
            }
            foreach ($results as $result) {
                $decision = self::decision($result);
                $key = $decision['key'];
                if (! isset($chunk[$key])) {
                    throw self::unavailable();
                }
                unset($decision['key']);
                $decisions[$key] = $decision;
            }
            foreach (array_keys($chunk) as $key) {
                if (! isset($decisions[$key])) {
                    throw self::unavailable();
                }
            }
        }

        return $decisions;
    }

    /**
     * @return array{key: string, visible: bool, allowed_actions: list<string>, acl_version: ?int, lifecycle_state: ?string}
     */
    private static function decision(mixed $result): array
    {
        if (! $result instanceof stdClass || ! is_string($result->type ?? null) || ! is_string($result->id ?? null)
            || ! is_bool($result->visible ?? null) || ! is_array($result->allowed_actions ?? null)) {
            throw self::unavailable();
        }
        $actions = [];
        foreach ($result->allowed_actions as $action) {
            if (! is_string($action)) {
                throw self::unavailable();
            }
            $actions[] = $action;
        }
        $aclVersion = $result->acl_version ?? null;
        $lifecycle = $result->lifecycle_state ?? null;
        if (($aclVersion !== null && ! is_int($aclVersion)) || ($lifecycle !== null && ! is_string($lifecycle))) {
            throw self::unavailable();
        }
        if (! $result->visible && ($actions !== [] || $aclVersion !== null || $lifecycle !== null || ($result->principal_group_urn ?? null) !== null)) {
            // A hidden answer that leaks fields violates the anti-oracle contract: never trust it.
            throw self::unavailable();
        }

        return [
            'key' => $result->type.':'.$result->id,
            'visible' => $result->visible,
            'allowed_actions' => $actions,
            'acl_version' => $aclVersion,
            'lifecycle_state' => $lifecycle,
        ];
    }

    private static function unavailable(): DomainProblem
    {
        return new DomainProblem(
            ProblemCategory::Unavailable,
            'messenger.entity_authority_unavailable',
            'Entity authority is unavailable.',
            legacyCode: 'acl_authority_unavailable',
        );
    }
}
