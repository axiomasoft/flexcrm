<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Application\Actions;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Audit\Application\Ports\AuditEncryptionIntents;
use FlexCrm\Modules\Audit\Contracts\AuditSubjectEncryption;
use FlexCrm\Modules\Audit\Domain\AuditRedactor;
use InvalidArgumentException;
use RuntimeException;

final readonly class AppendEncryptedAuditRecordAction
{
    public function __construct(
        private AppendAuditRecordAction $append,
        private AuditEncryptionIntents $intents,
        private AuditSubjectEncryption $encryption,
    ) {}

    /** Prepare ciphertext outside the transaction using a subject admitted by the entitlement verifier. */
    public function prepare(ScopeContext $scope, array $input, string $operationId, string $subjectId, array $actor,
        ?string $traceparent, string $inputHash, ?int $deadlineNs = null): array
    {
        if (!AuditRedactor::uuid($subjectId)) {
            throw new InvalidArgumentException('Subject encryption requires an opaque subject ID.');
        }
        $row = $this->append->prepare($scope, $input, $operationId, $actor, $traceparent);
        $this->intents->prepare($scope, $operationId, $subjectId, $inputHash);
        $encrypted = $this->encryption->encrypt($operationId, $scope->accountId, $subjectId, [
            'before_diff' => $input['before_diff'] ?? null, 'after_diff' => $input['after_diff'] ?? null,
        ], $deadlineNs);
        $ciphertext = $encrypted['pii_diff_ciphertext'];
        if (!AuditRedactor::uuid($encrypted['pii_subject_key_id']) || $ciphertext === '' || strlen($ciphertext) > 131072
            || strlen($ciphertext) % 2 !== 0 || !ctype_xdigit($ciphertext) || strtolower($ciphertext) !== $ciphertext) {
            throw new RuntimeException('Subject encryption did not produce an opaque key reference and ciphertext.');
        }
        $row['pii_diff_ciphertext'] = $ciphertext;
        $row['pii_subject_key_id'] = $encrypted['pii_subject_key_id'];

        return $row;
    }
}
