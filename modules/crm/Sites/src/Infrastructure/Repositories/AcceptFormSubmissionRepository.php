<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sites\Infrastructure\Repositories;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Sites\Application\Dtos\AcceptFormSubmissionInput;
use FlexCrm\Modules\Sites\Presentation\Http\VerifiedPublicSiteHost;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Persists public form submissions, enforces replay-before-release-check semantics,
 * projects only allowlisted fields, and issues opaque visitor receipts without leaking CRM IDs.
 */
final readonly class AcceptFormSubmissionRepository
{
    private const string RECEIPT_HMAC_ALGO = 'sha256';
    private const array EMPLOYEE_ONLY_KEYS = [
        'company_id',
        'companyId',
        'owner_user_id',
        'ownerUserId',
        'internal_notes',
        'internalNotes',
        'stage_id',
        'stageId',
        'pipeline_id',
        'pipelineId',
        'request_id',
        'requestId',
    ];

    public function __construct(
        private ?ConnectionInterface $db = null,
        private string $receiptSecret = 'flexcrm-sites-receipt-hmac-v1',
    ) {}

    /**
     * @return array{
     *   receipt: string,
     *   status: string,
     *   statusUrl: string,
     *   replayed: bool,
     *   intent: ?array{
     *     operationType: string,
     *     companyId: string,
     *     siteId: string,
     *     submissionId: string,
     *     operationId: string,
     *     salesRequestId: string,
     *     sourceRef: string,
     *     title: string,
     *     projectedFields: array<string, string>,
     *     consent: array<string, mixed>,
     *     duplicatePolicy: string,
     *     assigneeQueueRef: ?string
     *   }
     * }
     */
    public function accept(
        VerifiedPublicSiteHost $verifiedHost,
        AcceptFormSubmissionInput $input,
        ?ConnectionInterface $connection = null,
    ): array {
        $db = $connection ?? $this->db ?? DB::connection('tenant');
        $companyId = $verifiedHost->companyId;
        $siteId = $verifiedHost->siteId;
        $operationId = $input->deriveOperationId($verifiedHost->hostname, $siteId);
        $digestBin = $input->payloadDigestBinary();
        $digestHex = bin2hex($digestBin);

        return $db->transaction(function () use ($db, $verifiedHost, $input, $companyId, $siteId, $operationId, $digestHex): array {
            // 1. Replay check FIRST — before checking whether the release is still active (survives release switch & rollback)
            $existing = $db->selectOne(
                'SELECT id, state, encode(payload_digest, \'hex\') AS digest_hex'
                .' FROM sites.submissions'
                .' WHERE company_id = ?::uuid AND form_version_id = ?::uuid AND operation_id = ?::uuid'
                .' FOR UPDATE',
                [$companyId, $input->formVersionId, $operationId],
            );

            if ($existing !== null) {
                if (strtolower((string) $existing->digest_hex) !== $digestHex) {
                    throw new DomainProblem(
                        ProblemCategory::Conflict,
                        'sites.submission_payload_conflict',
                        'Client submission key was reused with different form payload.',
                    );
                }

                $receipt = $this->issueOpaqueReceipt($companyId, $siteId, (string) $existing->id, $input->sessionToken);

                return [
                    'receipt' => $receipt,
                    'status' => $this->mapPublicStatus((string) $existing->state),
                    'statusUrl' => sprintf('/api/v1/public/forms/%s/receipts/%s', rawurlencode($input->slug), rawurlencode($receipt)),
                    'replayed' => true,
                    'intent' => null,
                ];
            }

            // 2. Reject any attempt to inject employee-only / tenant-spoofing fields
            foreach (self::EMPLOYEE_ONLY_KEYS as $forbiddenKey) {
                if (array_key_exists($forbiddenKey, $input->fields)) {
                    throw new DomainProblem(
                        ProblemCategory::Validation,
                        'sites.forbidden_field',
                        'Employee-only or protected field is not allowed in public form submissions.',
                    );
                }
            }

            // 3. New submission MUST match the currently active release
            $site = $db->selectOne(
                'SELECT active_release_id FROM sites.sites WHERE company_id = ?::uuid AND id = ?::uuid',
                [$companyId, $siteId],
            );
            if ($site === null || $site->active_release_id === null) {
                throw new DomainProblem(ProblemCategory::NotFound, 'sites.site_not_published', 'Site has no active release.');
            }
            if (strtolower((string) $site->active_release_id) !== strtolower($input->releaseId)) {
                throw new DomainProblem(
                    ProblemCategory::Conflict,
                    'sites.release_outdated',
                    'Form release is outdated; reload the page to submit.',
                );
            }

            // 4. Resolve form version pinned to the exact active release page (path + block_key)
            $normalizedPath = $this->normalizePath($input->pagePath);
            $formRow = $db->selectOne(
                'SELECT fv.id AS form_version_id, fv.mapping, fv.block_key, fv.page_id, fv.revision_no, rp.id AS release_page_id'
                .' FROM sites.form_versions fv'
                .' JOIN sites.release_pages rp'
                .'   ON rp.company_id = fv.company_id AND rp.site_id = fv.site_id'
                .'  AND rp.page_id = fv.page_id AND rp.revision_no = fv.revision_no'
                .' WHERE fv.company_id = ?::uuid AND fv.site_id = ?::uuid'
                .'   AND rp.release_id = ?::uuid AND rp.path = ?'
                .'   AND fv.id = ?::uuid AND fv.block_key = ?',
                [$companyId, $siteId, $input->releaseId, $normalizedPath, $input->formVersionId, $input->slug],
            );

            if ($formRow === null) {
                throw new DomainProblem(
                    ProblemCategory::Conflict,
                    'sites.form_version_mismatch',
                    'Form version is not pinned to the active release for this route and block.',
                );
            }

            $mapping = is_string($formRow->mapping)
                ? json_decode($formRow->mapping, true, 16, JSON_THROW_ON_ERROR)
                : [];
            if (!is_array($mapping)) {
                throw new DomainProblem(ProblemCategory::Validation, 'sites.form_mapping_invalid', 'Corrupted form mapping.');
            }

            // 5. Validate consent & project allowlisted visible fields
            $validatedConsent = $this->validateConsent($mapping['consentPolicy'] ?? [], $input->consent);
            $projectedFields = $this->projectFields($mapping, $input->fields);

            // 6. Persist submission + pre-allocate permanent Sales request UUID in one commit
            $submissionId = (string) Str::uuid7();
            $salesRequestId = (string) Str::uuid7();

            $db->insert(
                'INSERT INTO sites.submissions'
                .' (company_id, id, site_id, release_id, release_page_id, page_id, revision_no, form_version_id, operation_id, payload_ref, payload_digest, request_id, state)'
                .' VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, ?::uuid, ?::uuid, ?::uuid, decode(?, \'hex\'), NULL, \'accepted\')',
                [
                    $companyId,
                    $submissionId,
                    $siteId,
                    $input->releaseId,
                    (string) $formRow->release_page_id,
                    (string) $formRow->page_id,
                    (int) $formRow->revision_no,
                    (string) $formRow->form_version_id,
                    $operationId,
                    $salesRequestId,
                    $digestHex,
                ],
            );

            $receipt = $this->issueOpaqueReceipt($companyId, $siteId, $submissionId, $input->sessionToken);
            $title = $projectedFields['title']
                ?? $projectedFields['contact_name']
                ?? sprintf('Site form submission (%s)', $input->slug);

            return [
                'receipt' => $receipt,
                'status' => 'accepted',
                'statusUrl' => sprintf('/api/v1/public/forms/%s/receipts/%s', rawurlencode($input->slug), rawurlencode($receipt)),
                'replayed' => false,
                'intent' => [
                    'operationType' => 'sites.form.intake',
                    'companyId' => $companyId,
                    'siteId' => $siteId,
                    'submissionId' => $submissionId,
                    'operationId' => $operationId,
                    'salesRequestId' => $salesRequestId,
                    'sourceRef' => sprintf('sites:%s:%s', $siteId, $submissionId),
                    'title' => $title,
                    'projectedFields' => $projectedFields,
                    'consent' => $validatedConsent,
                    'duplicatePolicy' => (string) ($mapping['duplicatePolicy'] ?? 'create_new'),
                    'assigneeQueueRef' => isset($mapping['assigneeQueueRef']) && is_string($mapping['assigneeQueueRef'])
                        ? $mapping['assigneeQueueRef']
                        : null,
                ],
            ];
        });
    }

    /**
     * @return array{receipt: string, status: string}
     */
    public function readReceipt(
        VerifiedPublicSiteHost $verifiedHost,
        string $receipt,
        string $sessionToken,
        ?ConnectionInterface $connection = null,
    ): array {
        $submissionId = $this->verifyOpaqueReceipt($verifiedHost->companyId, $verifiedHost->siteId, $receipt, $sessionToken);
        if ($submissionId === null) {
            throw new DomainProblem(ProblemCategory::NotFound, 'sites.receipt_not_found', 'Form receipt not found.');
        }

        $db = $connection ?? $this->db ?? DB::connection('tenant');
        $row = $db->selectOne(
            'SELECT state FROM sites.submissions WHERE company_id = ?::uuid AND site_id = ?::uuid AND id = ?::uuid',
            [$verifiedHost->companyId, $verifiedHost->siteId, $submissionId],
        );

        if ($row === null) {
            throw new DomainProblem(ProblemCategory::NotFound, 'sites.receipt_not_found', 'Form receipt not found.');
        }

        return [
            'receipt' => $receipt,
            'status' => $this->mapPublicStatus((string) $row->state),
        ];
    }

    public function markLinked(
        string $companyId,
        string $submissionId,
        string $salesRequestId,
        ?ConnectionInterface $connection = null,
    ): void {
        $db = $connection ?? $this->db ?? DB::connection('tenant');
        $db->update(
            'UPDATE sites.submissions'
            .' SET state = \'linked\', request_id = ?::uuid, version = version + 1, updated_at = pg_catalog.clock_timestamp()'
            .' WHERE company_id = ?::uuid AND id = ?::uuid AND state IN (\'accepted\', \'uncertain\')',
            [$salesRequestId, $companyId, $submissionId],
        );
    }

    public function markUncertain(
        string $companyId,
        string $submissionId,
        ?ConnectionInterface $connection = null,
    ): void {
        $db = $connection ?? $this->db ?? DB::connection('tenant');
        $db->update(
            'UPDATE sites.submissions'
            .' SET state = \'uncertain\', version = version + 1, updated_at = pg_catalog.clock_timestamp()'
            .' WHERE company_id = ?::uuid AND id = ?::uuid AND state = \'accepted\'',
            [$companyId, $submissionId],
        );
    }

    public function issueOpaqueReceipt(string $companyId, string $siteId, string $submissionId, string $sessionToken): string
    {
        $mac = hash_hmac(
            self::RECEIPT_HMAC_ALGO,
            strtolower($companyId).'|'.strtolower($siteId).'|'.strtolower($submissionId).'|'.$sessionToken,
            $this->receiptSecret,
        );

        return rtrim(strtr(base64_encode($submissionId.'.'.substr($mac, 0, 32)), '+/', '-_'), '=');
    }

    private function verifyOpaqueReceipt(string $companyId, string $siteId, string $receipt, string $sessionToken): ?string
    {
        $padded = strtr($receipt, '-_', '+/');
        $decoded = base64_decode($padded, true);
        if (!is_string($decoded) || !str_contains($decoded, '.')) {
            return null;
        }
        [$submissionId, $providedMac] = explode('.', $decoded, 2);
        if (preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $submissionId) !== 1) {
            return null;
        }
        $expected = substr(hash_hmac(
            self::RECEIPT_HMAC_ALGO,
            strtolower($companyId).'|'.strtolower($siteId).'|'.strtolower($submissionId).'|'.$sessionToken,
            $this->receiptSecret,
        ), 0, 32);

        return hash_equals($expected, $providedMac) ? strtolower($submissionId) : null;
    }

    /**
     * @param array<string, mixed> $policy
     * @param array<string, mixed> $consent
     * @return array<string, mixed>
     */
    private function validateConsent(array $policy, array $consent): array
    {
        if (empty($consent['processingAccepted'])) {
            throw new DomainProblem(
                ProblemCategory::Validation,
                'sites.consent_required',
                'Processing consent is required to submit this form.',
            );
        }

        return [
            'processingAccepted' => true,
            'processingVersion' => (string) ($consent['processingVersion'] ?? $policy['processingVersion'] ?? 'v1'),
            'marketingAccepted' => (bool) ($consent['marketingAccepted'] ?? false),
            'marketingVersion' => isset($consent['marketingVersion'])
                ? (string) $consent['marketingVersion']
                : (isset($policy['marketingVersion']) ? (string) $policy['marketingVersion'] : null),
        ];
    }

    /**
     * @param array<string, mixed> $mapping
     * @param array<string, mixed> $submitted
     * @return array<string, string>
     */
    private function projectFields(array $mapping, array $submitted): array
    {
        $fields = is_array($mapping['fields'] ?? null) ? $mapping['fields'] : [];
        $fieldMap = is_array($mapping['fieldMap'] ?? null) ? $mapping['fieldMap'] : [];
        $projected = [];

        foreach ($fields as $fieldDef) {
            if (!is_array($fieldDef) || !isset($fieldDef['key']) || !is_string($fieldDef['key'])) {
                continue;
            }
            $key = $fieldDef['key'];

            // Conditional visibility check: hidden fields are neither required nor projected
            if (isset($fieldDef['visibleWhen']) && is_array($fieldDef['visibleWhen'])) {
                $depKey = $fieldDef['visibleWhen']['field'] ?? null;
                $expectedVal = $fieldDef['visibleWhen']['equals'] ?? null;
                if (is_string($depKey) && ($submitted[$depKey] ?? null) !== $expectedVal) {
                    continue;
                }
            }

            $value = $submitted[$key] ?? null;
            $isEmpty = $value === null || (is_string($value) && trim($value) === '');
            if (!empty($fieldDef['required']) && $isEmpty) {
                throw new DomainProblem(
                    ProblemCategory::Validation,
                    'sites.required_field_missing',
                    "Required form field '{$key}' is missing.",
                );
            }

            if (!$isEmpty && isset($fieldMap[$key]) && is_string($fieldMap[$key]) && is_scalar($value)) {
                $projected[$fieldMap[$key]] = trim((string) $value);
            }
        }

        return $projected;
    }

    private function mapPublicStatus(string $dbState): string
    {
        return match ($dbState) {
            'linked' => 'processed',
            'uncertain' => 'uncertain',
            'rejected' => 'uncertain',
            default => 'accepted',
        };
    }

    private function normalizePath(string $path): string
    {
        $trimmed = trim($path);
        if ($trimmed === '' || $trimmed === '/') {
            return '/';
        }

        return '/'.ltrim(rtrim($trimmed, '/'), '/');
    }
}
