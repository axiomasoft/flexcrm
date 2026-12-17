<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\Operations;

use App\Console\Kernel;
use App\Operations\CrmOperationIntentDispatcher;
use App\Operations\CrmOperationIntentHandler;
use App\Operations\CrmOperationIntentRepository;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Testing\GuardedPostgresProvisioner;
use FlexChassis\Testing\PostgresAdmin;
use FlexChassis\Testing\TestGuardConfig;
use FlexChassis\Testing\TestRunJournal;
use FlexCrm\Modules\VerticalHost\Domain\Contracts\VerticalRegistry;
use FlexCrm\Modules\VerticalHost\Infrastructure\Packman\CompiledVerticalRegistry;
use FlexCrm\Tests\CrmCore\Tenancy\RuntimeTestCase;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Connectors\PostgresConnector;
use Illuminate\Foundation\Application;
use Illuminate\Support\Carbon;
use LogicException;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Stringable;
use Symfony\Component\Process\Process;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Verification\BindingExpectation;

require_once dirname(__DIR__).'/Tenancy/SafeTenantRuntimeL1L2Test.php';

#[Group('integration')]
final class CrmOperationIntentTest extends RuntimeTestCase
{
    private const string OTHER = '0194f3a0-0007-7000-8000-000000000008';
    private const string SUBJECT = '0194f3a0-0008-7000-8000-000000000009';
    private const string KIND = 'sales.campaign.deliver';
    private const string OTHER_KIND = 'commerce.stock.post';

