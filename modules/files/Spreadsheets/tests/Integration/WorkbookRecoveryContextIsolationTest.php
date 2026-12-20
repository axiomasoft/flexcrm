<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Tests;

use Closure;
use FlexCrm\Modules\Collab\Infrastructure\Vaulter\CollaborationUser;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Vaulter\FilesWorkbookRecoveryContext;
use Vaulter\Drive\Models\Drive;
use Vaulter\ValueObjects\Access\Actor;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use FlexCrm\Modules\DocumentVault\Tests\FilesTestScope;
use FlexCrm\Modules\DocumentVault\Tests\VaultAclDatabaseTestCase;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use Vaulter\Documents\Contracts\AtomicDocumentMutation;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Schema\SchemaHelpers;
use Vaulter\Sheets\Actions\CommitWorkbookCommand;
use Vaulter\Sheets\Contracts\WorkbookRecoveryContext;
use Vaulter\Sheets\Data\WorkbookCommand;
use Vaulter\Sheets\Jobs\RunWorkbookCommand;
use Vaulter\Sheets\Types\SpreadsheetDocumentType;

require_once dirname(__DIR__, 3).'/DocumentVault/tests/Integration/DocumentAclAndHold/VaultAclDatabaseTestCase.php';
require_once dirname(__DIR__, 3).'/DocumentVault/tests/Unit/FilesTestScope.php';

