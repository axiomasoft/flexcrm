<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Application\Actions;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Audit\Application\Ports\AuditEncryptionIntents;
use FlexCrm\Modules\Audit\Application\Ports\AuditLogRepository;
use FlexCrm\Modules\Audit\Contracts\AuditSubjectEncryption;
use FlexCrm\Modules\Audit\Domain\AuditRedactor;
use FlexCrm\Modules\Audit\Domain\AuditScope;
use InvalidArgumentException;
use RuntimeException;

final readonly class AppendEncryptedAuditRecordAction
{
    public function __construct(
        private AuditRedactor $redactor,
        private AuditLogRepository $log,
        private AuditEncryptionIntents $intents,
        private AuditSubjectEncryption $encryption,
    ) {}

    /** Called with an entitlement decision made by the admitted Enterprise caller. */
    public function handle(ScopeContext $scope, array $input, string $operationId, string $subjectId, array $actor,
        ?string $traceparent, bool $enterpriseOptIn): string
    {
        AuditScope::requireBound($scope);
        if (!$enterpriseOptIn || !AuditRedactor::uuid($subjectId)) {
            throw new InvalidArgumentException('Subject encryption requires Enterprise opt-in and an opaque subject ID.');
        }
        $row = $this->redactor->redact($input, $scope->scopeId, $operationId, $actor, $traceparent);
        $this->intents->prepare($scope, $operationId, $subjectId);
        $encrypted = $this->encryption->encrypt($operationId, $scope->accountId, $subjectId, [
            'before_diff' => $input['before_diff'] ?? null, 'after_diff' => $input['after_diff'] ?? null,
        ]);
        $ciphertext = $encrypted['pii_diff_ciphertext'];
        if (!AuditRedactor::uuid($encrypted['pii_subject_key_id']) || $ciphertext === '' || strlen($ciphertext) > 131072
            || strlen($ciphertext) % 2 !== 0 || !ctype_xdigit($ciphertext) || strtolower($ciphertext) !== $ciphertext) {
            throw new RuntimeException('Subject encryption did not produce an opaque key reference and ciphertext.');
        }
        $row['pii_diff_ciphertext'] = $ciphertext;
        $row['pii_subject_key_id'] = $encrypted['pii_subject_key_id'];

        return $this->log->append($scope, $row);
    }
}
