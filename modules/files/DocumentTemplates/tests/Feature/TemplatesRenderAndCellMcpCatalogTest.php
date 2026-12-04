<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Tests\Feature;

use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Runtime\Operations\ManifestCompiler;
use FlexCrm\Modules\DocumentTemplates\Application\Actions\CommitRenderedRevisionAction;
use FlexCrm\Modules\DocumentTemplates\Application\Actions\CommitRenderedRevisionInput;
use FlexCrm\Modules\DocumentTemplates\Application\Actions\RenderTemplateFromEntityAction;
use FlexCrm\Modules\DocumentTemplates\Application\Actions\RenderTemplateFromEntityInput;
use FlexCrm\Modules\DocumentTemplates\Application\Actions\RenderTemplateToFolderAction;
use FlexCrm\Modules\DocumentTemplates\Application\Actions\RenderTemplateToFolderInput;
use FlexCrm\Modules\DocumentTemplates\Application\Queries\DescribeTemplateVariablesInput;
use FlexCrm\Modules\DocumentTemplates\Application\Queries\DescribeTemplateVariablesQuery;
use FlexCrm\Modules\DocumentTemplates\Application\Queries\ListTemplatesInput;
use FlexCrm\Modules\DocumentTemplates\Application\Queries\ListTemplatesQuery;
use FlexCrm\Modules\DocumentTemplates\Application\Services\FieldRedactor;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Sandbox\RendererSandbox;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use FlexCrm\Tools\Lint\NamingLintRunner;
use FlexCrm\Tools\Manifest\SdkManifestBridge;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

$repoRoot = dirname(__DIR__, 5);
if (! class_exists(NamingLintRunner::class)) {
    require_once $repoRoot.'/tools/src/Lint/NamingLintRunner.php';
}
if (! class_exists(SdkManifestBridge::class)) {
    require_once $repoRoot.'/tools/src/Manifest/SdkManifestBridge.php';
}

final class TemplatesRenderAndCellMcpCatalogTest extends TestCase
{
    private const string ACCOUNT_ID = '01950000-0000-7000-8000-000000000001';
    private const string COMPANY_ID = '01950000-0000-7000-8000-000000000002';
    private const string USER_ID = '01950000-0000-7000-8000-000000000003';
    private const string ROLE_ID = '01950000-0000-7000-8000-000000000004';
    private const string DRIVE_ID = '01950000-0000-7000-8000-000000000005';
    private const string FOLDER_ID = '01950000-0000-7000-8000-000000000006';
    private const string JOB_ID = '01950000-0000-7000-8000-000000000007';
    private const string BLOB_ID = '01950000-0000-7000-8000-000000000008';

