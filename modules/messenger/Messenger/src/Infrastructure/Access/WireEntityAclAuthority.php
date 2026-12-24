<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Access;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Runtime\Wire\MountedWireKeys;
use FlexChassis\Wire\Client\CurlWireTransport;
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexChassis\Wire\Client\WireTransportInterface;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireOutcome;
use FlexChassis\Wire\WireProtocol;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityAclAuthority;
use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityAccessDecision;
use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityReference;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use FlexCrm\Modules\Messenger\Infrastructure\Wire\MessengerWire;
use Illuminate\Database\DatabaseManager;
use Ramsey\Uuid\Uuid;
use stdClass;
use Throwable;

final readonly class WireEntityAclAuthority implements EntityAclAuthority
{
    public function __construct(
        private DatabaseManager $database,
        private WireProtocol $protocol,
        private WireTransportInterface $transport,
    ) {}

    public static function fromEnvironment(DatabaseManager $database): self
    {
        $headers = MessengerWire::headers();
        $keys = new MountedWireKeys(new FileSecrets((string) (getenv('MESSENGER_WIRE_KEY_DIR') ?: getenv('COMMS_WIRE_KEY_DIR') ?: '/run/secrets/messenger/wire')));
        $transport = new CurlWireTransport([
            'crm' => (string) getenv('FLEXCRM_CRM_WIRE_ORIGIN'),
            'files' => (string) getenv('FLEXCRM_FILES_WIRE_ORIGIN'),
        ], curl_init(...), curl_exec(...));

        return new self($database, new WireProtocol($headers, $keys), $transport);
    }

    public function evaluate(MessengerAccess $access, EntityReference $entity, bool $provisioning): EntityAccessDecision
    {
        [$cell, $check] = $this->check($entity);
        $result = $this->call($access, $cell, 'evaluate', $check, hrtime(true) + 150_000_000);
        if (!is_bool($result->allowed ?? null)) {
            throw $this->unavailable();
        }
        if (!$provisioning || !$result->allowed) {
            return new EntityAccessDecision($result->allowed);
        }

        // CRM excludes archived deals in the evaluator. Tasks have no archived state.
        // An allow for either entity verifies only the requesting actor as a subscriber.
        if (in_array($entity->type, ['deal', 'task'], true)) {
            return new EntityAccessDecision(true, false, [$access->actorId => 'participant']);
        }

        // The ACL decision carries no lifecycle evidence for the other entity types.
        throw $this->unavailable();
    }

    public function checkBatch(MessengerAccess $access, array $entities): array
    {
        $groups = [];
        $deadline = hrtime(true) + 150_000_000;
        foreach ($entities as $entity) {
            [$cell, $check] = $this->check($entity);
            $groups[$cell][$entity->key()] = ['ref_id' => $entity->key()] + $check;
        }
        $decisions = [];
        foreach ($groups as $cell => $checks) {
            foreach (array_chunk($checks, 200, preserve_keys: true) as $batch) {
                $results = $this->call($access, $cell, 'check_batch', ['checks' => array_values($batch)], $deadline)->results ?? null;
                if (!$results instanceof stdClass) {
                    throw $this->unavailable();
                }
                foreach (array_keys($batch) as $key) {
                    $allowed = $results->{$key}->allowed ?? null;
                    if (!is_bool($allowed)) {
                        throw $this->unavailable();
                    }
                    $decisions[$key] = $allowed;
                }
            }
        }

        return $decisions;
    }

    private function check(EntityReference $entity): array
    {
        [$cell, $type, $capability] = match ($entity->type) {
            'task' => ['crm', 'tsk_task', 'tsk.task.view'],
            'deal' => ['crm', 'crm_deal', 'crm.deal.view'],
            'company' => ['crm', 'org_company', 'org.company.view'],
            'document' => ['files', 'vaulter_document', 'vaulter.node.read'],
            'vertical_record' => ['crm', 'vertical_object', 'cns.object.view'],
            default => ['crm', 'crm_'.$entity->type, 'crm.'.$entity->type.'.view'],
        };

        return [$cell, ['capability' => $capability, 'resource_type' => $type, 'resource_id' => $entity->id]];
    }

    private function call(MessengerAccess $access, string $cell, string $operation, array $body, int $deadline): stdClass
    {
        if ($access->wireClaims === null) {
            throw $this->unavailable();
        }
        try {
            $client = new WireClient($this->protocol, new BoundedAclWireTransport($this->transport, $deadline), $this->database->getConnections(...));
            // Channel rows are bound to the active company. Holding-wide allows cannot prove that binding.
            $claims = array_replace($access->wireClaims, ['audience_cell' => $cell, 'company_mode' => ScopeMode::Scoped->value]);
            $path = $cell === 'crm' ? '/internal/v1/access/' : '/internal/v1/vaulter/access/';
            // Account for the Wire reserve and hop overhead once. The shared monotonic deadline
            // still caps the transport and all remaining batches together.
            $remaining = intdiv($deadline - hrtime(true), 1_000_000);
            if ($remaining < 1) {
                throw $this->unavailable();
            }
            $receipt = $client->call(
                new WireOperation($cell.'.access.'.$operation, 'POST', $path.$operation, mutation: false),
                WireContext::fromClaims($claims, $this->protocol->headers), (string) Uuid::uuid7(), null, json_encode($body, JSON_THROW_ON_ERROR),
                budget: WireDeadlineBudget::start($remaining + WireDeadlineBudget::RESERVE_MS + WireDeadlineBudget::HOP_OVERHEAD_MS),
            );
            if (hrtime(true) < $deadline && $receipt->result->outcome === WireOutcome::Applied && $receipt->result->data !== null) {
                return $receipt->result->data;
            }
        } catch (Throwable) {
            throw $this->unavailable();
        }

        throw $this->unavailable();
    }

    private function unavailable(): DomainProblem
    {
        return new DomainProblem(ProblemCategory::Unavailable, 'messenger.acl_authority_unavailable', 'Entity ACL authority is unavailable.', legacyCode: 'acl_authority_unavailable');
    }
}
