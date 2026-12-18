<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Infrastructure;

use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Notifications\Domain\NotificationInput;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use RuntimeException;
use Throwable;
use FlexChassis\Runtime\SafeTenantRuntime;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityAclAuthority;
use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityReference;
use Ramsey\Uuid\Uuid;

final class NotificationProcessScope
{
    public function worker(): ScopeContext
    {
        $incarnation = $this->required('INCARNATION');

        return new ScopeContext('flexcrm', NotificationInput::uuid($this->required('ACCOUNT_ID')), $incarnation,
            null, ScopeMode::System, [], null, null,
            SchemaSearchPath::from(['comms', 'social', 'audit', 'integration', 'ext', 'pg_temp']),
            scopeGucNoun: 'company', binding: new TenantBindingExpectation(
                $this->required('RESOURCE_REF'), $incarnation, $this->required('RECOVERY_GENERATION'),
            ), statementTimeoutMs: 2000);
    }

    public function wire(WireCall $call): ScopeContext
    {
        $process = $this->worker();
        $identity = $call->context;
        if ($identity->accountId !== $process->accountId || $identity->incarnation !== $process->incarnation
            || $identity->scopeId === null || $identity->activeRoleId === null || $identity->scopeMode->isSystem()
            || $call->operationId !== $call->idempotencyKey) {
            throw new WireError('notification_scope_denied', 403, 'The signed command does not match the Comms tenant and company.');
        }

        return new ScopeContext('flexcrm', $process->accountId, $process->incarnation, $identity->scopeId,
            $identity->scopeMode, [$identity->scopeId], $identity->actorId, $identity->activeRoleId,
            $process->searchPath, activeRoleSlug: $identity->activeRoleSlug, scopeGucNoun: 'company', binding: $process->binding,
            statementTimeoutMs: $call->deadline->statementTimeoutMs());
    }

    /** Rebuild only the recipient session reference captured from that user's verified inbox request. */
    public function recipient(ScopeContext $worker, string $company, string $recipient, array $reference): MessengerAccess
    {
        if (!$worker->scopeMode->isSystem() || $worker->binding === null
            || $reference['incarnation'] !== $worker->incarnation
            || $reference['recovery_generation'] !== $worker->binding->recoveryGeneration) {
            throw new RuntimeException('Recipient authority belongs to another tenant generation.');
        }
        $scope = new ScopeContext('flexcrm', $worker->accountId, $worker->incarnation, $company,
            ScopeMode::Scoped, [$company], $recipient, $reference['role_id'],
            SchemaSearchPath::from(['messenger', 'notifications', 'integration', 'ext']),
            extensionGucs: [
                'messenger.incarnation' => $worker->incarnation,
                'messenger.recovery_generation' => $worker->binding->recoveryGeneration,
                'messenger.admission_permission' => 'notifications.inbox.view',
                'messenger.recipient_session_id' => $reference['session_id'],
            ], activeRoleSlug: $reference['role_slug'], scopeGucNoun: 'company', binding: $worker->binding,
            statementTimeoutMs: 2000);
        $claims = [
            'account_id' => $scope->accountId, 'incarnation' => $scope->incarnation, 'company_id' => $company,
            'company_mode' => $scope->scopeMode->value, 'actor_id' => $recipient,
            'active_role_id' => $scope->activeRoleId, 'active_role_slug' => $scope->activeRoleSlug,
            'role_revision' => $reference['role_revision'], 'policy_epoch' => $reference['policy_epoch'],
            'access_epoch' => $reference['access_epoch'],
            'org_epoch' => max($reference['org_scope_epoch'], $reference['hierarchy_epoch']),
            'issuer_cell' => 'messenger', 'audience_cell' => 'crm', 'issued_at_unix_ms' => (int) (microtime(true) * 1000),
            'nonce' => bin2hex(random_bytes(16)), 'hop_count' => 0,
        ];

        return new MessengerAccess($scope, false, ['notifications.inbox.view'], $claims);
    }

    /** System discovery supplies IDs only. The CRM owner verifies each observed recipient session. */
    public function verifiedRecipient(DatabaseManager $database, SafeTenantRuntime $runtime, ScopeContext $worker, string $company, string $recipient, ?string &$verifiedSnapshot = null): ?MessengerAccess
    {
        $verifiedSnapshot = null;
        $db = $database->connection('pgsql');
        if (!$worker->scopeMode->isSystem() || $worker->binding === null || $db->getConfig('username') !== 'messenger_worker') {
            throw new RuntimeException('Recipient discovery requires a bound worker.');
        }
        try {
            $verified = null;
            $observed = hash_init('sha256');
            foreach ($this->recipientReferences($db, $runtime, $worker, $company, $recipient) as $row) {
                hash_update($observed, json_encode([$row->session_id, $row->observed_at, $row->proof_ref], JSON_THROW_ON_ERROR));
                $reference = json_decode($row->proof_ref, true, flags: JSON_THROW_ON_ERROR);
                if (!is_array($reference) || ($reference['session_id'] ?? null) !== $row->session_id) {
                    return null;
                }
                $access = $this->recipient($worker, $company, $recipient, $reference);
                $accepted = $this->verifyRecipient($db, $runtime, $access, $reference);
                if ($accepted === null) {
                    return null;
                }
                if ($accepted) {
                    if ($verified !== null) {
                        return null;
                    }
                    $verified = $access;
                }
            }
            if ($verified === null) {
                return null;
            }

            // Owner verification uses separate scoped transactions. Re-scan the
            // same ordered set and fail closed if a reference appeared or changed.
            $current = hash_init('sha256');
            foreach ($this->recipientReferences($db, $runtime, $worker, $company, $recipient) as $row) {
                hash_update($current, json_encode([$row->session_id, $row->observed_at, $row->proof_ref], JSON_THROW_ON_ERROR));
            }

            $snapshot = hash_final($observed);
            if (!hash_equals($snapshot, hash_final($current))) {
                return null;
            }
            $verifiedSnapshot = $snapshot;

            return $verified;
        } catch (Throwable) {
            return null;
        }
    }