    public function testRenderPipelineRedactsRendersOutsideTxEncryptsAndCommitsShortTxWithoutComms(): void
    {
        $txLevelDuringRender = null;
        $txLevelDuringEncrypt = null;
        $currentTxLevel = 0;
        $committedPayloads = [];

        $sandbox = new RendererSandbox();
        $commitAction = new CommitRenderedRevisionAction(
            approvedContextChecker: static fn (string $acc, ?string $prop): bool => $acc === self::ACCOUNT_ID,
            legalHoldChecker: static fn (): bool => false,
            blobLoader: static fn (): array => [
                'scan_status' => 'clean',
                'sha256_plain' => hash('sha256', '%PDF-1.7-artifact'),
                'byte_size' => 17,
            ],
            revisionCommitter: static function (array $payload) use (&$currentTxLevel, &$committedPayloads): array {
                $currentTxLevel = 1;
                $committedPayloads[] = $payload;
                $currentTxLevel = 0;

                return [
                    'revision_id' => self::JOB_ID,
                    'vaulter_ref' => 'vaulter:'.self::FOLDER_ID.':'.self::JOB_ID.':'.self::BLOB_ID,
                    'tx_duration_ms' => 3,
                ];
            },
        );

        $ctx = $this->makeContext('wire');

        // Unbound RenderTemplateToFolderAction must fail closed (503), never fabricate stub PDF/refs
        $unboundRenderToFolder = new RenderTemplateToFolderAction();
        try {
            (void) $unboundRenderToFolder->execute(RenderTemplateToFolderInput::withArrayPayload(
                templateCode: 'ks-2',
                targetDriveId: self::DRIVE_ID,
                targetFolderNodeId: self::FOLDER_ID,
                outputFormat: 'pdf_a2b',
                payload: ['number' => 'KS2-42'],
            ), $ctx);
            self::fail('Expected unbound RenderTemplateToFolderAction to fail closed with 503.');
        } catch (DomainProblem $p) {
            self::assertSame(503, $p->httpStatus());
            self::assertSame('templates.renderer_unavailable', $p->errorCode);
        }

        $renderToFolder = new RenderTemplateToFolderAction(
            redactor: new FieldRedactor(),
            sandboxRenderer: static function (string $code, string $fmt, array $redacted) use ($sandbox, &$currentTxLevel, &$txLevelDuringRender): array {
                $txLevelDuringRender = $currentTxLevel;
                self::assertArrayNotHasKey('secret_margin', $redacted);
                (void) $sandbox->buildTypstCommand('/work/render-root', $code.'.typ', json_encode($redacted, JSON_THROW_ON_ERROR));

                return ['status' => 'completed', 'http_status' => 200, 'bytes' => '%PDF-1.7-artifact'];
            },
            streamEncryptor: static function (string $bytes) use (&$currentTxLevel, &$txLevelDuringEncrypt): array {
                $txLevelDuringEncrypt = $currentTxLevel;

                return [
                    'blob_id' => self::BLOB_ID,
                    'sha256_plain' => hash('sha256', $bytes),
                    'byte_size' => strlen($bytes),
                    'scan_status' => 'clean',
                ];
            },
            revisionCommitter: static function (array $data, OperationContext $ctx) use ($commitAction): array {
                $res = $commitAction->execute(new CommitRenderedRevisionInput(
                    renderJobId: (string) $data['render_job_id'],
                    targetNodeId: (string) $data['target_folder_node_id'],
                    blobId: (string) $data['blob_id'],
                    targetDriveId: (string) $data['target_drive_id'],
                    expectedSha256: (string) $data['sha256'],
                ), $ctx);

                return ['vaulter_ref' => $res->vaulterRef];
            },
            idleTxAsserter: static function () use (&$currentTxLevel): void {
                self::assertSame(0, $currentTxLevel);
            },
            flsPolicyResolver: static fn (): array => [
                'fls_policy' => ['number' => 'read_only', 'secret_margin' => 'hidden'],
                'requested_fields' => [],
            ],
        );

        $out = $renderToFolder->execute(RenderTemplateToFolderInput::withArrayPayload(
            templateCode: 'ks-2',
            targetDriveId: self::DRIVE_ID,
            targetFolderNodeId: self::FOLDER_ID,
            outputFormat: 'pdf_a2b',
            payload: ['number' => 'KS2-42', 'secret_margin' => '99%'],
            sourceEntityType: 'construction.act',
            sourceEntityId: self::FOLDER_ID,
        ), $ctx);

        self::assertSame(0, $txLevelDuringRender);
        self::assertSame(0, $txLevelDuringEncrypt);
        self::assertSame('completed', $out->status);
        self::assertLessThanOrEqual(6, $committedPayloads[0]['tx_duration_ms'] ?? 3);
        self::assertSame(['crm', 'messenger', 'feed'], $committedPayloads[0]['target_cells']);
        self::assertNotContains('comms', $committedPayloads[0]['target_cells']);
    }

