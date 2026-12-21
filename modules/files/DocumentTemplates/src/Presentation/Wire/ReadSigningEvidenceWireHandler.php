<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Presentation\Wire;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireResult;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Repositories\SigningEvidenceRepository;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;

final readonly class ReadSigningEvidenceWireHandler
{
    public const string PATH = '/internal/v1/files/signing-evidence/status';
    public const string OPERATION = 'files.signing.evidence.status';

    public function __construct(private SigningEvidenceRepository $repository) {}

    /**
     * @return array{operationId: string, envelopeRef: string, attemptRef: string, receiptRef: string}
     */
    public static function validate(WireCall $call): array
    {
        $identity = $call->context;
        if ($call->operation->name !== self::OPERATION
            || $call->operation->path !== self::PATH
            || $identity->issuerCell !== 'crm'
            || $identity->audienceCell !== 'files'
            || $identity->scopeMode !== ScopeMode::Scoped
            || $identity->scopeId === null) {
            throw new WireError('signing_evidence_denied', 403, 'Signing evidence status is not permitted.');
        }

        $payload = $call->payload();
        $allowed = ['operationId', 'envelopeRef', 'attemptRef', 'receiptRef'];
        if (array_diff(array_keys((array) $payload), $allowed) !== []) {
            throw new WireError('invalid_signing_evidence_status_request', 422, 'Unexpected fields in status request.');
        }

        $out = [];
        foreach ($allowed as $field) {
            $value = $payload->{$field} ?? null;
            if (!is_string($value) || !Str::isUuid($value)) {
                throw new WireError('invalid_signing_evidence_status_request', 422, 'Invalid '.$field.'.');
            }
            $out[$field] = strtolower($value);
        }

        return $out;
    }

    public function execute(WireCall $call, Connection $db, ScopeContext $scope): WireResult
    {
        $query = self::validate($call);
        $companyId = $scope->scopeId;
        if ($companyId === null) {
            throw new WireError('signing_evidence_denied', 403, 'Company scope is required.');
        }

        // 1. Check persisted signing_evidence row by (company_id, operation_id).
        $row = $this->repository->findByOperationId($db, $companyId, $query['operationId']);
        if ($row !== null) {
            if ($row['envelope_id'] !== $query['envelopeRef']) {
                throw new WireError('signing_evidence_not_found', 404, 'Signing evidence not found.');
            }
            if ($row['attempt_id'] !== $query['attemptRef'] || $row['receipt_id'] !== $query['receiptRef']) {
                throw new WireError('signing_evidence_conflict', 409, 'Signing evidence correlation mismatch.');
            }

            return WireResult::applied((object) [
                'evidenceRef' => $row['id'],
                'state' => 'verified',
            ], 200);
        }

        // 2. Check Wire command receipt for terminal invalid outcomes (no evidence row written).
        $receipt = $db->selectOne(
            <<<'SQL'
            SELECT status_code, response_body, request_payload
            FROM files.files_wire_commands
            WHERE operation_name = ? AND operation_id = ?::uuid
            LIMIT 1
            SQL,
            [RecordSigningEvidenceWireHandler::OPERATION, $query['operationId']],
        );

        if ($receipt !== null && (int) ($receipt->status_code ?? 0) === 200) {
            $req = is_string($receipt->request_payload ?? null) ? json_decode($receipt->request_payload, true) : null;
            $res = is_string($receipt->response_body ?? null) ? json_decode($receipt->response_body, true) : null;
            if (is_array($req) && is_array($res) && ($res['state'] ?? null) === 'invalid') {
                if (strtolower((string) ($req['envelopeRef'] ?? '')) !== $query['envelopeRef']) {
                    throw new WireError('signing_evidence_not_found', 404, 'Signing evidence not found.');
                }
                if (strtolower((string) ($req['attemptRef'] ?? '')) !== $query['attemptRef']
                    || strtolower((string) ($req['receiptRef'] ?? '')) !== $query['receiptRef']) {
                    throw new WireError('signing_evidence_conflict', 409, 'Signing evidence correlation mismatch.');
                }

                return WireResult::applied((object) [
                    'state' => 'invalid',
                    'reasonCode' => (string) ($res['reasonCode'] ?? 'artifact_unavailable'),
                ], 200);
            }
        }

        throw new WireError('signing_evidence_not_found', 404, 'Signing evidence not found.');
    }
}
