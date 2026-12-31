<?php

declare(strict_types=1);

namespace FlexCrm\Box\ControlPlane;

/**
 * Immutable projection of the singleton `public.tenant_binding` row
 * created by `apps/crm/database/migrations/2026_01_01_000001_create_tenant_meta_journal_and_binding.php`.
 */
final readonly class TenantBindingRecord
{
    public function __construct(
        public int $bindingId,
        public string $planeKind,
        public ?string $accountId,
        public int $incarnation,
        public int $recoveryGeneration,
        public string $resourceRef,
        public int $templateVersion,
        public string $schemaDigest,
        public ?string $schemaDigestSignature,
        public ?string $signingKid,
        public bool $legalHoldActive = false,
    ) {}

    /**
     * @param  array<string, mixed>  $row
     */
    public static function fromRow(array $row): self
    {
        $rawLegalHold = $row['legal_hold_active'] ?? false;
        $legalHold = $rawLegalHold === true || $rawLegalHold === 't' || $rawLegalHold === 1 || $rawLegalHold === '1';

        $accountId = $row['account_id'] ?? null;
        $signature = $row['schema_digest_signature'] ?? null;
        $signingKid = $row['signing_kid'] ?? null;

        return new self(
            bindingId: is_numeric($row['binding_id'] ?? null) ? (int) $row['binding_id'] : 0,
            planeKind: is_string($row['plane_kind'] ?? null) ? $row['plane_kind'] : '',
            accountId: is_string($accountId) && $accountId !== '' ? $accountId : null,
            incarnation: is_numeric($row['incarnation'] ?? null) ? (int) $row['incarnation'] : 0,
            recoveryGeneration: is_numeric($row['recovery_generation'] ?? null) ? (int) $row['recovery_generation'] : -1,
            resourceRef: is_string($row['resource_ref'] ?? null) ? $row['resource_ref'] : '',
            templateVersion: is_numeric($row['template_version'] ?? null) ? (int) $row['template_version'] : 0,
            schemaDigest: is_string($row['schema_digest'] ?? null) ? $row['schema_digest'] : '',
            schemaDigestSignature: is_string($signature) && $signature !== '' ? $signature : null,
            signingKid: is_string($signingKid) && $signingKid !== '' ? $signingKid : null,
            legalHoldActive: $legalHold,
        );
    }

    /**
     * @return array<string, int|string|bool|null>
     */
    public function toSigningArray(): array
    {
        return [
            'account_id' => $this->accountId,
            'binding_id' => $this->bindingId,
            'incarnation' => $this->incarnation,
            'legal_hold_active' => $this->legalHoldActive,
            'plane_kind' => $this->planeKind,
            'recovery_generation' => $this->recoveryGeneration,
            'resource_ref' => $this->resourceRef,
            'schema_digest' => $this->schemaDigest,
            'signing_kid' => $this->signingKid,
            'template_version' => $this->templateVersion,
        ];
    }
}