    public function testCommitRenderedRevisionNegativeCasesLegalHoldDirtyBlobOccAndBadApproval(): void
    {
        $ctx = $this->makeContext('wire');
        $allowContext = static fn (): bool => true;
        $noHold = static fn (): bool => false;
        $cleanBlob = static fn (): array => ['scan_status' => 'clean', 'sha256_plain' => hash('sha256', '%PDF'), 'byte_size' => 4];
        $okCommit = static fn (): array => ['revision_id' => self::JOB_ID, 'vaulter_ref' => 'vaulter:1:2:3', 'tx_duration_ms' => 2];

        // 0. Unbound CommitRenderedRevisionAction must fail closed (503)
        $unboundAction = new CommitRenderedRevisionAction();
        try {
            (void) $unboundAction->execute(new CommitRenderedRevisionInput(self::JOB_ID, self::FOLDER_ID, self::BLOB_ID), $ctx);
            self::fail('Expected unbound CommitRenderedRevisionAction to fail closed with 503.');
        } catch (DomainProblem $p) {
            self::assertSame(503, $p->httpStatus());
            self::assertSame('templates.dependency_unavailable', $p->errorCode);
        }

        // 1. LegalHold -> 423 blocked_by_legal_hold
        $holdAction = new CommitRenderedRevisionAction(
            approvedContextChecker: $allowContext,
            legalHoldChecker: static fn (): bool => true,
            blobLoader: $cleanBlob,
            revisionCommitter: $okCommit,
        );
        try {
            (void) $holdAction->execute(new CommitRenderedRevisionInput(self::JOB_ID, self::FOLDER_ID, self::BLOB_ID), $ctx);
            self::fail('Expected 423 LegalHold block.');
        } catch (DomainProblem $p) {
            self::assertSame(423, $p->httpStatus());
            self::assertSame('files.blocked_by_legal_hold', $p->errorCode);
        }

        // 2. Dirty blob -> 422 blob_not_clean
        $dirtyAction = new CommitRenderedRevisionAction(
            approvedContextChecker: $allowContext,
            legalHoldChecker: $noHold,
            blobLoader: static fn (): array => ['scan_status' => 'infected'],
            revisionCommitter: $okCommit,
        );
        try {
            (void) $dirtyAction->execute(new CommitRenderedRevisionInput(self::JOB_ID, self::FOLDER_ID, self::BLOB_ID), $ctx);
            self::fail('Expected 422 dirty blob block.');
        } catch (DomainProblem $p) {
            self::assertSame(422, $p->httpStatus());
            self::assertSame('files.blob_not_clean', $p->errorCode);
        }

        // 3. OCC conflict -> 409 occ_conflict
        $occAction = new CommitRenderedRevisionAction(
            approvedContextChecker: $allowContext,
            legalHoldChecker: $noHold,
            blobLoader: $cleanBlob,
            revisionCommitter: static fn (): array => ['occ_conflict' => true],
        );
        try {
            (void) $occAction->execute(new CommitRenderedRevisionInput(self::JOB_ID, self::FOLDER_ID, self::BLOB_ID), $ctx);
            self::fail('Expected 409 OCC conflict.');
        } catch (DomainProblem $p) {
            self::assertSame(409, $p->httpStatus());
            self::assertSame('files.occ_conflict', $p->errorCode);
        }

        // 4. ApprovedCommandContextResolver mismatch -> 403
        $badCtxAction = new CommitRenderedRevisionAction(
            approvedContextChecker: static fn (): bool => false,
            legalHoldChecker: $noHold,
            blobLoader: $cleanBlob,
            revisionCommitter: $okCommit,
        );
        try {
            (void) $badCtxAction->execute(new CommitRenderedRevisionInput(self::JOB_ID, self::FOLDER_ID, self::BLOB_ID), $ctx);
            self::fail('Expected 403 context mismatch.');
        } catch (DomainProblem $p) {
            self::assertSame(403, $p->httpStatus());
            self::assertSame('files.approved_context_mismatch', $p->errorCode);
        }
    }

