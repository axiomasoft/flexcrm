<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Access;

use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Runtime\Wire\MountedWireKeys;
use FlexChassis\Wire\Client\CurlWireTransport;
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Wire\WireOutcome;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityAclAuthority;
use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityAccessDecision;
use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityReference;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use FlexCrm\Modules\Messenger\Domain\MessengerProblem;
use Illuminate\Database\DatabaseManager;
use Ramsey\Uuid\Uuid;
use stdClass;
use Throwable;

final readonly class WireEntityAclAuthority implements EntityAclAuthority
{
    public function __construct(private DatabaseManager $database) {}

    public function evaluate(MessengerAccess $access, EntityReference $entity, bool $provisioning): EntityAccessDecision
    {
        [$cell, $check] = $this->check($entity);
        $result = $this->call($access, $cell, 'evaluate', $check, hrtime(true) + 150_000_000);
        if (!is_bool($result->allowed ?? null)) {
            throw $this->unavailable();
        }
        if ($result->allowed && $access->scope->scopeMode !== ScopeMode::Scoped && ($result->company_id ?? null) !== $access->companyId) {
            throw $this->unavailable();
        }
        $archived = $result->archived ?? null;
        if ($provisioning && $result->allowed && $entity->type === 'deal' && $archived === null
            && $access->scope->scopeMode === ScopeMode::Scoped) {
            // The current CRM deal evaluator excludes archived deals in SQL.
            // Its narrower response proves only the admitted caller may follow.
            return new EntityAccessDecision(true, false, [$access->actorId => 'participant']);
        }
        $subscribers = [];
        if ($provisioning && $result->allowed && $archived === false) {
            $initial = $result->initial_subscribers ?? null;
            if (!is_array($initial) || count($initial) > 500) {
                throw $this->unavailable();
            }
            foreach ($initial as $subscriber) {
                if (!EntityReference::isUuid($subscriber->user_id ?? null)
                    || !in_array($subscriber->reason ?? null, ['creator', 'owner', 'assignee', 'watcher', 'participant'], true)) {
                    throw $this->unavailable();
                }
                $subscribers[$subscriber->user_id] = $subscriber->reason;
            }
        }

        return new EntityAccessDecision($result->allowed, is_bool($archived) ? $archived : null, $subscribers);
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
                foreach ($batch as $key => $unused) {
                    if (!is_bool($results->{$key}->allowed ?? null)) {
                        throw $this->unavailable();
                    }
                    $decisions[$key] = $results->{$key}->allowed && ($access->scope->scopeMode === ScopeMode::Scoped
                        || ($results->{$key}->company_id ?? null) === $access->companyId);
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
            $headers = new WireHeaderConfig('FlexCrm', 'comms', signatureSuffix: 'Context-Sig');
            $keys = new MountedWireKeys(new FileSecrets((string) (getenv('COMMS_WIRE_KEY_DIR') ?: '/run/secrets/comms/wire')));
            $transport = new CurlWireTransport([
                'crm' => (string) getenv('FLEXCRM_CRM_WIRE_ORIGIN'),
                'files' => (string) getenv('FLEXCRM_FILES_WIRE_ORIGIN'),
            ], curl_init(...), curl_exec(...));
            $client = new WireClient(new WireProtocol($headers, $keys), new BoundedAclWireTransport($transport, $deadline), $this->database->getConnections(...));
            $claims = array_replace($access->wireClaims, ['audience_cell' => $cell]);
            $path = $cell === 'crm' ? '/internal/v1/access/' : '/internal/v1/vaulter/access/';
            // The chassis reserves 150ms on receipt. The transport separately caps the actual call.
            $receipt = $client->call(
                new WireOperation($cell.'.access.'.$operation, 'POST', $path.$operation, mutation: false),
                WireContext::fromClaims($claims, $headers), (string) Uuid::uuid7(), null, json_encode($body, JSON_THROW_ON_ERROR),
                budget: WireDeadlineBudget::start(250),
            );
            if (hrtime(true) < $deadline && $receipt->result->outcome === WireOutcome::Applied && $receipt->result->data !== null) {
                return $receipt->result->data;
            }
        } catch (Throwable) {
            throw $this->unavailable();
        }

        throw $this->unavailable();
    }

    private function unavailable(): MessengerProblem
    {
        return new MessengerProblem(503, 'acl_authority_unavailable');
    }
}
