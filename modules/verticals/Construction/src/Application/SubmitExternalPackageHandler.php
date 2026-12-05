<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Application;

use Closure;
use FlexChassis\Kernel\Database\TransactionState;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Verticals\Construction\Infrastructure\Egress\AiGatewayProxymaClient;
use FlexCrm\Verticals\Construction\Infrastructure\Eloquent\ConstructionRepository;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Symfony\Component\HttpKernel\Exception\{ConflictHttpException, NotFoundHttpException};
use Throwable;

final readonly class SubmitExternalPackageHandler
{
    public function __construct(private AccessPipeline $access, private AiGatewayProxymaClient $gateway) {}

    /** The caller supplies the approved immutable Files revision and its loaded detached signature at Tx0. */
    public function prepare(WireContext $context, string $id, string $blobRef, string $payload, string $signature): array
    {
        if ($blobRef === '' || $payload === '' || $signature === '') {
            throw new ConflictHttpException('An immutable package payload, signature reference, and detached UKЭП signature are required.');
        }
        $draft = $this->authorized($context, true, $id, fn (Connection $db) => $this->row($db, $context, $id)->first());
        if ($draft === null || $draft->status !== 'draft' || $draft->signature_blob_ref !== $blobRef
            || !hash_equals($draft->payload_sha256, hash('sha256', $payload))) {
            throw new ConflictHttpException('The uploaded package or signature reference differs from the draft.');
        }
        $thumbprint = $this->gateway->verify($context, $id, $payload, $signature);
        $this->authorized($context, true, $id, function (Connection $db) use ($context, $id, $blobRef, $draft): void {
            if ($this->row($db, $context, $id)->where('status', 'draft')->where('signature_blob_ref', $blobRef)
                ->where('payload_sha256', $draft->payload_sha256)->update(['status' => 'queued']) !== 1) {
                throw new ConflictHttpException('The Construction draft changed during signature verification.');
            }
        });
        return ['status' => 'hitl_pending', 'signature_cert_thumbprint' => $thumbprint];
    }

    public function execute(WireContext $context, string $id, string $payload, string $signature): string
    {
        if ($payload === '' || $signature === '') {
            throw new ConflictHttpException('A non-empty package payload and detached UKЭП signature are required.');
        }
        $digest = hash('sha256', $payload);
        try {
            $claim = $this->authorized($context, true, $id, function (Connection $db) use ($context, $id, $digest, $signature): object {
                $query = $this->row($db, $context, $id);
                $row = (clone $query)->lock('FOR UPDATE NOWAIT')->first() ?? throw new NotFoundHttpException();
                if ($row->status !== 'queued' || $row->pxm_permit_id !== null || $row->signature_blob_ref === null
                    || !hash_equals($row->payload_sha256, $digest)) {
                    throw new ConflictHttpException('The submission cannot be sent again.');
                }
                $signatureDigest = hash('sha256', $signature);
                $signatureBinding = $db->scalar("SELECT pg_catalog.set_config('flexcrm.construction_signature_sha256', ?, true)",
                    [$signatureDigest], false);
                if ($signatureBinding !== $signatureDigest) {
                    throw new ConflictHttpException('The signature binding could not be established.');
                }
                $permit = $db->scalar(
                    'SELECT ai_pxm.claim_send_locked_v1(?::text, ?::text, ?::text, ?::varchar, ?::char(64), ?::int)',
                    [$row->provider_code, $row->provider_code, $id, $row->idempotency_key, $digest, 30000], false,
                );
                if (!is_string($permit) || $query->update([
                    'status' => 'unknown_reconcile', 'pxm_operation_id' => $id, 'pxm_permit_id' => $permit,
                    'pxm_endpoint_key' => $row->provider_code,
                ]) !== 1) {
                    throw new ConflictHttpException('The joint submission claim failed.');
                }
                // Persist uncertainty before returning the post-commit dispatch ticket.
                return (object) ['permit' => $permit, 'key' => $row->idempotency_key];
            });
        } catch (QueryException $failure) {
            throw match ((string) $failure->getCode()) {
                'P9602' => new WireError('construction_budget_exhausted', 429, 'Construction egress budget is exhausted.', true, 6),
                'P9601', '55P03', '23505' => new ConflictHttpException('The Construction route or claim is unavailable.'),
                '42501' => new AuthorizationException('A consumed AgenTools confirmation is required.'),
                default => $failure,
            };
        }

        try {
            $status = $this->gateway->execute($context, $id, $claim->key, $claim->permit, $payload, $signature);
            if ($status === 'sent') {
                $this->authorized($context, true, $id, fn (Connection $db): int => $this->row($db, $context, $id)
                    ->where('status', 'unknown_reconcile')->where('pxm_permit_id', $claim->permit)->update(['status' => 'sent']));
            }
            return $status;
        } catch (Throwable) {
            return 'unknown_reconcile';
        }
    }

    /**
     * End-to-end submission entrypoint used by MCP `construction.external.submit_package`:
     * verifies per-package authorization and UKЭП signature, queues if still draft, then claims and dispatches.
     *
     * @return array{submission_id: string, status: string}
     */
    public function dispatchSignedPackage(
        WireContext $context,
        string $id,
        string $blobRef,
        string $payload,
        string $signature,
        bool $alreadyQueued = false,
    ): array {
        if (!$alreadyQueued) {
            $this->prepare($context, $id, $blobRef, $payload, $signature);
        }

        return [
            'submission_id' => $id,
            'status' => $this->execute($context, $id, $payload, $signature),
        ];
    }

    public function reconcile(WireContext $context, string $id): string
    {
        $row = $this->authorized($context, false, $id, fn (Connection $db) => $this->row($db, $context, $id)
            ->where('status', 'unknown_reconcile')->first()) ?? throw new NotFoundHttpException();
        if ($row->pxm_permit_id === null || $row->pxm_operation_id !== $id) {
            throw new ConflictHttpException('The submission has no reconciliation identity.');
        }
        return $this->gateway->reconcile($context, $id, $row->idempotency_key, $row->pxm_permit_id);
    }

    private function authorized(WireContext $context, bool $submit, string $submissionId, Closure $work): mixed
    {
        if ($context->issuerCell !== 'crm' || $context->audienceCell !== 'ai'
            || $context->scopeMode !== ScopeMode::Scoped || $context->scopeId === null
            || !UuidV7::isValid($submissionId)) {
            throw new AuthorizationException();
        }
        $authorization = $this->access->prepare(
            $submit ? 'cns.external.submit' : 'cns.external.view',
            [],
            'vert.construction.external_submit',
            $submit ? ['submission_id' => $submissionId] : null,
            resource: [
                'entity_type' => 'vert_construction.cns_external_submissions',
                'entity_id' => $submissionId,
                'company_id' => $context->scopeId,
            ],
        );
        if ($authorization->accountId !== $context->accountId || $authorization->companyId !== $context->scopeId
            || $authorization->actorId !== $context->actorId || $authorization->activeRoleId !== $context->activeRoleId
            || $authorization->activeRoleSlug !== $context->activeRoleSlug || $authorization->roleRevision !== $context->roleRevision
            || $authorization->policyEpoch !== $context->policyEpoch || $authorization->accessEpoch !== $context->accessEpoch
            || $authorization->orgScopeEpoch !== $context->orgEpoch || $authorization->staleEntitlements
            || $authorization->activeRoleSlug === 'cns_subcontractor_viewer'
            || !in_array($authorization->dataScope, ['company', 'holding_all', 'holding_subtree'], true)
            || !in_array($authorization->companyId, $authorization->companyScopeIds, true)
            || $authorization->condition !== [] || $authorization->stageScope !== []
            || !$authorization->connection instanceof Connection || TransactionState::isOpen($authorization->connection)) {
            throw new AuthorizationException();
        }
        $result = $this->access->execute($authorization, static function (Connection $db) use ($authorization, $work): mixed {
            if ($db !== $authorization->connection || $db->transactionLevel() !== 1) {
                throw new AuthorizationException();
            }
            return $work($db);
        });
        if (TransactionState::isOpen($authorization->connection)) {
            throw new ConflictHttpException('The Construction transaction has not committed.');
        }
        return $result;
    }

    private function row(Connection $db, WireContext $context, string $id): Builder
    {
        if (!UuidV7::isValid($id) || $context->scopeId === null) {
            throw new NotFoundHttpException();
        }
        return ConstructionRepository::table($db, 'external_submissions', $context->scopeId)->where('id', $id);
    }
}