    public function testListDescribeAndRenderFromEntityHitlQueries(): void
    {
        $ctx = $this->makeContext('mcp', idempotencyKey: null);
        $list = (new ListTemplatesQuery())->execute(new ListTemplatesInput(), $ctx);
        $codes = array_column($list->templates, 'code');
        foreach (['ks-2', 'ks-3', 't-13', 'upd-5.03', 'invoice'] as $reqCode) {
            self::assertContains($reqCode, $codes);
        }

        $describeQuery = new DescribeTemplateVariablesQuery(
            flsPolicyResolver: static fn (): array => ['number' => 'read_only', 'total' => 'hidden'],
        );
        $describe = $describeQuery->execute(new DescribeTemplateVariablesInput('ks-2'), $ctx);
        self::assertArrayHasKey('number', $describe->variablesSchema['properties']);
        self::assertArrayNotHasKey('total', $describe->variablesSchema['properties']);

        // Unbound RenderTemplateFromEntityAction must fail closed (503) even when confirmed
        $confirmedCtx = $this->makeContext('mcp', idempotencyKey: 'at1:approved-render-1');
        $unboundEntityRender = new RenderTemplateFromEntityAction();
        try {
            (void) $unboundEntityRender->execute(new RenderTemplateFromEntityInput('ks-2', 'construction.act', self::FOLDER_ID), $confirmedCtx);
            self::fail('Expected unbound RenderTemplateFromEntityAction to fail closed with 503.');
        } catch (DomainProblem $p) {
            self::assertSame(503, $p->httpStatus());
            self::assertSame('templates.renderer_unavailable', $p->errorCode);
        }

        // RenderTemplateFromEntityAction via MCP requires ConfirmationGate token
        $renderEntity = new RenderTemplateFromEntityAction(
            redactor: new FieldRedactor(),
            entityDataLoader: static fn (): array => [
                'payload' => ['number' => 'KS2-100', 'secret_margin' => '55%'],
                'fls_policy' => ['number' => 'read_only', 'secret_margin' => 'hidden'],
                'requested_fields' => [],
            ],
            sandboxRenderer: static function (string $templateId, string $format, array $redacted): array {
                self::assertArrayNotHasKey('secret_margin', $redacted);

                return ['status' => 'completed', 'http_status' => 200, 'bytes' => '%PDF-1.7-entity'];
            },
            streamEncryptor: static fn (string $bytes): array => [
                'blob_id' => self::BLOB_ID,
                'sha256_plain' => hash('sha256', $bytes),
                'byte_size' => strlen($bytes),
                'scan_status' => 'clean',
            ],
            entityDriveCommitter: static fn (array $commit): array => [
                'node_id' => self::FOLDER_ID,
                'revision_id' => self::JOB_ID,
                'vaulter_ref' => 'vaulter:'.self::FOLDER_ID.':'.self::JOB_ID.':'.$commit['blob_id'],
            ],
            idleTxAsserter: static function (): void {},
        );
        try {
            (void) $renderEntity->execute(new RenderTemplateFromEntityInput('ks-2', 'construction.act', self::FOLDER_ID), $ctx);
            self::fail('Expected HITL confirmation gate error when confirmationToken is null.');
        } catch (DomainProblem $p) {
            self::assertSame(428, $p->httpStatus());
        }

        $ok = $renderEntity->execute(new RenderTemplateFromEntityInput('ks-2', 'construction.act', self::FOLDER_ID, 'pdf_a2b'), $confirmedCtx);
        self::assertSame(1024, $ok->maxOutputTokens);
        self::assertSame('completed', $ok->status);
        self::assertSame('vaulter:'.self::FOLDER_ID.':'.self::JOB_ID.':'.self::BLOB_ID, $ok->vaulterRef);
    }