    private GuardedPostgresProvisioner $provisioner;
    private string $database;
    private PDO $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $guard = TestGuardConfig::forPrefix('flexcrm');
        $this->provisioner = new GuardedPostgresProvisioner($guard, $this->admin(self::liveValue('TEST_PGMAINTENANCE_DB'))->catalog(),
            new TestRunJournal($guard));
        $this->database = 'acc_'.bin2hex(random_bytes(8)).'_sim_'.$guard->runId();
        $this->provisioner->create($this->database, 'flexcrm_test_'.$guard->runId().'_tpl_v1');
        $this->admin = $this->admin($this->database)->catalog()->pdo();
        $stamp = $this->admin->prepare('UPDATE public.tenant_binding SET resource_ref=?,incarnation=?,recovery_generation=? WHERE singleton');
        $stamp->execute(['account:'.self::ACCOUNT, self::INCARNATION, self::GENERATION]);
        self::assertSame(1, $stamp->rowCount());
        $this->admin->prepare("INSERT INTO org.org_users(id,email,full_name,is_company_owner) VALUES (?,'test@example.invalid','Fixture',true)")
            ->execute([self::ACTOR]);
        $root = 'c_'.str_replace('-', '', self::COMPANY);
        foreach ([self::COMPANY, self::OTHER] as $company) {
            $label = 'c_'.str_replace('-', '', $company);
            $primary = $company === self::COMPANY;
            $this->admin->prepare(<<<'SQL'
                INSERT INTO org.org_companies(id,parent_company_id,label,kind,name,is_holding_root,is_primary,path)
                VALUES (?,?,?,?,'Fixture',?,?,?::ext.ltree)
                SQL)->execute([$company, $primary ? null : self::COMPANY, $label, $primary ? 'holding_root' : 'legal_entity',
                    (int) $primary, (int) $primary, $primary ? $root : $root.'.'.$label]);
            $this->admin->prepare('INSERT INTO org.org_company_members(company_id,user_id) VALUES (?,?)')->execute([$company, self::ACTOR]);
        }
    }

    protected function tearDown(): void
    {
        unset($this->admin);
        $this->provisioner->drop($this->database, $this->database);
        parent::tearDown();
    }

    private function admin(string $name): PostgresAdmin
    {
        return new PostgresAdmin(self::liveValue('TEST_PGHOST'), self::liveValue('TEST_PGPORT'), $name,
            self::liveValue('TEST_PGUSERNAME'), getenv('TEST_PGPASSWORD') ?: '');
    }

    private function runtime(string $role): Application
    {
        $app = $this->bootRuntime(static fn (array $route): PDO => (new PostgresConnector())->connect($route), $role, [
            'host' => self::liveValue('TEST_PGHOST'), 'port' => (int) self::liveValue('TEST_PGPORT'),
            'database' => $this->database, 'resource_ref' => 'account:'.self::ACCOUNT,
        ], self::liveValue('FLEXCRM_DB_PASSWORD_'.strtoupper($role)));
        $app->instance(VerticalRegistry::class, new CompiledVerticalRegistry());
        $app['config']->set('database.connections.tenant_queue.sslmode', 'prefer');

        return $app;
    }

    private function http(string $company, callable $work): mixed
    {
        $app = $this->runtime('crm_core_runtime');
        $selection = $this->selection($this->scopeRef(['companyId' => $company]), new BindingExpectation('account:'.self::ACCOUNT, self::INCARNATION, '1'));

        return $app->make(TenantRuntime::class)->run($selection, new Purpose('tenant:http'),
            static fn () => $work($app->make(CrmOperationIntentRepository::class), $app->make(ScopedDatabasePort::class)));
    }

    private function enqueue(string $company, string $kind = self::KIND): string
    {
        return $this->http($company, static function (CrmOperationIntentRepository $repository, ScopedDatabasePort $db) use ($kind): string {
            $handler = new IntentTestHandler($db, $kind);
            $first = $repository->enqueue($handler, self::SUBJECT, 'same', ['semantic' => 42], ['nonce' => 'first']);
            self::assertSame('pending', $first['state']);
            $retry = $repository->enqueue($handler, self::SUBJECT, 'same', ['semantic' => 42], ['nonce' => 'second']);
            self::assertSame($first['operation_id'], $retry['operation_id']);
            self::assertSame($first['operation_id'], $repository->read($handler, $first['operation_id'])['operation_id']);
            try {
                $repository->enqueue($handler, self::SUBJECT, 'same', ['semantic' => 43], []);
                self::fail('Mismatched command accepted.');
            } catch (DomainProblem $error) {
                self::assertSame(409, $error->httpStatus());
            }

            return $first['operation_id'];
        });
    }

    public function test_lost_202_replays_the_first_snapshot_and_schedule_uses_two_verified_scopes(): void
    {
        $first = $this->enqueue(self::COMPANY);
        $other = $this->enqueue(self::OTHER);
        self::assertNotSame($first, $other);
        self::assertSame(['first', 'first'], $this->admin->query("SELECT payload->>'nonce' FROM crm.operation_intents")->fetchAll(PDO::FETCH_COLUMN));
        $this->http(self::COMPANY, static function (CrmOperationIntentRepository $repository, ScopedDatabasePort $db) use ($other): void {
            self::assertNull($repository->read(new IntentTestHandler($db, self::KIND), $other));
        });
        self::assertSame('denied', $this->process(self::COMPANY, 'stale'));
        self::assertSame(2, $this->admin->query("SELECT count(*) FROM crm.operation_intents WHERE state='pending'")->fetchColumn());
        self::assertSame($first, $this->process(self::COMPANY));
        self::assertSame('pending', $this->state($other));
        self::assertSame($other, $this->process(self::OTHER));
        self::assertSame(2, $this->admin->query("SELECT count(*) FROM crm.operation_intents WHERE state='succeeded'")->fetchColumn());
    }

    public function test_lost_receipt_and_failed_projection_reconcile_by_the_original_id_with_enqueue_disabled(): void
    {
        $id = $this->enqueue(self::COMPANY);
        self::assertSame($id, $this->process(self::COMPANY, 'lost-response'));
        self::assertSame('uncertain', $this->state($id));
        $this->admin->exec("UPDATE crm.operation_intents SET available_at=clock_timestamp() WHERE state='uncertain'");
        self::assertSame('rolled-back', $this->process(self::COMPANY, 'projection-error'));
        self::assertSame('uncertain', $this->state($id));
        $this->admin->exec("UPDATE crm.operation_intents SET lease_until=clock_timestamp() WHERE state='uncertain'");
        self::assertSame($id, $this->process(self::COMPANY, 'reconcile'));
        self::assertSame('succeeded', $this->state($id));
        self::assertSame(3, $this->admin->query('SELECT fencing_token FROM crm.operation_intents')->fetchColumn());
        $this->http(self::COMPANY, static function (CrmOperationIntentRepository $repository, ScopedDatabasePort $db) use ($id): void {
            $handler = new IntentTestHandler($db, self::KIND);
            $stopped = new CrmOperationIntentRepository($db, new JcsCanonicalizer(), false);
            self::assertSame($id, $stopped->replay($handler, 'same', ['semantic' => 42])['operation_id']);
            try {
                $stopped->enqueue($handler, self::SUBJECT, 'new', [], []);
                self::fail('Enqueue must stay disabled during rollback.');
            } catch (DomainProblem $error) {
                self::assertSame('crm.enqueue_disabled', $error->errorCode);
            }
        });
        self::assertSame(1, $this->admin->query('SELECT count(*) FROM crm.operation_intents')->fetchColumn());
    }

    public function test_concurrent_claim_and_login_kind_scope_expiry_and_fence_guards(): void
    {
        $id = $this->enqueue(self::COMPANY);
        $other = $this->enqueue(self::OTHER);
        $otherKind = $this->enqueue(self::COMPANY, self::OTHER_KIND);
        $claim = static function (PDO $pdo, string $state = 'pending', string $company = self::COMPANY): array|false {
            $statement = $pdo->prepare('SELECT * FROM crm.claim_operation_intents_v1(?,?,?,?,1,30,?,?)');
            $statement->execute([self::ACCOUNT, $company, self::KIND, $state, self::INCARNATION, self::GENERATION]);

            return $statement->fetch(PDO::FETCH_ASSOC);
        };
        $settle = static function (PDO $pdo, array $lease, string $kind = self::KIND): bool {
            $statement = $pdo->prepare('SELECT crm.settle_operation_intent_v1(?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
            $statement->execute([self::ACCOUNT, self::COMPANY, $kind, $lease['operation_id'], $lease['state'], $lease['lease_token'],
                $lease['fencing_token'], 'succeeded', self::SUBJECT, $lease['input_digest'], null, null, self::INCARNATION, self::GENERATION]);

            return $statement->fetchColumn();
        };
        $one = $this->connection();
        $two = $this->connection();
        $lease = $claim($one);
        self::assertSame($id, $lease['operation_id']);
        self::assertFalse($claim($two));
        $two->commit();
        $one->commit();

        foreach ([
            ['crm_core_runtime', static fn (PDO $pdo) => $settle($pdo, $lease)],
            ['crm_core_worker', static fn (PDO $pdo) => $claim($pdo, 'pending', self::OTHER)],
            ['crm_core_worker', static fn (PDO $pdo) => $pdo->exec('UPDATE crm.operation_intents SET state=state')],
            ['crm_core_runtime', static fn (PDO $pdo) => $pdo->query('SELECT * FROM crm.operation_intents')],
        ] as [$login, $attempt]) {
            $connection = $this->connection($login);
            try {
                $attempt($connection);
                self::fail('Unexpected queue access.');
            } catch (PDOException $error) {
                self::assertSame('42501', $error->getCode());
            } finally {
                $connection->rollBack();
            }
        }
        $this->admin->prepare('UPDATE crm.operation_intents SET lease_until=clock_timestamp() WHERE operation_id=?')->execute([$id]);
        $worker = $this->connection();
        self::assertFalse($settle($worker, $lease));
        $recover = $worker->prepare('SELECT crm.recover_operation_intents_v1(?,?,?,100,?,?)');
        $recover->execute([self::ACCOUNT, self::COMPANY, self::KIND, self::INCARNATION, self::GENERATION]);
        self::assertSame(1, $recover->fetchColumn());
        $renewed = $claim($worker, 'uncertain');
        self::assertSame($id, $renewed['operation_id']);
        self::assertGreaterThan($lease['fencing_token'], $renewed['fencing_token']);
        self::assertFalse($settle($worker, $renewed, self::OTHER_KIND));
        self::assertFalse($settle($worker, ['lease_token' => $lease['lease_token']] + $renewed));
        self::assertFalse($settle($worker, ['fencing_token' => $lease['fencing_token']] + $renewed));
        self::assertTrue($settle($worker, $renewed));
        $worker->commit();
        self::assertSame('succeeded', $this->state($id));
        self::assertSame('pending', $this->state($other));
        self::assertSame('pending', $this->state($otherKind));
    }

    private function insertIntent(PDO $pdo, string $key, string $generation = self::GENERATION): string
    {
        $statement = $pdo->prepare('SELECT operation_id FROM crm.enqueue_operation_intent_v1(?,?,?,?,?,?,?,NULL,?,?)');
        $statement->execute([self::ACCOUNT, self::COMPANY, self::KIND, self::SUBJECT, $key,
            'jcs-sha256-v1:'.hash('sha256', '{"semantic":42}'), '{"nonce":"first"}', self::INCARNATION, $generation]);

        return $statement->fetchColumn();
    }

    private function claimIntent(PDO $pdo, string $generation, string $mode = 'pending'): array|false
    {
        $statement = $pdo->prepare('SELECT * FROM crm.claim_operation_intents_v1(?,?,?,?,1,60,?,?)');
        $statement->execute([self::ACCOUNT, self::COMPANY, self::KIND, $mode, self::INCARNATION, $generation]);

        return $statement->fetch(PDO::FETCH_ASSOC);
    }

    public function test_recovery_generation_fences_active_and_pending_intents_without_another_submission(): void
    {
        $previous = str_repeat('b', 32);
        $stamp = $this->admin->prepare('UPDATE public.tenant_binding SET recovery_generation=? WHERE singleton');
        $stamp->execute([$previous]);
        $runtime = $this->connection('crm_core_runtime');
        $first = $this->insertIntent($runtime, 'before-restore', $previous);
        $checking = $this->insertIntent($runtime, 'checking-restore', $previous);
        $pending = $this->insertIntent($runtime, 'pending-restore', $previous);
        $runtime->commit();
        $worker = $this->connection();
        $old = $this->claimIntent($worker, $previous);
        self::assertSame($first, $old['operation_id']);
        $other = $this->claimIntent($worker, $previous);
        self::assertSame($checking, $other['operation_id']);
        $uncertain = $worker->prepare('SELECT crm.settle_operation_intent_v1(?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $uncertain->execute([self::ACCOUNT, self::COMPANY, self::KIND, $checking, 'submitting', $other['lease_token'],
            $other['fencing_token'], 'uncertain', null, null, 'operation.unconfirmed', 1, self::INCARNATION, $previous]);
        self::assertTrue($uncertain->fetchColumn());
        $worker->commit();
        $this->admin->exec("UPDATE crm.operation_intents SET available_at=clock_timestamp() WHERE state='uncertain'");
        $worker = $this->connection();
        $staleCheck = $this->claimIntent($worker, $previous, 'uncertain');
        self::assertSame($checking, $staleCheck['operation_id']);
        $worker->commit();

        $stamp->execute([self::GENERATION]);
        $current = $this->connection();
        $settle = $current->prepare('SELECT crm.settle_operation_intent_v1(?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $settle->execute([self::ACCOUNT, self::COMPANY, self::KIND, $first, 'submitting', $old['lease_token'],
            $old['fencing_token'], 'succeeded', self::SUBJECT, $old['input_digest'], null, null, self::INCARNATION, self::GENERATION]);
        self::assertFalse($settle->fetchColumn());
        $settle->execute([self::ACCOUNT, self::COMPANY, self::KIND, $checking, 'uncertain', $staleCheck['lease_token'],
            $staleCheck['fencing_token'], 'succeeded', self::SUBJECT, $staleCheck['input_digest'], null, null, self::INCARNATION, self::GENERATION]);
        self::assertFalse($settle->fetchColumn());
        self::assertFalse($this->claimIntent($current, self::GENERATION));
        $recover = $current->prepare('SELECT crm.recover_operation_intents_v1(?,?,?,100,?,?)');
        $recover->execute([self::ACCOUNT, self::COMPANY, self::KIND, self::INCARNATION, self::GENERATION]);
        self::assertSame(3, $recover->fetchColumn());
        $current->commit();
        $rows = $this->admin->query('SELECT * FROM crm.operation_intents ORDER BY operation_id')->fetchAll(PDO::FETCH_ASSOC);
        self::assertSame([$first, $checking, $pending], array_column($rows, 'operation_id'));
        self::assertSame(['before-restore', 'checking-restore', 'pending-restore'], array_column($rows, 'idem_key'));
        foreach ($rows as $row) {
            self::assertSame('uncertain', $row['state']);
            self::assertSame($previous, $row['origin_generation']);
            self::assertSame($old['input_digest'], $row['input_digest']);
            self::assertNull($row['lease_token']);
            self::assertNull($row['lease_generation']);
        }
        self::assertSame($first, $this->process(self::COMPANY, 'reconcile'));
        self::assertSame('succeeded', $this->state($first));
        self::assertSame($checking, $this->process(self::COMPANY, 'reconcile'));
        self::assertSame('succeeded', $this->state($checking));
        self::assertSame('absent:'.$pending, $this->process(self::COMPANY, 'restore-absent'));
        self::assertSame('uncertain', $this->state($pending));
        self::assertSame('', $this->process(self::COMPANY, 'restore-absent'));
        $this->http(self::COMPANY, static function (CrmOperationIntentRepository $repository, ScopedDatabasePort $db) use ($pending): void {
            $handler = new IntentTestHandler($db, self::KIND);
            $read = $repository->read($handler, $pending);
            self::assertSame('operation.manual_review', $read['error_code']);
            self::assertNull($read['next_check_at']);
            self::assertSame($read, $repository->replay($handler, 'pending-restore', ['semantic' => 42]));
        });
    }

    public function test_owner_write_rolls_back_before_a_competing_replay_with_either_nonce(): void
    {
        $this->admin->exec('CREATE TABLE public.test_local_effects (id integer PRIMARY KEY)');
        $this->admin->exec('GRANT INSERT ON public.test_local_effects TO crm_core_runtime');
        $this->http(self::COMPANY, function (CrmOperationIntentRepository $repository, ScopedDatabasePort $db): void {
            $handler = new IntentTestHandler($db, self::KIND);
            $winner = $this->connection('crm_core_runtime');
            $winner->exec('INSERT INTO public.test_local_effects VALUES (1)');
            $id = $this->insertIntent($winner, 'local');
            foreach (['locked', 'first', 'second'] as $nonce) {
                try {
                    $db->run(static function () use ($repository, $db, $handler, $nonce): void {
                        $db->connection()->insert('INSERT INTO public.test_local_effects VALUES (2)');
                        $repository->enqueue($handler, self::SUBJECT, 'local', ['semantic' => 42], ['nonce' => $nonce]);
                    });
                    self::fail('A losing local write committed.');
                } catch (DomainProblem $failure) {
                    self::assertSame('crm.command_in_progress', $failure->errorCode);
                    self::assertFalse($db->isActive());
                }
                if ($nonce === 'locked') {
                    $winner->commit();
                }
            }
            $result = $repository->enqueue($handler, self::SUBJECT, 'local', ['semantic' => 42], ['nonce' => 'third'],
                writeSubject: static fn () => self::fail('Replayed subject was inserted again.'));
            self::assertSame($id, $result['operation_id']);
            self::assertSame($id, $repository->replay($handler, 'local', ['semantic' => 42])['operation_id']);
        });
        self::assertSame([1], $this->admin->query('SELECT id FROM public.test_local_effects')->fetchAll(PDO::FETCH_COLUMN));
        self::assertSame(['first'], $this->admin->query("SELECT payload->>'nonce' FROM crm.operation_intents")->fetchAll(PDO::FETCH_COLUMN));
    }

    public function test_fair_dispatch_counts_issued_leases_and_parks_exhausted_reconciliation(): void
    {
        $first = $this->enqueue(self::COMPANY);
        self::assertSame($first, $this->process(self::COMPANY, 'lost-response'));
        $runtime = $this->connection('crm_core_runtime');
        $second = $this->insertIntent($runtime, 'new');
        $runtime->commit();
        $this->admin->exec("UPDATE crm.operation_intents SET available_at=clock_timestamp() WHERE state='uncertain'");
        self::assertSame($second, $this->process(self::COMPANY, 'unavailable'));
        self::assertSame('succeeded', $this->state($second));
        self::assertSame('uncertain', $this->state($first));
        $this->admin->exec("UPDATE crm.operation_intents SET available_at=clock_timestamp() WHERE state='uncertain'");
        self::assertSame($first, $this->process(self::COMPANY, 'retry-after'));
        $delay = $this->admin->query("SELECT extract(epoch FROM available_at - updated_at)::int FROM crm.operation_intents WHERE state='uncertain'")->fetchColumn();
        self::assertGreaterThanOrEqual(240, $delay);
        self::assertLessThanOrEqual(3600, $delay);
        $this->admin->exec("UPDATE crm.operation_intents SET available_at=clock_timestamp() WHERE state='uncertain'");
        self::assertSame('rolled-back', $this->process(self::COMPANY, 'projection-error'));
        $this->admin->exec("UPDATE crm.operation_intents SET lease_until=clock_timestamp() WHERE state='uncertain'");
        self::assertSame('', $this->process(self::COMPANY, 'reconcile'));
        $row = $this->admin->query("SELECT * FROM crm.operation_intents WHERE state='uncertain'")->fetch(PDO::FETCH_ASSOC);
        self::assertSame(3, $row['reconciliation_attempts']);
        self::assertSame('operation.manual_review', $row['error_code']);
        self::assertNotNull($row['parked_at']);
        self::assertNull($row['lease_token']);
        self::assertSame($first, $row['operation_id']);
        self::assertSame('same', $row['idem_key']);
    }

    private function connection(string $login = 'crm_core_worker'): PDO
    {
        $pdo = (new PostgresAdmin(self::liveValue('TEST_PGHOST'), self::liveValue('TEST_PGPORT'), $this->database, $login,
            self::liveValue('FLEXCRM_DB_PASSWORD_'.strtoupper($login))))->catalog()->pdo();
        $pdo->beginTransaction();
        $pdo->prepare(<<<'SQL'
            SELECT set_config('flexcrm.account_id',?,true), set_config('flexcrm.company_id',?,true), set_config('flexcrm.actor_id',?,true),
                set_config('flexcrm.visible_company_ids',?,true), set_config('flexcrm.company_mode','scoped',true)
            SQL)->execute([self::ACCOUNT, self::COMPANY, self::ACTOR, '{'.self::COMPANY.'}']);

        return $pdo;
    }

    private function state(string $id): string
    {
        $stmt = $this->admin->prepare('SELECT state FROM crm.operation_intents WHERE operation_id=?');
        $stmt->execute([$id]);

        return $stmt->fetchColumn();
    }

    public function test_local_projection_failure_yields_to_pending_and_oversized_retry_after_stops_automatic_dispatch(): void
    {
        $first = $this->enqueue(self::COMPANY);
        self::assertSame($first, $this->process(self::COMPANY, 'lost-response'));
        $runtime = $this->connection('crm_core_runtime');
        $second = $this->insertIntent($runtime, 'next');
        $runtime->commit();
        $this->admin->exec("UPDATE crm.operation_intents SET available_at=clock_timestamp() WHERE state='uncertain'");
        self::assertSame('rolled-back', $this->process(self::COMPANY, 'projection-handoff'));
        self::assertSame('uncertain', $this->state($first));
        self::assertSame('succeeded', $this->state($second));
        $this->admin->exec("UPDATE crm.operation_intents SET lease_until=clock_timestamp() WHERE state='uncertain'");
        self::assertSame($first, $this->process(self::COMPANY, 'oversized-delay'));
        self::assertSame('', $this->process(self::COMPANY, 'reconcile'));
        self::assertSame(1, $this->admin->query("SELECT count(*) FROM crm.operation_intents
            WHERE state='uncertain' AND error_code='operation.manual_review' AND parked_at IS NOT NULL")->fetchColumn());
    }

    public function test_known_absence_requires_fresh_authorization_and_the_original_operation_id(): void
    {
        $id = $this->enqueue(self::COMPANY);
        self::assertSame($id, $this->process(self::COMPANY, 'lost-response'));
        $this->admin->exec("UPDATE crm.operation_intents SET available_at=clock_timestamp() WHERE state='uncertain'");
        self::assertSame($id, $this->process(self::COMPANY, 'known-absence'));
        self::assertSame('succeeded', $this->state($id));
        self::assertSame(1, $this->admin->query('SELECT count(*) FROM crm.operation_intents')->fetchColumn());
    }

    public function test_monitor_runs_without_worker_ids_and_detects_missing_expired_or_rotated_assignments(): void
    {
        self::assertSame('monitored', $this->process(self::COMPANY, 'monitor'));
    }

    private function exerciseMonitor(Application $app, array $registry, string $key): string
    {
        putenv('FLEXCRM_WORKER_ACCOUNT_ID');
        putenv('FLEXCRM_WORKER_COMPANY_ID');
        $logger = new class extends AbstractLogger {
            public int $alerts = 0;

            public function log($level, string|Stringable $message, array $context = []): void
            {
                if ($level === 'alert') {
                    $this->alerts++;
                }
            }
        };
        $app->instance(LoggerInterface::class, $logger);
        $dispatcher = $app->make(CrmOperationIntentDispatcher::class);
        Kernel::registerSchedule($schedule = new Schedule(), $app);
        $events = array_values(array_filter($schedule->events(), static fn ($event) => $event->description === 'crm:operations:monitor'));
        self::assertCount(1, $events);
        self::assertSame('* * * * *', $events[0]->expression);
        $connections = $app['db']->getConnections();
        $events[0]->run($app);
        self::assertSame(2, $logger->alerts);
        self::assertSame($connections, $app['db']->getConnections());
        $dispatcher->dispatch(self::ACCOUNT, self::COMPANY);
        self::assertSame(1, $dispatcher->monitor());
        $dispatcher->dispatch(self::ACCOUNT, self::OTHER);
        self::assertSame(0, $dispatcher->monitor());
        $rotated = $registry;
        $rotated['workers'][0]['generation'] = str_repeat('a', 32);
        self::publishRegistry($rotated, $key);
        self::assertSame(1, $dispatcher->monitor());
        self::publishRegistry($registry, $key);
        Carbon::setTestNow(Carbon::now()->addSeconds(181));
        try {
            self::assertSame(2, $dispatcher->monitor());
        } finally {
            Carbon::setTestNow();
        }
        $dispatcher->dispatch(self::ACCOUNT, self::COMPANY);
        $dispatcher->dispatch(self::ACCOUNT, self::OTHER);
        self::assertSame(0, $dispatcher->monitor());
        self::publishRegistry(['workers' => []] + $registry, $key);
        self::assertSame(1, $dispatcher->monitor());
        putenv('FLEXCRM_OPERATION_REGISTRY='.json_encode($registry, JSON_THROW_ON_ERROR));
        try {
            $dispatcher->monitor();
            self::fail('Unsigned worker assignment accepted.');
        } catch (LogicException $error) {
            self::assertSame('Untrusted CRM operation registry.', $error->getMessage());
        }

        return 'monitored';
    }

    private static function publishRegistry(array $registry, string $key): void
    {
        $registry['signature'] = sodium_bin2base64(sodium_crypto_sign_detached(
            "crm-operation-workers/v1\0".(new JcsCanonicalizer())->canonicalizeValue($registry, zeroFloat: true), sodium_crypto_sign_secretkey($key),
        ), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        putenv('FLEXCRM_OPERATION_REGISTRY='.json_encode($registry, JSON_THROW_ON_ERROR));
    }

    private function process(string $company, string $mode = 'dispatch'): string
    {
        $process = new Process([PHP_BINARY, '-r', <<<'PHP'
            require 'tools/vendor/autoload.php';
            (new PHPUnit\TextUI\Configuration\Builder())->build(["phpunit", "--no-configuration"]);
            require 'packages/testing/tests/integration-bootstrap.php';
            require $argv[1];
            echo (new FlexCrm\Tests\CrmCore\Feature\Operations\CrmOperationIntentTest('worker'))->worker($argv[2], $argv[3], $argv[4]);
            PHP, __FILE__, $this->database, $company, $mode], dirname(__DIR__, 5));
        $process->mustRun();

        return trim($process->getOutput());
    }

    public function worker(string $database, string $company, string $mode): string
    {
        $this->database = $database;
        putenv('FLEXCRM_WORKER_ACCOUNT_ID='.self::ACCOUNT);
        putenv('FLEXCRM_WORKER_COMPANY_ID='.$company);
        putenv('FLEXCRM_OPERATION_ENQUEUE=0');
        $app = $this->runtime('crm_core_worker');
        $handler = new IntentTestHandler($app->make(ScopedDatabasePort::class), self::KIND, $mode);
        $app->instance(IntentTestHandler::class, $handler);
        $app->tag(IntentTestHandler::class, CrmOperationIntentHandler::class);
        $key = sodium_crypto_sign_keypair();
        $encode = static fn (string $bytes): string => sodium_bin2base64($bytes, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        $app['config']->set('database.tenant_route_keys', ['test' => $encode(sodium_crypto_sign_publickey($key))]);
        $registry = ['keyId' => 'test', 'expiresAt' => time() + 300, 'workers' => []];
        foreach ([self::COMPANY, self::OTHER] as $scope) {
            $registry['workers'][] = [
                'accountId' => self::ACCOUNT, 'companyId' => $scope, 'actorId' => self::ACTOR, 'activeRoleId' => self::ROLE,
                'activeRoleSlug' => 'auditor', 'orgEpoch' => '1', 'incarnation' => self::INCARNATION,
                'generation' => $mode === 'stale' ? str_repeat('0', 32) : self::GENERATION,
            ];
        }
        self::publishRegistry($registry, $key);
        if ($mode === 'monitor') {
            return $this->exerciseMonitor($app, $registry, $key);
        }
        Kernel::registerSchedule($schedule = new Schedule(), $app);
        foreach ($schedule->events() as $event) {
            if (str_starts_with((string) $event->description, 'crm:operations:dispatch:')) {
                try {
                    $event->run($app);
                } catch (LogicException $error) {
                    if ($error->getMessage() === 'CRM operation worker binding mismatch.') {
                        return 'denied';
                    }
                    if ($error->getMessage() === 'Projection interrupted.') {
                        return 'rolled-back';
                    }
                    throw $error;
                }

                return $handler->result;
            }
        }
        throw new RuntimeException('Missing operation scheduler.');
    }
}

final class IntentTestHandler implements CrmOperationIntentHandler
{
    public string $result = '';
    private ?string $failedProjection = null;
    private bool $submitAuthorized = false;

    public function __construct(private ScopedDatabasePort $db, private string $kind, private string $mode = '') {}

    public function kind(): string
    {
        return $this->kind;
    }

    public function maxReconciliationAttempts(): int
    {
        return 3;
    }

    public function authorize(ScopeContext $scope, string $actorId, string $subjectId, string $action): void
    {
        if (!$this->db->isActive() || $scope->actorId !== $actorId) {
            throw new LogicException('Invalid authorization context.');
        }
        $this->submitAuthorized = $action === 'submit';
    }

    public function reconcile(array $command, int $deadlineNs): ?array
    {
        if (in_array($this->mode, ['restore-absent', 'known-absence'], true)) {
            $this->submitAuthorized = false;
            $this->result = 'absent:'.$command['operation_id'];

            return null;
        }
        if (in_array($this->mode, ['retry-after', 'oversized-delay'], true)) {
            $this->result = $command['operation_id'];

            return ['state' => 'uncertain', 'retry_after_seconds' => $this->mode === 'retry-after' ? 240 : 86401];
        }
        if (in_array($this->mode, ['projection-error', 'projection-handoff'], true)) {
            $this->failedProjection = $command['operation_id'];
        } elseif ($this->mode !== 'reconcile') {
            throw new LogicException('Unexpected reconciliation.');
        }

        return $this->receipt($command, $deadlineNs);
    }

    public function submit(array $command, int $deadlineNs): array
    {
        if (!$this->submitAuthorized) {
            throw new LogicException('Submission requires fresh authorization.');
        }
        if ($this->mode === 'lost-response') {
            $this->result = $command['operation_id'];
            throw new RuntimeException('Lost response.');
        }
        if (!in_array($this->mode, ['dispatch', 'unavailable', 'projection-handoff', 'known-absence'], true)) {
            $this->result = 'unexpected-submit';
            throw new LogicException('Unexpected second submission.');
        }

        return $this->receipt($command, $deadlineNs);
    }

    private function receipt(array $command, int $deadlineNs): array
    {
        if ($this->db->isActive() || hrtime(true) >= $deadlineNs) {
            throw new LogicException('Invalid delivery context.');
        }

        return ['state' => 'succeeded', 'result_ref' => $command['subject_id'], 'receipt_digest' => $command['input_digest']];
    }

    public function project(array $command, array $outcome): void
    {
        if ($this->failedProjection === $command['operation_id']) {
            throw new LogicException('Projection interrupted.');
        }
        if (!$this->db->isActive()) {
            throw new LogicException('Projection requires the CAS transaction.');
        }
        $this->result = $command['operation_id'];
    }
}