final class WorkbookRecoveryContextIsolationTest extends VaultAclDatabaseTestCase
{
    public function testTheJobChecksTheRestoredIdentityAndLiveCompanyBeforeMutation(): void
    {
        $db = $this->workerConnection();
        $transaction = $this->app->make(OfficeFilesTransactionContext::class);
        $resolver = $this->app->make(WorkbookRecoveryContext::class);
        self::assertInstanceOf(FilesWorkbookRecoveryContext::class, $resolver);
        $company = (string) Str::uuid7();
        $scope = $this->companyScope($db, $company);
        $record = (string) Str::uuid7();
        $node = (string) Str::uuid7();

        // Observe entry to the mutation boundary without invoking the external calculator in a Files transaction.
        $mutations = $this->createMock(AtomicDocumentMutation::class);
        $mutations->expects(self::never())->method('run');
        $commit = $this->app->makeWith(CommitWorkbookCommand::class, ['mutations' => $mutations]);
        $job = new RunWorkbookCommand($record);
        $schema = $this->app->make(SchemaHelpers::class);
        $deferred = new class implements WorkbookRecoveryContext
        {
            public ?Closure $resume = null;

            public function run(string $tenant, string $scope, string $actorType, string $actorId, string $node, Closure $operation): void
            {
                $this->resume = $operation;
            }
        };

        $restored = $transaction->run($db, $scope, static function (Connection $db) use (
            $resolver, $company, $record, $node, $job, $schema, $deferred, $commit,
        ): DriveContext {
            self::assertSame('office_files_worker', $db->selectOne('SELECT current_user AS role')->role);
            ['drive' => $drive, 'root' => $root] = self::seedDrive($db, $company);
            self::seedNode($db, $company, $drive, $node, $root, 'document');
            $document = (string) Str::uuid7();
            $db->table('files.v_documents')->insert([
                'id' => $document, 'tenant_id' => $company, 'node_id' => $node,
                'type' => SpreadsheetDocumentType::KEY, 'schema_version' => 2, 'write_mode' => 'snapshot',
            ]);
            $intent = (object) [
                'node_id' => $node, 'command_id' => $record, 'expected_generation' => 0,
                'policy' => 'exact_base', 'if_match' => '"'.$node.'.0.0"',
                'commands' => [(object) ['kind' => 'set_number', 'sheet_id' => 'sheet', 'row' => 1,
                    'column' => 1, 'value' => 42, 'expected' => null]],
            ];
            $identity = ['tenant_id' => $company, 'project_scope' => 'drive:'.$drive,
                'subject_type' => 'org_user', 'subject_id' => FilesTestScope::ACTOR];
            $db->table('files.v_sheets_commands')->insert($identity + [
                'id' => $record, 'document_id' => $document, 'command_id' => $record,
                'fingerprint' => WorkbookCommand::fromWire($intent, $intent->if_match)->fingerprint(),
                'generation' => 0, 'base_position' => 0, 'state' => 'running',
                'intent' => json_encode($intent, JSON_THROW_ON_ERROR), 'replay_until' => now()->addHour(),
            ]);

            // No authenticated retry exists. Even a complete synthetic intent grants no authority.
            $resolver->run($company, 'drive:'.$drive, 'org_user', FilesTestScope::ACTOR, $node,
                static function (): void { self::fail('The queue restored a principal without authorization.'); });
            $job->handle($schema, $resolver, $commit);

            // Probe the package identity checks independently from Files authorization.
            $context = DriveContext::for(Drive::on('pgsql')->useWritePdo()->findOrFail($drive),
                Actor::user((new CollaborationUser())->forceFill(['id' => FilesTestScope::ACTOR])), (string) Str::uuid7());
            self::assertSame($company, $context->operation->tenant->id);
            self::assertSame('drive:'.$drive, $context->operation->scope->kind.':'.$context->operation->scope->id);
            self::assertSame('org_user', $context->actor->ref()->type);
            self::assertSame(FilesTestScope::ACTOR, $context->actor->ref()->id);

            $commands = static fn () => $db->table('files.v_sheets_commands')->where('id', $record);
            foreach (['project_scope' => 'drive:'.Str::uuid7(), 'subject_id' => (string) Str::uuid7(), 'subject_type' => 'acc_role'] as $field => $other) {
                $commands()->update([$field => $other]);
                $deferred->resume = null;
                $job->handle($schema, $deferred, $commit);
                self::assertInstanceOf(Closure::class, $deferred->resume);
                ($deferred->resume)($context);
                self::assertSame('running', $commands()->value('state'));
                $commands()->update([$field => $identity[$field]]);
            }

            // Pause the real job after reading the row. The next company must not inherit its authority.
            $deferred->resume = null;
            $job->handle($schema, $deferred, $commit);
            self::assertInstanceOf(Closure::class, $deferred->resume);

            return $context;
        });

        $transaction->run($db, $this->companyScope($db, (string) Str::uuid7()),
            static function (Connection $db) use ($deferred, $restored, $record): void {
                self::assertFalse($db->table('files.v_sheets_commands')->where('id', $record)->exists());
                ($deferred->resume)($restored);
            });

        $transaction->run($db, $scope, static function (Connection $db) use ($record, $job, $schema, $resolver, $commit): void {
            $commands = static fn () => $db->table('files.v_sheets_commands')->where('id', $record);
            self::assertSame('running', $commands()->value('state'));
            // The real Files journal stores no command bytes. Retry requires the original request.
            $commands()->update(['intent' => json_encode(['input_hash' => hash('sha256', $record),
                'pv' => ['global' => 0, 'drive' => 0, 'node' => 0, 'subject' => 0]], JSON_THROW_ON_ERROR)]);
            $job->handle($schema, $resolver, $commit);
            $job->handle($schema, $resolver, $commit);
            self::assertSame(1, $commands()->count());
            self::assertNull($commands()->value('receipt_id'));
            self::assertSame('running', $commands()->value('state'));
        });
    }

    private function companyScope(Connection $db, string $company): ScopeContext
    {
        $marker = $db->selectOne('SELECT account_id, resource_ref, incarnation, recovery_generation FROM public.tenant_binding WHERE singleton');
        $this->app['config']->set('runtime.tenant_binding', (array) $marker);

        return new ScopeContext('flexcrm', $marker->account_id, $marker->incarnation, $company, ScopeMode::Scoped,
            [$company], FilesTestScope::ACTOR, FilesTestScope::ROLE, SchemaSearchPath::from(['files', 'ext']),
            activeRoleSlug: 'company_owner', scopeGucNoun: 'company',
            binding: new TenantBindingExpectation($marker->resource_ref, $marker->incarnation, $marker->recovery_generation));
    }
}
