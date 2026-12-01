<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Contracts;

interface AuditSubjectEncryption
{
    /** @return array{pii_diff_ciphertext: string, pii_subject_key_id: string} Ciphertext encoded as lowercase hex. */
    public function encrypt(string $operationId, string $accountId, string $subjectId, array $diff, ?int $deadlineNs = null): array;
}
