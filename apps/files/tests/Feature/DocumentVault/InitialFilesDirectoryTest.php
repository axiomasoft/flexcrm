<?php

declare(strict_types=1);

namespace FlexCrm\Tests\OfficeFiles\Feature\DocumentVault;

use DateTimeImmutable;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexChassis\Outbox\Contracts\ConsumedDelivery;
use FlexChassis\Outbox\Writer\OutboxWriter;
use FlexCrm\Modules\DocumentVault\Domain\Acl\OrgProjectionRepository;
use FlexCrm\Modules\DocumentVault\Infrastructure\Consumers\InitialFilesDirectoryConsumer;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use FlexCrm\Modules\DocumentVault\Tests\VaultAclDatabaseTestCase;
use Illuminate\Database\Connection;
use Illuminate\Database\Connectors\ConnectionFactory;
use LogicException;
use PHPUnit\Framework\Attributes\Group;

require_once dirname(__DIR__, 5).'/modules/files/DocumentVault/tests/Integration/DocumentAclAndHold/VaultAclDatabaseTestCase.php';

#[Group('pg-integration')]
final class InitialFilesDirectoryTest extends VaultAclDatabaseTestCase
{
    public function test_worker_initial_directory_replay_and_archive_ordering(): void
    {
        $db = $this->workerConnection();
        $marker = $db->selectOne('SELECT account_id, resource_ref, incarnation, recovery_generation FROM public.tenant_binding WHERE singleton');
        $this->app['config']->set('runtime.tenant_binding', (array) $marker);
        $company = UuidV7::generate();
        $user = UuidV7::generate();
        $role = UuidV7::generate();
        $assignment = UuidV7::generate();
        $scope = new ScopeContext('flexcrm', $marker->account_id, $marker->incarnation, $company, ScopeMode::Scoped,
            [$company], $user, $role, SchemaSearchPath::from(['files','ext']), activeRoleSlug: 'company_owner',
            scopeGucNoun: 'company', binding: new TenantBindingExpectation($marker->resource_ref, $marker->incarnation, $marker->recovery_generation));
        $writer = new OutboxWriter();
        $payload = ['company_id'=>$company, 'user_id'=>$user, 'role_id'=>$role, 'role_slug'=>'company_owner',
            'assignment_id'=>$assignment,'role_revision'=>1,'incarnation'=>$marker->incarnation,'recovery_generation'=>$marker->recovery_generation];
        $event = $writer->buildEnvelope(UuidV7::generate(), InitialFilesDirectoryConsumer::EVENT, 'crm', 'intra_account',
            $marker->account_id, $company, 'company', $company, 'system', null, null,
            'files-directory:'.$assignment, 1, 1, null, $payload, occurredAt: new DateTimeImmutable('2026-01-01T00:00:00Z'));
        $delivery = new ConsumedDelivery(UuidV7::generate(), '2026-01-01T00:00:00Z', $event->eventId,
            '2026-01-01T00:00:00Z', UuidV7::generate(), 1, 1, 0, $event);
        $consumer = $this->app->make(InitialFilesDirectoryConsumer::class);
        $read = fn () => $this->app->make(OfficeFilesTransactionContext::class)->run($db, $scope, static fn (Connection $tx) =>
            $tx->table('files.ref_acc_roles')->where('company_id',$company)->where('id',$role)->count());
        self::assertSame(0, $read());
        $consumer->handle($delivery);
        $consumer->handle($delivery);
        self::assertSame(1, $read());
        $archive = $writer->buildEnvelope(UuidV7::generate(), 'access.role.archived', 'crm', 'intra_account',
            $marker->account_id, $company, 'company', $company, 'system', null, null,
            'role:'.$role, 1, 2, null, ['company_id'=>$company,'role_id'=>$role], occurredAt: new DateTimeImmutable('2026-01-02T00:00:00Z'));
        $this->app->make(OrgProjectionRepository::class)->apply($scope, $archive);
        $consumer->handle($delivery);
        self::assertSame(0, $read());
        // Archive arriving before the initial event must leave no resurrected reference.
        $secondRole = UuidV7::generate();
        $secondAssignment = UuidV7::generate();
        $archiveFirst = $writer->buildEnvelope(UuidV7::generate(), 'access.role.archived', 'crm', 'intra_account',
            $marker->account_id, $company, 'company', $company, 'system', null, null,
            'role:'.$secondRole, 1, 2, null, ['company_id'=>$company,'role_id'=>$secondRole], occurredAt: new DateTimeImmutable('2026-01-02T00:00:00Z'));
        $this->app->make(OrgProjectionRepository::class)->apply($scope, $archiveFirst);
        $late = $writer->buildEnvelope(UuidV7::generate(), InitialFilesDirectoryConsumer::EVENT, 'crm', 'intra_account',
            $marker->account_id, $company, 'company', $company, 'system', null, null,
            'files-directory:'.$secondAssignment, 1, 1, null, array_replace($payload,['role_id'=>$secondRole,'assignment_id'=>$secondAssignment]),
            occurredAt: new DateTimeImmutable('2026-01-02T00:00:00Z'));
        $consumer->handle(new ConsumedDelivery(UuidV7::generate(), '2026-01-01T00:00:00Z', $late->eventId,
            '2026-01-01T00:00:00Z', UuidV7::generate(), 1, 1, 0, $late));
        self::assertSame(0, $this->app->make(OfficeFilesTransactionContext::class)->run($db,$scope,fn (Connection $tx) =>
            $tx->table('files.ref_acc_roles')->where('company_id',$company)->where('id',$secondRole)->count()));
        $lockConfig = $db->getConfig();
        unset($lockConfig['name']);
        $lock = $this->app->make(ConnectionFactory::class)->make($lockConfig, 'files-directory-lock');
        $lock->beginTransaction();
        try {
            self::assertTrue($lock->scalar('SELECT pg_try_advisory_xact_lock(hashtextextended(?,0))', ['files:initial-directory:'.$company]));
            try {
                $consumer->handle($delivery);
                self::fail('Initial projection passed a concurrent archive lock.');
            } catch (LogicException $error) {
                self::assertSame('Concurrent Files directory projection.', $error->getMessage());
            }
        } finally {
            $lock->rollBack();
        }
        self::assertSame(0, $read());
        $bad = $writer->buildEnvelope(UuidV7::generate(), InitialFilesDirectoryConsumer::EVENT, 'feed', 'intra_account',
            $marker->account_id, $company, 'company', $company, 'system', null, null,
            'files-directory:'.$assignment, 1, 1, null, $payload);
        $this->expectException(LogicException::class);
        $consumer->handle(new ConsumedDelivery(UuidV7::generate(), '2026-01-01T00:00:00Z', $bad->eventId,
            '2026-01-01T00:00:00Z', UuidV7::generate(), 1, 1, 0, $bad));
    }
}