    /** Read a bounded page in system scope, with no total limit on historical references. */
    private function recipientReferences(Connection $db, SafeTenantRuntime $runtime, ScopeContext $worker, string $company, string $recipient): iterable
    {
        $after = null;
        do {
            $page = $runtime->run($db, $worker, static function (Connection $connection) use ($worker, $company, $recipient, $after): array {
                $query = $connection->table('notifications.ntf_recipient_authorities')->useWritePdo()->where([
                    'account_id' => $worker->accountId, 'company_id' => $company, 'user_id' => $recipient,
                ]);
                if ($after !== null) {
                    $query->where('session_id', '>', $after);
                }

                return $query->orderBy('session_id')->limit(32)->get(['session_id', 'observed_at', 'proof_ref'])->all();
            });
            foreach ($page as $row) {
                $after = $row->session_id;
                yield $row;
            }
        } while (count($page) === 32);
    }

    /** Recheck the whole observed set under the recipient advisory lock in the worker transaction. */
    public function recipientSnapshot(Connection $db, ScopeContext $worker, string $company, string $recipient): string
    {
        if (!$worker->scopeMode->isSystem() || $worker->binding === null || $db->getConfig('username') !== 'messenger_worker'
            || $db->transactionLevel() < 1) {
            throw new RuntimeException('Recipient snapshot requires a bound worker transaction.');
        }
        $hash = hash_init('sha256');
        $after = null;
        do {
            $query = $db->table('notifications.ntf_recipient_authorities')->useWritePdo()->where([
                'account_id' => $worker->accountId, 'company_id' => $company, 'user_id' => $recipient,
            ]);
            if ($after !== null) {
                $query->where('session_id', '>', $after);
            }
            $page = $query->orderBy('session_id')->limit(32)->get(['session_id', 'observed_at', 'proof_ref']);
            foreach ($page as $row) {
                $after = $row->session_id;
                hash_update($hash, json_encode([$row->session_id, $row->observed_at, $row->proof_ref], JSON_THROW_ON_ERROR));
            }
        } while ($page->count() === 32);

        return hash_final($hash);
    }

    private function verifyRecipient(Connection $db, SafeTenantRuntime $runtime, MessengerAccess $access, array $reference): ?bool
    {
        $scope = $access->scope;

        return $runtime->run($db, $scope, static function (Connection $connection) use ($scope, $reference): ?bool {
            $owner = $connection->scalar(<<<'SQL'
                SELECT access.verify_notification_recipient_v1(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, incarnation::text, recovery_generation::text)
                  FROM public.tenant_binding
                 WHERE singleton AND protocol = 'tenant.binding/1' AND owner_id = 'tenant-postgres'
                   AND plane_kind = 'tenant_data' AND resource_ref = 'account:' || account_id::text AND account_id = ?
                SQL, [
                    $scope->accountId, $scope->scopeId, $scope->actorId, $scope->activeRoleId,
                    $reference['session_id'], $reference['assignment_id'], $reference['role_revision'], $reference['session_epoch'],
                    $reference['access_epoch'], $reference['org_scope_epoch'], $reference['hierarchy_epoch'], $reference['policy_epoch'],
                    'notifications.inbox.view', $scope->accountId,
                ], false);

            // NULL is distinct from a definite denial (including lock contention
            // or absence of the expected physical binding row).
            return is_bool($owner) ? $owner : null;
        });
    }

    public function target(string $payload): ?EntityReference
    {
        $value = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
        $target = match ($value['source'] ?? 'tasks') {
            'tasks' => ['task', $value['task_id'] ?? null],
            'files' => ['document', $value['node_id'] ?? null],
            default => null,
        };
        if ($target === null || !is_string($target[1]) || !Uuid::isValid($target[1])) {
            return null;
        }

        return new EntityReference($target[0], $target[1]);
    }

    public function permitted(EntityAclAuthority $authority, MessengerAccess $access, string $payload): ?bool
    {
        try {
            $target = $this->target($payload);
            if ($target === null) {
                return false;
            }

            return $authority->checkBatch($access, [$target])[$target->key()] ?? null;
        } catch (Throwable) {
            return null;
        }
    }

    private function required(string $name): string
    {
        $value = getenv('FLEXCRM_NOTIFICATIONS_TENANT_'.$name);
        if (!is_string($value) || $value === '') {
            throw new RuntimeException('An explicit Notifications tenant binding is required.');
        }

        return $value;
    }
}
