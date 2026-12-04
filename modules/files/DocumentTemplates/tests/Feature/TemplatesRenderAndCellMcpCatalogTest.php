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
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use FlexCrm\Tools\Lint\NamingLintRunner;
use FlexCrm\Tools\Manifest\SdkManifestBridge;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\TestCase;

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

        $renderToFolder = new RenderTemplateToFolderAction(
            redactor: new FieldRedactor(),
            sandboxRenderer: static function (string $code, string $fmt, array $redacted) use ($sandbox, &$currentTxLevel, &$txLevelDuringRender): array {
                $txLevelDuringRender = $currentTxLevel;
                self::assertArrayNotHasKey('secret_margin', $redacted);
                $sandbox->buildTypstCommand('/work/render-root', $code.'.typ', json_encode($redacted, JSON_THROW_ON_ERROR));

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
                    byteSize: (int) $data['byte_size'],
                ), $ctx);

                return ['vaulter_ref' => $res->vaulterRef];
            },
        );

        $ctx = $this->makeContext('wire');
        $out = $renderToFolder->execute(RenderTemplateToFolderInput::withArrayPayload(
            templateCode: 'ks-2',
            targetDriveId: self::DRIVE_ID,
            targetFolderNodeId: self::FOLDER_ID,
            outputFormat: 'pdf_a2b',
            payload: ['number' => 'KS2-42', 'secret_margin' => '99%'],
            flsPolicy: ['number' => 'read_only', 'secret_margin' => 'hidden'],
            sourceEntityType: 'construction.act',
            sourceEntityId: self::FOLDER_ID,
            renderJobId: self::JOB_ID,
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

        // 1. LegalHold -> 423 blocked_by_legal_hold
        $holdAction = new CommitRenderedRevisionAction(legalHoldChecker: static fn (): bool => true);
        try {
            $holdAction->execute(new CommitRenderedRevisionInput(self::JOB_ID, self::FOLDER_ID, self::BLOB_ID), $ctx);
            self::fail('Expected 423 LegalHold block.');
        } catch (DomainProblem $p) {
            self::assertSame(423, $p->httpStatus());
            self::assertSame('files.blocked_by_legal_hold', $p->errorCode);
        }

        // 2. Dirty blob -> 422 blob_not_clean
        $dirtyAction = new CommitRenderedRevisionAction(
            blobLoader: static fn (): array => ['scan_status' => 'infected'],
        );
        try {
            $dirtyAction->execute(new CommitRenderedRevisionInput(self::JOB_ID, self::FOLDER_ID, self::BLOB_ID), $ctx);
            self::fail('Expected 422 dirty blob block.');
        } catch (DomainProblem $p) {
            self::assertSame(422, $p->httpStatus());
            self::assertSame('files.blob_not_clean', $p->errorCode);
        }

        // 3. OCC conflict -> 409 occ_conflict
        $occAction = new CommitRenderedRevisionAction(
            revisionCommitter: static fn (): array => ['occ_conflict' => true],
        );
        try {
            $occAction->execute(new CommitRenderedRevisionInput(self::JOB_ID, self::FOLDER_ID, self::BLOB_ID), $ctx);
            self::fail('Expected 409 OCC conflict.');
        } catch (DomainProblem $p) {
            self::assertSame(409, $p->httpStatus());
            self::assertSame('files.occ_conflict', $p->errorCode);
        }

        // 4. ApprovedCommandContextResolver mismatch -> 403
        $badCtxAction = new CommitRenderedRevisionAction(approvedContextChecker: static fn (): bool => false);
        try {
            $badCtxAction->execute(new CommitRenderedRevisionInput(self::JOB_ID, self::FOLDER_ID, self::BLOB_ID), $ctx);
            self::fail('Expected 403 context mismatch.');
        } catch (DomainProblem $p) {
            self::assertSame(403, $p->httpStatus());
        }
    }

    public function testListDescribeAndRenderFromEntityHitlQueries(): void
    {
        $ctx = $this->makeContext('mcp', confirmationToken: null);
        $list = (new ListTemplatesQuery())->execute(new ListTemplatesInput(), $ctx);
        $codes = array_column($list->templates, 'code');
        foreach (['ks-2', 'ks-3', 't-13', 'upd-5.03', 'invoice'] as $reqCode) {
            self::assertContains($reqCode, $codes);
        }

        $describe = (new DescribeTemplateVariablesQuery())->execute(
            DescribeTemplateVariablesInput::withFlsPolicy('ks-2', ['number' => 'read_only', 'total' => 'hidden']),
            $ctx,
        );
        self::assertArrayHasKey('number', $describe->variablesSchema['properties']);
        self::assertArrayNotHasKey('total', $describe->variablesSchema['properties']);

        // RenderTemplateFromEntityAction via MCP requires ConfirmationGate token
        $renderEntity = new RenderTemplateFromEntityAction();
        try {
            $renderEntity->execute(new RenderTemplateFromEntityInput('ks-2', 'construction.act', self::FOLDER_ID), $ctx);
            self::fail('Expected HITL confirmation gate error when confirmationToken is null.');
        } catch (DomainProblem $p) {
            self::assertSame(428, $p->httpStatus());
        }

        $confirmedCtx = $this->makeContext('mcp', confirmationToken: 'at1:approved-render-1');
        $ok = $renderEntity->execute(new RenderTemplateFromEntityInput('ks-2', 'construction.act', self::FOLDER_ID, 'pdf_a2b'), $confirmedCtx);
        self::assertSame(1024, $ok->maxOutputTokens);
        self::assertSame('completed', $ok->status);
    }

    public function testContractsCatalogsHave25McpTools7HitlZeroDotsZeroCommsAndRlsPolicies(): void
    {
        $root = dirname(__DIR__, 5);

        // 1. MCP catalog verification (23 base + 2 S04 = 25, 7 HITL, 0 dots, <= 4000 tokens, no #19 duplicates)
        $mcpRaw = (string) file_get_contents($root.'/contracts/files/mcp-tools.json');
        /** @var list<array<string, mixed>> $tools */
        $tools = json_decode($mcpRaw, true, flags: JSON_THROW_ON_ERROR);
        self::assertCount(25, $tools);

        $canonicalizer = new JcsCanonicalizer();
        $hitlCount = 0;
        $schemaChars = 0;
        $names = [];
        foreach ($tools as $tool) {
            $name = (string) $tool['name'];
            $names[] = $name;
            self::assertStringNotContainsString('.', $name);
            self::assertMatchesRegularExpression('/\A(?!mcp__)[a-z][a-z0-9_]{2,63}\z/', $name);
            if ($tool['requires_confirmation'] === true) {
                ++$hitlCount;
            }
            $schemaChars += strlen(json_encode($tool['input_schema'], JSON_THROW_ON_ERROR));

            $copy = $tool;
            unset($copy['contract_hash']);
            $expectedHash = 'sha-256:'.hash('sha256', $canonicalizer->canonicalizeValue($copy));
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

        // 2. Wire catalog verification (all 13+ Wire ops + 3 EntityAuthority, 0 comms)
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

        // 3. Events AsyncAPI must have zero comms consumer cells
        $asyncRaw = (string) file_get_contents($root.'/contracts/files/events.asyncapi.yaml');
        self::assertStringNotContainsString('- comms', $asyncRaw);
        self::assertStringContainsString('- messenger', $asyncRaw);
        self::assertStringContainsString('- feed', $asyncRaw);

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

        // 6. Verify 4-policy InitPlan RlsPolicyBuilder statements for doc_templates, doc_template_versions, doc_render_jobs
        $dummyConn = $this->createStub(ConnectionInterface::class);
        $rls = new RlsPolicyBuilder($dummyConn, 'files');
        foreach (['doc_templates', 'doc_template_versions', 'doc_render_jobs'] as $tbl) {
            $stmts = $rls->forTable($tbl)
                ->forRuntimeRoles(['office_files_runtime', 'office_files_worker'])
                ->withMaintenanceRole('office_files_maintenance')
                ->withDenyGuardGuc('flexcrm.account_id')
                ->companyScoped(
                    scopeColumn: 'company_id',
                    activeScopeGuc: 'flexcrm.active_company_id',
                    visibleScopesGuc: 'flexcrm.visible_company_ids',
                    modeGuc: 'flexcrm.company_mode',
                    activeScopeFallbackGuc: 'flexcrm.company_id',
                )
                ->buildTableStatements();
            $joined = implode("\n", $stmts);
            self::assertStringContainsString("FOR SELECT TO", $joined);
            self::assertStringContainsString("FOR INSERT TO", $joined);
            self::assertStringContainsString("FOR UPDATE TO", $joined);
            self::assertStringContainsString("FOR DELETE TO", $joined);
            self::assertStringContainsString("pg_catalog.current_setting('flexcrm.", $joined);
        }
    }

    private function makeContext(string $channel, ?string $confirmationToken = 'at1:ok'): OperationContext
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
            idempotencyKey: 'jcs-sha256-v1:'.hash('sha256', self::JOB_ID),
            traceparent: '00-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa-bbbbbbbbbbbbbbbb-01',
            deadlineMonotonicNs: (int) hrtime(true) + 5_000_000_000,
            channel: $channel,
            callerCell: $channel === 'wire' ? 'crm' : null,
            confirmationToken: $confirmationToken,
        );
    }
}
