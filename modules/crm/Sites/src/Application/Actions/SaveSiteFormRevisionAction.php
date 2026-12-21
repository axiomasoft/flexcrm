<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sites\Application\Actions;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Sdk\Attributes\Operation;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Saves a form schema revision: creates a new page revision and pins all form versions
 * for that revision atomically.
 */
#[Operation(id: 'sites.forms.save_revision', transactional: false, summary: 'Save form mapping revision and pin it to a new page revision.')]
final readonly class SaveSiteFormRevisionAction
{
    private const int MAX_FIELDS = 30;
    private const array ALLOWED_FIELD_TYPES = ['text', 'email', 'phone', 'textarea', 'select', 'checkbox', 'number'];
    private const array ALLOWED_DUPLICATE_POLICIES = ['create_new', 'merge', 'skip'];
    private const array ALLOWED_CRM_TARGETS = [
        'title',
        'contact_name',
        'contact_email',
        'contact_phone',
        'company_title',
        'company_inn',
        'comment',
        'utm_source',
        'utm_medium',
        'utm_campaign',
    ];

    public function __construct(private ?ConnectionInterface $db = null) {}

    /**
     * @param array{
     *   expectedVersion: int,
     *   blockKey: string,
     *   fields: list<array<string, mixed>>,
     *   fieldMap: array<string, string>,
     *   consentPolicy: array<string, mixed>,
     *   duplicatePolicy: string,
     *   assigneeQueueRef?: ?string,
     *   schemaVersion?: int
     * } $input
     * @return array{
     *   formVersionId: string,
     *   siteId: string,
     *   pageId: string,
     *   revisionNo: int,
     *   version: int,
     *   blockKey: string,
     *   mapping: array<string, mixed>,
     *   consentRevisionId: ?string
     * }
     */
    public function execute(
        string $companyId,
        string $actorId,
        string $siteId,
        string $pageId,
        array $input,
        ?ConnectionInterface $connection = null,
    ): array {
        $expectedVersion = $input['expectedVersion'] ?? null;
        $blockKey = isset($input['blockKey']) && is_string($input['blockKey']) ? trim($input['blockKey']) : '';
        $fields = $input['fields'] ?? null;
        $fieldMap = $input['fieldMap'] ?? null;
        $consentPolicy = $input['consentPolicy'] ?? null;
        $duplicatePolicy = isset($input['duplicatePolicy']) && is_string($input['duplicatePolicy']) ? $input['duplicatePolicy'] : 'create_new';
        $assigneeQueueRef = isset($input['assigneeQueueRef']) && is_string($input['assigneeQueueRef']) && trim($input['assigneeQueueRef']) !== ''
            ? trim($input['assigneeQueueRef'])
            : null;
        $schemaVersion = isset($input['schemaVersion']) && is_int($input['schemaVersion']) ? $input['schemaVersion'] : 1;

        if (!is_int($expectedVersion) || $expectedVersion < 1) {
            throw new DomainProblem(ProblemCategory::Validation, 'sites.validation_failed', 'expectedVersion must be a positive integer.');
        }
        if ($blockKey === '' || strlen($blockKey) > 96 || preg_match('/\A[a-zA-Z0-9._-]+\z/', $blockKey) !== 1) {
            throw new DomainProblem(ProblemCategory::Validation, 'sites.form_block_key_invalid', 'Invalid form blockKey.');
        }
        if (!is_array($fields) || $fields === [] || count($fields) > self::MAX_FIELDS) {
            throw new DomainProblem(ProblemCategory::Validation, 'sites.form_fields_invalid', 'Form must have between 1 and 30 fields.');
        }
        if (!is_array($fieldMap)) {
            throw new DomainProblem(ProblemCategory::Validation, 'sites.form_mapping_invalid', 'fieldMap must be an object.');
        }
        if (!is_array($consentPolicy) || empty($consentPolicy['processingRequired'])) {
            throw new DomainProblem(ProblemCategory::Validation, 'sites.consent_policy_invalid', 'Separate processing consent policy is required.');
        }
        if (!in_array($duplicatePolicy, self::ALLOWED_DUPLICATE_POLICIES, true)) {
            throw new DomainProblem(ProblemCategory::Validation, 'sites.duplicate_policy_invalid', 'Unsupported duplicatePolicy.');
        }

        $normalizedFields = $this->normalizeFields($fields);
        $fieldKeys = array_column($normalizedFields, 'key');
        $normalizedMap = $this->normalizeFieldMap($fieldMap, $fieldKeys);
        $consentRevisionId = isset($consentPolicy['consentRevisionId']) && is_string($consentPolicy['consentRevisionId'])
            && preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $consentPolicy['consentRevisionId']) === 1
            ? strtolower($consentPolicy['consentRevisionId'])
            : null;

        $mapping = [
            'schemaVersion' => $schemaVersion,
            'fields' => $normalizedFields,
            'fieldMap' => $normalizedMap,
            'consentPolicy' => [
                'processingRequired' => true,
                'processingVersion' => (string) ($consentPolicy['processingVersion'] ?? 'v1'),
                'marketingEnabled' => (bool) ($consentPolicy['marketingEnabled'] ?? false),
                'marketingVersion' => isset($consentPolicy['marketingVersion']) ? (string) $consentPolicy['marketingVersion'] : null,
            ],
            'duplicatePolicy' => $duplicatePolicy,
            'assigneeQueueRef' => $assigneeQueueRef,
        ];

        $db = $connection ?? $this->db ?? DB::connection('tenant');

        return $db->transaction(static function () use (
            $db,
            $companyId,
            $actorId,
            $siteId,
            $pageId,
            $expectedVersion,
            $blockKey,
            $mapping,
            $consentRevisionId,
            $schemaVersion
        ): array {
            $page = $db->selectOne(
                'SELECT id, draft_no, version FROM sites.pages'
                .' WHERE company_id = ?::uuid AND site_id = ?::uuid AND id = ?::uuid AND archived_at IS NULL FOR UPDATE',
                [$companyId, $siteId, $pageId],
            );
            if ($page === null) {
                throw new DomainProblem(ProblemCategory::NotFound, 'sites.page_not_found', 'Page not found.');
            }
            if ((int) $page->version !== $expectedVersion) {
                throw new DomainProblem(ProblemCategory::Conflict, 'sites.version_conflict', 'Page version conflict.');
            }

            $currentRev = $db->selectOne(
                'SELECT title, blocks, schema_version FROM sites.page_versions'
                .' WHERE company_id = ?::uuid AND site_id = ?::uuid AND page_id = ?::uuid AND revision_no = ?',
                [$companyId, $siteId, $pageId, (int) $page->draft_no],
            );
            if ($currentRev === null) {
                throw new DomainProblem(ProblemCategory::NotFound, 'sites.revision_not_found', 'Current page revision not found.');
            }

            $nextRevisionNo = ((int) $page->draft_no) + 1;
            $nextVersion = ((int) $page->version) + 1;
            $blocks = is_string($currentRev->blocks)
                ? json_decode($currentRev->blocks, true, 16, JSON_THROW_ON_ERROR)
                : [];
            if (!is_array($blocks)) {
                $blocks = [];
            }

            // 1. Insert new page revision (form versions are pinned via sites.form_versions FK)
            $blocksJson = json_encode($blocks, JSON_THROW_ON_ERROR);
            $digestHex = hash('sha256', (string) $currentRev->title.'|'.$blocksJson);
            $db->insert(
                'INSERT INTO sites.page_versions (company_id, id, site_id, page_id, revision_no, title, blocks, digest, schema_version)'
                .' VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, ?, ?::jsonb, decode(?, \'hex\'), ?)',
                [
                    $companyId,
                    (string) Str::uuid7(),
                    $siteId,
                    $pageId,
                    $nextRevisionNo,
                    (string) $currentRev->title,
                    $blocksJson,
                    $digestHex,
                    $schemaVersion,
                ],
            );

            // 2. Copy other existing form versions from previous revision so the new page revision pins all its forms
            $previousForms = $db->select(
                'SELECT block_key, mapping, consent_revision_id FROM sites.form_versions'
                .' WHERE company_id = ?::uuid AND site_id = ?::uuid AND page_id = ?::uuid AND revision_no = ? AND block_key <> ?',
                [$companyId, $siteId, $pageId, (int) $page->draft_no, $blockKey],
            );
            foreach ($previousForms as $prevForm) {
                $db->insert(
                    'INSERT INTO sites.form_versions (company_id, id, site_id, page_id, revision_no, block_key, mapping, consent_revision_id)'
                    .' VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, ?, ?::jsonb, ?::uuid)',
                    [
                        $companyId,
                        (string) Str::uuid7(),
                        $siteId,
                        $pageId,
                        $nextRevisionNo,
                        (string) $prevForm->block_key,
                        (string) $prevForm->mapping,
                        $prevForm->consent_revision_id !== null ? (string) $prevForm->consent_revision_id : null,
                    ],
                );
            }

            // 3. Insert the new/updated form version
            $formVersionId = (string) Str::uuid7();
            $db->insert(
                'INSERT INTO sites.form_versions (company_id, id, site_id, page_id, revision_no, block_key, mapping, consent_revision_id)'
                .' VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, ?, ?::jsonb, ?::uuid)',
                [
                    $companyId,
                    $formVersionId,
                    $siteId,
                    $pageId,
                    $nextRevisionNo,
                    $blockKey,
                    json_encode($mapping, JSON_THROW_ON_ERROR),
                    $consentRevisionId,
                ],
            );

            // 4. Advance page draft_no and version
            $db->update(
                'UPDATE sites.pages SET draft_no = ?, version = ?, updated_at = pg_catalog.clock_timestamp()'
                .' WHERE company_id = ?::uuid AND site_id = ?::uuid AND id = ?::uuid',
                [$nextRevisionNo, $nextVersion, $companyId, $siteId, $pageId],
            );

            return [
                'formVersionId' => $formVersionId,
                'siteId' => $siteId,
                'pageId' => $pageId,
                'revisionNo' => $nextRevisionNo,
                'version' => $nextVersion,
                'blockKey' => $blockKey,
                'mapping' => $mapping,
                'consentRevisionId' => $consentRevisionId,
            ];
        });
    }

    /**
     * @param list<mixed> $fields
     * @return list<array<string, mixed>>
     */
    private function normalizeFields(array $fields): array
    {
        $seen = [];
        $result = [];
        foreach ($fields as $index => $field) {
            if (!is_array($field)) {
                throw new DomainProblem(ProblemCategory::Validation, 'sites.form_fields_invalid', 'Each form field must be an object.');
            }
            $key = isset($field['key']) && is_string($field['key']) ? trim($field['key']) : '';
            $type = isset($field['type']) && is_string($field['type']) ? $field['type'] : 'text';
            if ($key === '' || preg_match('/\A[a-zA-Z0-9_]{1,64}\z/', $key) !== 1) {
                throw new DomainProblem(ProblemCategory::Validation, 'sites.form_fields_invalid', 'Invalid form field key.');
            }
            if (isset($seen[$key])) {
                throw new DomainProblem(ProblemCategory::Validation, 'sites.form_fields_invalid', "Duplicate form field key: {$key}.");
            }
            if (!in_array($type, self::ALLOWED_FIELD_TYPES, true)) {
                throw new DomainProblem(ProblemCategory::Validation, 'sites.form_fields_invalid', "Unsupported form field type: {$type}.");
            }
            $seen[$key] = true;

            $visibleWhen = null;
            if (isset($field['visibleWhen']) && is_array($field['visibleWhen'])) {
                $depField = isset($field['visibleWhen']['field']) && is_string($field['visibleWhen']['field']) ? trim($field['visibleWhen']['field']) : '';
                if ($depField !== '') {
                    $visibleWhen = [
                        'field' => $depField,
                        'equals' => $field['visibleWhen']['equals'] ?? true,
                    ];
                }
            }

            $result[] = [
                'key' => $key,
                'label' => isset($field['label']) && is_string($field['label']) ? trim($field['label']) : $key,
                'type' => $type,
                'required' => (bool) ($field['required'] ?? false),
                'order' => isset($field['order']) && is_int($field['order']) ? $field['order'] : $index,
                'visibleWhen' => $visibleWhen,
            ];
        }

        usort($result, static fn (array $a, array $b): int => $a['order'] <=> $b['order']);

        return $result;
    }

    /**
     * @param array<mixed, mixed> $fieldMap
     * @param list<string> $fieldKeys
     * @return array<string, string>
     */
    private function normalizeFieldMap(array $fieldMap, array $fieldKeys): array
    {
        $allowedKeys = array_flip($fieldKeys);
        $clean = [];
        foreach ($fieldMap as $formKey => $crmTarget) {
            if (!is_string($formKey) || !is_string($crmTarget) || !isset($allowedKeys[$formKey])) {
                throw new DomainProblem(ProblemCategory::Validation, 'sites.form_mapping_invalid', 'fieldMap references unknown form field.');
            }
            if (!in_array($crmTarget, self::ALLOWED_CRM_TARGETS, true)) {
                throw new DomainProblem(ProblemCategory::Validation, 'sites.form_mapping_invalid', "Disallowed CRM target field: {$crmTarget}.");
            }
            $clean[$formKey] = $crmTarget;
        }

        return $clean;
    }
}
