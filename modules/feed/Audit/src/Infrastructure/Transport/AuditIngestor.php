<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure\Transport;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Outbox\Contracts\ConsumedDelivery;
use FlexChassis\Outbox\Contracts\ConsumerHandlerInterface;
use FlexCrm\Modules\Audit\Application\Actions\AppendAuditRecordAction;
use FlexCrm\Modules\Audit\Application\Actions\AppendEncryptedAuditRecordAction;
use FlexCrm\Modules\Audit\Domain\AuditRedactor;
use FlexCrm\Modules\Audit\Infrastructure\Security\AuditEncryptionPolicy;
use Ramsey\Uuid\Uuid;
use RuntimeException;

final readonly class AuditIngestor implements ConsumerHandlerInterface
{
    public const string CONSUMER = 'events_audit';

    /** @param \Closure(?string): ScopeContext $scopeForCompany */
    public function __construct(private AppendAuditRecordAction $append, private \Closure $scopeForCompany,
        private ?AuditEncryptionPolicy $policy = null, private ?AppendEncryptedAuditRecordAction $encrypted = null) {}

    public function consumerName(): string
    {
        return self::CONSUMER;
    }

    public function handle(ConsumedDelivery $delivery): void
    {
        $event = $delivery->envelope;
        $scope = ($this->scopeForCompany)($event->scopeId);
        if ($scope->accountId !== $event->accountId || $scope->scopeId !== $event->scopeId
            || !$scope->scopeMode->isSystem() || $delivery->eventId !== $event->eventId) {
            throw new RuntimeException('Outbox delivery does not match the audit worker tenant.');
        }

        $inputHash = hash('sha256', json_encode([
            $event->eventType, $event->producerCell, $event->originScopeType, $event->originScopeId,
            $event->actorType, $event->actorId, $event->activeRoleId, $event->traceparent, $event->payloadSha256,
        ], JSON_THROW_ON_ERROR));
        if ($this->append->replay($scope, $event->eventId, $inputHash) !== null) {
            return;
        }
        $originScopes = ['control_plane', 'account', 'company', 'department', 'entity', 'vertical'];
        if (!in_array($event->originScopeType, $originScopes, true)
            || preg_match('/\A[A-Za-z0-9:._-]{1,128}\z/', $event->originScopeId) !== 1) {
            throw new \InvalidArgumentException('Audit outbox event carries invalid origin scope metadata.');
        }
        [$action, $entityType] = \FlexCrm\Modules\Audit\Domain\AuditEventNames::resolveForCell(
            $event->producerCell,
            $event->eventType,
        );
        $input = [
            'action' => $action,
            'entity_type' => $entityType,
            'entity_id' => AuditRedactor::uuid($event->originScopeId) ? $event->originScopeId : Uuid::uuid5(
                $event->accountId,
                implode("\0", ['flexcrm.audit.origin.v1', $event->producerCell, $event->originScopeType, $event->originScopeId]),
            )->toString(),
            'before_diff' => $event->payload['before_diff'] ?? null,
            'after_diff' => $event->payload['after_diff'] ?? null,
            'pii_subject_id' => $event->payload['pii_subject_id'] ?? null,
        ];
        if ($event->producerCell === 'crm' && in_array($event->eventType, ['access.assignment.granted', 'access.assignment.revoked'], true)) {
            $assignment = $event->payload['assignment_id'] ?? null;
            $role = $event->payload['role_id'] ?? null;
            if ($event->scopeId === null || ($event->payload['company_id'] ?? null) !== $event->scopeId
                || !is_string($assignment) || !UuidV7::isValid($assignment) || !is_string($role) || !UuidV7::isValid($role)) {
                throw new \InvalidArgumentException('Invalid assignment audit identity.');
            }
            $basis = ['assignment_id' => $assignment, 'role_id' => $role];
            $input['entity_id'] = $assignment;
            $input['before_diff'] = $event->eventType === 'access.assignment.revoked' ? $basis : null;
            $input['after_diff'] = $event->eventType === 'access.assignment.granted' ? $basis : null;
            $input['pii_subject_id'] = null;
        }
        $actor = [
            'type' => $event->actorType, 'id' => $event->actorId, 'active_role_id' => $event->activeRoleId,
        ];
        $subject = $event->actorType === 'anonymous' ? null : $this->policy?->subject($scope, $input);
        if ($subject !== null) {
            $encrypted = $this->encrypted ?? throw new RuntimeException('Audit subject encryption is unavailable.');
            $row = $encrypted->prepare($scope, $input, $event->eventId, $subject, $actor, $event->traceparent, $inputHash);
            $this->append->appendPrepared($scope, $row, $inputHash);

            return;
        }
        $this->append->handle($scope, $input, $event->eventId, $actor, $event->traceparent, $inputHash);
    }
}
