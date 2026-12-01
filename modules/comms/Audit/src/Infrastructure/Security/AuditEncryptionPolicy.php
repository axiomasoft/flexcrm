<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure\Security;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Runtime\FileSecrets;
use FlexCrm\Modules\Audit\Domain\AuditRedactor;
use InvalidArgumentException;
use RuntimeException;

/** The entitlement authority refreshes the mounted grant for the selected tenant incarnation. */
final readonly class AuditEncryptionPolicy
{
    public function __construct(private FileSecrets $secrets, private AuditSignedGrant $proofs) {}

    public function subject(ScopeContext $scope, array $input, ?int $policyEpoch = null): ?string
    {
        $file = getenv('AUDIT_PII_ENTITLEMENT_FILE');
        $subject = $input['pii_subject_id'] ?? null;
        if ($file === false || $file === '' || $subject === null
            || (($input['before_diff'] ?? null) === null && ($input['after_diff'] ?? null) === null)) {
            return null;
        }
        $grant = $this->proofs->verify(trim($this->secrets->read($file)), 'flexcrm-audit-entitlement+jwt',
            'entitlement-verification.json', 300);
        if (($grant['account_id'] ?? null) !== $scope->accountId || ($grant['incarnation'] ?? null) !== $scope->incarnation
            || !is_int($grant['policy_epoch'] ?? null) || $grant['policy_epoch'] < 1
            || ($policyEpoch !== null && $grant['policy_epoch'] !== $policyEpoch)) {
            throw new RuntimeException('The audit encryption entitlement does not match the admitted tenant and policy.');
        }
        $plan = $grant['base_plan'] ?? null;
        $isEnterprise = is_string($plan)
            && ($plan === 'holding_enterprise' || str_starts_with($plan, 'holding_enterprise@'));
        if (!$isEnterprise || ($grant['subject_encryption_opt_in'] ?? null) !== true) {
            return null;
        }
        if (!AuditRedactor::uuid($subject)) {
            throw new InvalidArgumentException('Subject encryption requires an opaque subject ID.');
        }

        return $subject;
    }
}