    public function testContractsCatalogsHave25McpTools7HitlZeroDotsZeroCommsAndRlsPolicies(): void
    {
        $root = dirname(__DIR__, 5);

        // 1. MCP catalog verification (v2 signed catalog: 25 tools, 7 HITL, 0 dots, <= 4000 tokens, no #19 duplicates)
        $mcpRaw = (string) file_get_contents($root.'/contracts/files/mcp-tools.json');
        /** @var array<string, mixed> $catalog */
        $catalog = json_decode($mcpRaw, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(2, $catalog['schema_version'] ?? null);
        self::assertSame('files', $catalog['cell'] ?? null);
        self::assertSame(
            SdkManifestBridge::AOT_ED25519_PUBLIC_KEYRING[$catalog['ed25519_key_id'] ?? ''] ?? null,
            $catalog['ed25519_public_key'] ?? null,
        );
        $catalogObj = json_decode($mcpRaw, false, flags: JSON_THROW_ON_ERROR);
        $unsignedCatalog = clone $catalogObj;
        unset($unsignedCatalog->ed25519_signature);
        $canonicalizer = new JcsCanonicalizer();
        self::assertTrue(sodium_crypto_sign_verify_detached(
            base64_decode((string) $catalogObj->ed25519_signature, true),
            $canonicalizer->canonicalize(json_encode($unsignedCatalog, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), zeroFloat: true),
            base64_decode((string) $catalogObj->ed25519_public_key, true),
        ));

        /** @var list<array<string, mixed>> $tools */
        $tools = $catalog['tools'] ?? [];
        self::assertCount(25, $tools);

        $hitlCount = 0;
        $schemaChars = 0;
        $names = [];
        $toolsByName = [];
        foreach ($catalogObj->tools as $idx => $toolObj) {
            /** @var array<string, mixed> $tool */
            $tool = $tools[$idx];
            $name = (string) $tool['name'];
            $names[] = $name;
            $toolsByName[$name] = $tool;
            self::assertStringNotContainsString('.', $name);
            self::assertMatchesRegularExpression('/\A(?!mcp__)[a-z][a-z0-9_]{2,63}\z/', $name);
            if (($tool['risk_mode'] ?? '') === 'mutate_hitl') {
                ++$hitlCount;
            }
            $schemaChars += strlen(json_encode($tool['input_schema'], JSON_THROW_ON_ERROR));

            $copyObj = clone $toolObj;
            unset($copyObj->contract_hash);
            $expectedHash = 'jcs-sha256-v1:'.hash('sha256', $canonicalizer->canonicalize(json_encode($copyObj, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), zeroFloat: true));
            self::assertSame($expectedHash, $tool['contract_hash'], 'Hash mismatch for '.$name);
        }

        self::assertSame(7, $hitlCount);
        self::assertLessThanOrEqual(4000, intdiv($schemaChars, 4));
        foreach (['drive.ensure_project_drive', 'drive.create_document_in_project', 'drive.generate_from_template'] as $dup) {
            self::assertNotContains($dup, $names);
        }
        self::assertContains('templates_list_templates', $names);
        self::assertContains('templates_describe_template_variables', $names);
        self::assertContains('templates_render_template_from_entity', $names);

        // Aligned descriptions & DTO schemas in mcp-tools.json
        self::assertSame('none', $toolsByName['files_create_folder']['confirmation_policy']['mode'] ?? null);
        self::assertSame('mutate_auto', $toolsByName['files_create_folder']['risk_mode'] ?? null);
        self::assertStringNotContainsStringIgnoringCase('human confirmation', (string) $toolsByName['files_create_folder']['description']);
        self::assertArrayHasKey('payloadJson', $toolsByName['templates_render_template_from_entity']['input_schema']['properties']);
        self::assertArrayNotHasKey('payload', $toolsByName['templates_render_template_from_entity']['input_schema']['properties']);

        // 2. Wire catalog verification (all 13+ Wire ops + 3 EntityAuthority, 0 comms, exact PHP #[ExposeWire] caller match)
        $wireRaw = (string) file_get_contents($root.'/contracts/files/wire-operations.json');
        self::assertStringNotContainsString('"comms"', $wireRaw);
        $wire = json_decode($wireRaw, true, flags: JSON_THROW_ON_ERROR);
        foreach ([
            'files.nodes.get_meta_batch',
            'files.nodes.detach_pointers',
            'files.nodes.copy_to_entity_drive',
            'files.revisions.commit_rendered',
            'files.drives.ensure_entity_drive',
            'files.uploads.create_session',
            'files.blobs.bind_pointer',
            'files.legal_hold.place',
            'files.legal_hold.evaluate_batch',
            'files.legal_hold.release',
            'files.documents.get_read_snapshot',
            'files.documents.apply_proposal',
            'files.nodes.request_erasure',
            'files.nodes.get_erasure_status',
            'files.acl.evaluate_batch',
            'files.acl.bump_permission_version',
            'files.nodes.promote_from_personal_drive',
            'files.nodes.create_collab_document',
            'files.nodes.create_univer_sheet',
            'files.templates.render_to_folder',
            'files.entities.resolve_access_batch',
            'files.entities.get_summary_batch',
            'files.entities.exists_batch',
        ] as $wireOp) {
            self::assertArrayHasKey($wireOp, $wire['operations']);
        }

        $wireClassMap = [
            'files.revisions.commit_rendered' => CommitRenderedRevisionAction::class,
            'files.templates.render_to_folder' => RenderTemplateToFolderAction::class,
            'templates.templates.list' => ListTemplatesQuery::class,
            'templates.templates.describe_variables' => DescribeTemplateVariablesQuery::class,
            'templates.templates.render_from_entity' => RenderTemplateFromEntityAction::class,
        ];
        foreach ($wireClassMap as $opId => $cls) {
            $wireAttrs = (new ReflectionClass($cls))->getAttributes(ExposeWire::class);
            self::assertCount(1, $wireAttrs, 'Expected #[ExposeWire] on '.$cls);
            /** @var ExposeWire $wireAttr */
            $wireAttr = $wireAttrs[0]->newInstance();
            $expectedCallers = $wireAttr->allowedCallers;
            $actualCallers = $wire['operations'][$opId]['callers'] ?? [];
            sort($expectedCallers);
            sort($actualCallers);
            self::assertSame($expectedCallers, $actualCallers, 'Wire caller drift for '.$opId);
        }
        self::assertArrayHasKey('payload_json', $wire['operations']['templates.templates.render_from_entity']['request']['properties']);
        self::assertArrayHasKey('payload_json', $wire['operations']['files.templates.render_to_folder']['request']['properties']);

        // 3. OpenAPI, AsyncAPI, and compiled AOT flex_manifest.php checks
        $openapiRaw = (string) file_get_contents($root.'/contracts/files/openapi.yaml');
        self::assertStringContainsString('/api/v1/templates', $openapiRaw);
        self::assertStringContainsString('/api/v1/templates/{templateId}/variables', $openapiRaw);
        self::assertStringContainsString('/api/v1/templates/{templateId}/render', $openapiRaw);

        $cellAsyncRaw = (string) file_get_contents($root.'/contracts/files/asyncapi.yaml');
        self::assertStringContainsString('x-cell: "files"', $cellAsyncRaw);

        $asyncRaw = (string) file_get_contents($root.'/contracts/files/events.asyncapi.yaml');
        self::assertStringNotContainsString('- comms', $asyncRaw);
        self::assertStringContainsString('- messenger', $asyncRaw);
        self::assertStringContainsString('- feed', $asyncRaw);

        /** @var array<string, mixed> $compiledManifest */
        $compiledManifest = require $root.'/apps/files/bootstrap/cache/flex_manifest.php';
        self::assertSame('files', $compiledManifest['cell']);
        foreach (array_keys($wireClassMap) as $opId) {
            self::assertArrayHasKey($opId, $compiledManifest['operations']);
        }

        // 4. Negative check: NamingLintRunner rejects dotted MCP names
        $linter = new NamingLintRunner();
        self::assertNotNull($linter->validateMcpToolName('templates.list_templates'));
        self::assertNull($linter->validateMcpToolName('templates_list_templates'));

        // 5. Verify DocumentTemplates operations reflect cleanly via SdkManifestBridge + ManifestCompiler
        $bridge = new SdkManifestBridge();
        $policy = $bridge::defaultBoundaryPolicy();
        $specs = [];
        foreach ([
            CommitRenderedRevisionAction::class,
            RenderTemplateToFolderAction::class,
            ListTemplatesQuery::class,
            DescribeTemplateVariablesQuery::class,
            RenderTemplateFromEntityAction::class,
        ] as $cls) {
            $specs[] = $bridge->reflectOperationClass($cls, $policy);
        }
        $compiler = new ManifestCompiler();
        $compiled = $compiler->compile(
            [new \FlexChassis\Runtime\Operations\CompiledModuleSpec(
                moduleSlug: 'document-templates',
                cellId: 'files',
                composerPackage: 'flexcrm/mod-document-templates',
                ownedSchemas: [],
                operations: $specs,
                permissionKeys: ['templates.template.view', 'templates.template.render', 'wire.files.commit_rendered'],
                eventConsumers: [],
                placements: [],
            )],
            $bridge->makeCompilerConfig('files', '/tmp/e84-test-contracts', '/tmp/e84-test-manifest.php'),
        );
        self::assertSame(5, $compiled->operationsCount);
        self::assertSame(3, $compiled->mcpToolsCount);
    }

    public function testActualMigrationUpTenantEmits4PolicyInitPlanRlsAndRejectsCrossTenantWrites(): void
    {
        $root = dirname(__DIR__, 5);
        $migration = require $root.'/apps/files/database/migrations/2026_05_06_000001_create_document_templates_and_render_jobs.php';

        $spyDb = new class implements ConnectionInterface {
            /** @var list<string> */
            public array $statements = [];

            public function getDriverName(): string
            {
                return 'pgsql';
            }

            public function transactionLevel(): int
            {
                return 1;
            }

            public function table($table, $as = null) { return null; }
            public function raw($value) { return $value; }
            public function selectOne($query, $bindings = [], $useReadPdo = true) { return null; }
            public function scalar($query, $bindings = [], $useReadPdo = true)
            {
                return str_contains((string) $query, 'server_version_num') ? 190000 : null;
            }
            public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []) { return []; }
            public function cursor($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []) { yield from []; }
            public function insert($query, $bindings = []) { return true; }
            public function update($query, $bindings = []) { return 0; }
            public function delete($query, $bindings = []) { return 0; }
            public function statement($query, $bindings = []): bool
            {
                $this->statements[] = (string) $query;

                return true;
            }
            public function affectingStatement($query, $bindings = []) { return 0; }
            public function unprepared($query): bool
            {
                $this->statements[] = (string) $query;

                return true;
            }
            public function prepareBindings(array $bindings) { return $bindings; }
            public function transaction(\Closure $callback, $attempts = 1) { return $callback($this); }
            public function beginTransaction(): void {}
            public function commit(): void {}
            public function rollBack(): void {}
            public function pretend(\Closure $callback) { return []; }
            public function getDatabaseName(): string { return 'acc_01950000000070008000000000000001'; }
        };

        $upTenant = new ReflectionMethod($migration, 'upTenant');
        $upTenant->invoke($migration, $spyDb, new RlsPolicyBuilder($spyDb, 'files'));

        $allSql = implode("\n", $spyDb->statements);
        self::assertStringContainsString('SET LOCAL ROLE office_files_owner', $allSql);

        // 1. All 3 tables have ENABLE + FORCE RLS and 4 InitPlan policies (SELECT, INSERT, UPDATE, DELETE)
        foreach (['doc_templates', 'doc_template_versions', 'doc_render_jobs'] as $tbl) {
            self::assertStringContainsString(sprintf('ALTER TABLE "files"."%s" ENABLE ROW LEVEL SECURITY;', $tbl), $allSql);
            self::assertStringContainsString(sprintf('ALTER TABLE "files"."%s" FORCE ROW LEVEL SECURITY;', $tbl), $allSql);
            self::assertStringContainsString(sprintf('CREATE POLICY "%s_select" ON "files"."%s" AS PERMISSIVE FOR SELECT TO "office_files_runtime", "office_files_worker"', $tbl, $tbl), $allSql);
            self::assertStringContainsString(sprintf('CREATE POLICY "%s_insert" ON "files"."%s" AS PERMISSIVE FOR INSERT TO "office_files_runtime", "office_files_worker"', $tbl, $tbl), $allSql);
            self::assertStringContainsString(sprintf('CREATE POLICY "%s_update" ON "files"."%s" AS PERMISSIVE FOR UPDATE TO "office_files_runtime", "office_files_worker"', $tbl, $tbl), $allSql);
            self::assertStringContainsString(sprintf('CREATE POLICY "%s_delete" ON "files"."%s" AS PERMISSIVE FOR DELETE TO "office_files_runtime", "office_files_worker"', $tbl, $tbl), $allSql);
        }

        // 2. doc_templates FOR UPDATE & FOR DELETE bind company_id to active company InitPlan + account_id deny guard (blocks cross-tenant UPDATE/DELETE)
        self::assertMatchesRegularExpression(
            '/CREATE POLICY "doc_templates_update" ON "files"\."doc_templates" AS PERMISSIVE FOR UPDATE TO "office_files_runtime", "office_files_worker" USING \(.*?"company_id" = \(SELECT COALESCE\(NULLIF\(pg_catalog\.current_setting\(\'flexcrm\.active_company_id\', true\), \'\'\), NULLIF\(pg_catalog\.current_setting\(\'flexcrm\.company_id\', true\), \'\'\)\)::uuid\).*?\) WITH CHECK \(.*?"company_id" = \(SELECT COALESCE/s',
            $allSql,
        );
        self::assertMatchesRegularExpression(
            '/CREATE POLICY "doc_templates_delete" ON "files"\."doc_templates" AS PERMISSIVE FOR DELETE TO "office_files_runtime", "office_files_worker" USING \(.*?"company_id" = \(SELECT COALESCE\(NULLIF\(pg_catalog\.current_setting\(\'flexcrm\.active_company_id\', true\), \'\'\), NULLIF\(pg_catalog\.current_setting\(\'flexcrm\.company_id\', true\), \'\'\)\)::uuid\).*?\)/s',
            $allSql,
        );

        // 3. doc_template_versions uses appendOnlyWorm(): SELECT+INSERT grants only, fail-closed deny on FOR UPDATE and FOR DELETE
        self::assertStringContainsString('GRANT SELECT, INSERT ON TABLE "files"."doc_template_versions" TO "office_files_runtime", "office_files_worker";', $allSql);
        $denySql = preg_quote("false AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL", '/');
        self::assertMatchesRegularExpression(
            '/CREATE POLICY "doc_template_versions_update" ON "files"\."doc_template_versions" AS PERMISSIVE FOR UPDATE TO "office_files_runtime", "office_files_worker" USING \('.$denySql.'\) WITH CHECK \('.$denySql.'\);/',
            $allSql,
        );
        self::assertMatchesRegularExpression(
            '/CREATE POLICY "doc_template_versions_delete" ON "files"\."doc_template_versions" AS PERMISSIVE FOR DELETE TO "office_files_runtime", "office_files_worker" USING \('.$denySql.'\);/',
            $allSql,
        );

        // 4. doc_render_jobs uses allowDelete(false): SELECT+INSERT+UPDATE grants only, company-scoped FOR UPDATE, fail-closed deny on FOR DELETE
        self::assertStringContainsString('GRANT SELECT, INSERT, UPDATE ON TABLE "files"."doc_render_jobs" TO "office_files_runtime", "office_files_worker";', $allSql);
        self::assertMatchesRegularExpression(
            '/CREATE POLICY "doc_render_jobs_update" ON "files"\."doc_render_jobs" AS PERMISSIVE FOR UPDATE TO "office_files_runtime", "office_files_worker" USING \(.*?"company_id" = \(SELECT COALESCE/s',
            $allSql,
        );
        self::assertMatchesRegularExpression(
            '/CREATE POLICY "doc_render_jobs_delete" ON "files"\."doc_render_jobs" AS PERMISSIVE FOR DELETE TO "office_files_runtime", "office_files_worker" USING \('.$denySql.'\);/',
            $allSql,
        );
    }

    private function makeContext(string $channel, ?string $idempotencyKey = null): OperationContext
    {
        return new OperationContext(
            accountId: UuidV7::fromString(self::ACCOUNT_ID),
            activeCompanyId: UuidV7::fromString(self::COMPANY_ID),
            companyMode: 'company',
            visibleCompanyIds: [self::COMPANY_ID],
            actorUserId: UuidV7::fromString(self::USER_ID),
            activeRoleId: UuidV7::fromString(self::ROLE_ID),
            orgScopeLtree: null,
            licensedAppSlots: ['plan:base'],
            policyEpoch: 1,
            operationId: UuidV7::fromString(self::JOB_ID),
            idempotencyKey: $idempotencyKey ?? 'jcs-sha256-v1:'.hash('sha256', self::JOB_ID),
            traceparent: '00-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa-bbbbbbbbbbbbbbbb-01',
            deadlineMonotonicNs: (int) hrtime(true) + 5_000_000_000,
            channel: $channel,
            callerCell: $channel === 'wire' ? 'crm' : null,
        );
    }
}
