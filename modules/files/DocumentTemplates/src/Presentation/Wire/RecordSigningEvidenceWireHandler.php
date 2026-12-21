<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Presentation\Wire;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireResult;
use FlexCrm\Modules\DocumentTemplates\Application\Actions\RecordSigningEvidenceAction;
use FlexCrm\Modules\DocumentTemplates\Application\Dtos\RecordSigningEvidenceInput;
use Illuminate\Database\Connection;

final readonly class RecordSigningEvidenceWireHandler
{
    public const string PATH = '/internal/v1/files/signing-evidence/verify-and-record';
    public const string OPERATION = 'files.signing.evidence.record';

    public function __construct(private RecordSigningEvidenceAction $action) {}

    public static function validate(WireCall $call): RecordSigningEvidenceInput
    {
        $identity = $call->context;
        if ($call->operation->name !== self::OPERATION
            || $call->operation->path !== self::PATH
            || $identity->issuerCell !== 'crm'
            || $identity->audienceCell !== 'files'
            || $identity->scopeMode !== ScopeMode::Scoped
            || $identity->scopeId === null) {
            throw new WireError('signing_evidence_denied', 403, 'Signing evidence recording is not permitted.');
        }

        return RecordSigningEvidenceInput::fromPayload($call->payload());
    }

    /**
     * @return array{ok: bool, reasonCode: ?string}
     */
    public function verifyOutsideTransaction(Connection $db, WireCall $call): array
    {
        $input = self::validate($call);

        return $this->action->verifyBytesOutsideTransaction($db, $input);
    }

    /**
     * @param array{ok: bool, reasonCode: ?string} $verification
     */
    public function execute(WireCall $call, Connection $db, ScopeContext $scope, array $verification): WireResult
    {
        $input = self::validate($call);
        $result = $this->action->recordInTransaction($db, $scope, $input, $verification);

        return WireResult::applied((object) $result, 200);
    }
}
