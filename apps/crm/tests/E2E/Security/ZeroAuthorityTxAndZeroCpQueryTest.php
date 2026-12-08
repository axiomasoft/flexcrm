<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\E2E\Security;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Runtime\PostgresIdentity;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Organization\Application\LocaleResolver;
use FlexCrm\Modules\Organization\Contracts\Data\OrgActorContext;
use FlexCrm\Tests\CrmCore\Feature\OrgStructure\ControlPlaneCountingPdo;
use FlexCrm\Tests\CrmCore\Feature\OrgStructure\ControlPlaneCountingStatement;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Connection;
use Illuminate\Database\Connectors\PostgresConnector;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Database\Events\TransactionBeginning;
use PDO;
use Pdo\Pgsql;
use PDOStatement;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\Group;
use Tenant\Contracts\Verification\RuntimeConnectionVerifier;
use Tenant\Data\Verification\BindingVerificationInput;
use Tenant\Data\Verification\VerifiedBinding;
use Throwable;
use WeakReference;

require_once __DIR__.'/SixStageSecurityMatrixE2eTest.php';
require_once dirname(__DIR__, 2).'/Feature/OrgStructure/ZeroControlPlaneQueryHotPathTest.php';

#[Group('pg-integration')]
#[Group('e2e')]
final class ZeroAuthorityTxAndZeroCpQueryTest extends SecurityHttpTestCase
{
    public function test_one_hundred_mixed_requests_keep_tx1_on_one_backend_and_control_plane_dark(): void
    {
        $this->startSecurity();
        $this->allowRoleAdministration();
        $this->warmEntitlement();
        $alternate = UuidV7::generate();
        $template = UuidV7::generate();
        $this->insertAccessRole($alternate, 'accountant', ['access.role.view' => [], 'org.company.view' => []]);
        $this->insertAccessRole($template, 'matrix_template', []);
        $this->admin->table('access.acc_roles')->where('id', $template)->update(['scope_ceiling' => 'company']);
        $this->assign($alternate);
        $control = $this->countingCentralPdo();
        $audit = new SecurityQueryAudit($this->database, $control);
        $verifier = $this->app->make(RuntimeConnectionVerifier::class);
        $this->app->instance(RuntimeConnectionVerifier::class, new SecurityAuditBindingVerifier($verifier, $audit));
        $this->app->instance('db.connector.pgsql', new SecurityAuditPostgresConnector($this->database, $audit));
        $this->app['events']->listen(ConnectionEstablished::class, $audit->connection(...));
        $this->app['events']->listen(TransactionBeginning::class, $audit->beginTransaction(...));
        foreach ($this->app['db']->getConnections() as $connection) {
            $audit->instrument($connection);
        }
        $this->app->make(ExceptionHandler::class)->reportable($audit->exception(...));

        $entitlementLatency = $authorityLatency = [];
        for ($round = 0; $round < 20; ++$round) {
            $proof = $this->activeProof();
            $admin = $proof->roleId === self::ROLE;
            $target = $admin ? $alternate : self::ROLE;
            $cases = [
                ['GET', '/api/v1/org/companies', [], 200],
                ['GET', self::ROLES, [], 200],
                ['GET', '/api/v1/access/explain?capability=access.role.view', [], 200],
                ['POST', self::ROLES.'/'.$template.'/clone', ['code' => 'hotpath_'.$round, 'name' => 'Hot path '.$round], $admin ? 201 : 403],
                ['POST', self::SWITCH, ['company_id' => self::COMPANY, 'role_id' => $target], 200],
            ];

            foreach ($cases as [$method, $uri, $body, $status]) {
                $audit->startRequest();
                $response = $this->requestAs($proof, $method, $uri, $body);
                $json = self::json($response, $status);
                self::assertStringNotContainsString('authority_transaction', (string) $response->getContent());
                if ($status === 403) {
                    self::assertSame('authorization_denied', $json['error_code']);
                }
                if ($uri === self::SWITCH) {
                    self::assertSame($target, $json['active_role_id']);
                }
                $audit->finishRequest();
            }
            $current = $this->activeProof();
            $this->inRole($current, function () use ($current, &$entitlementLatency, &$authorityLatency): void {
                $tariffs = $this->app->make(TariffGatePort::class);
                $authority = $this->app->make(AccessPipeline::class);
                $begin = hrtime(true);
                $entitlement = $tariffs->requireFeature(self::ACCOUNT, 'org.holding_mode', minimumEpoch: $current->policyEpoch);
                $entitlementLatency[] = hrtime(true) - $begin;
                self::assertSame($current->policyEpoch, $entitlement->policyEpoch);
                $begin = hrtime(true);
                $prepared = $authority->prepare('access.role.view', ['id']);
                $authorityLatency[] = hrtime(true) - $begin;
                self::assertSame($current->roleId, $prepared->activeRoleId);
                $locale = $this->app->make(LocaleResolver::class);
                self::assertSame('kk', $locale->resolve(new OrgActorContext(self::ACCOUNT, self::COMPANY, 'scoped', self::ACTOR, $current->roleId)));
            });
        }

        self::assertSame(100, $audit->requests);
        self::assertGreaterThanOrEqual(40, $audit->fencedRequests);
        self::assertSame(0, $audit->authorityErrors);
        self::assertSame(0, $audit->centralQueries);
        self::assertSame(0, $control->queries);
        $entitlementP95 = self::p95($entitlementLatency);
        $authorityP95 = self::p95($authorityLatency);
        fwrite(STDERR, json_encode(['requests' => $audit->requests, 'fenced_requests' => $audit->fencedRequests,
            'authority_transaction_errors' => $audit->authorityErrors, 'cp_hotpath_queries' => $audit->centralQueries,
            'entitlement_p95_ns' => $entitlementP95, 'active_role_and_fls_p95_ns' => $authorityP95], JSON_THROW_ON_ERROR)."\n");
        self::assertLessThanOrEqual(2_000_000, $entitlementP95, 'Stage 2 exceeds the combined Stage 1–2 budget.');
        self::assertLessThanOrEqual(4_000_000, $authorityP95, 'Stages 3–4 exceed their budget.');
    }

    /** @param non-empty-list<int> $samples */
    private static function p95(array $samples): int
    {
        sort($samples, SORT_NUMERIC);

        return $samples[intdiv(95 * count($samples) + 99, 100) - 1];
    }

    private function countingCentralPdo(): ControlPlaneCountingPdo
    {
        $central = $this->controlDatabase(ControlPlaneCountingPdo::class);
        $database = $central->getDatabaseName();
        $central->statement('GRANT CONNECT ON DATABASE "'.$database.'" TO cp_runtime');
        $pdo = new ControlPlaneCountingPdo("pgsql:host={$this->host};port={$this->port};dbname={$database};connect_timeout=5",
            'cp_runtime', self::liveValue('FLEXCRM_DB_PASSWORD_CP_RUNTIME'), [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_PERSISTENT => false, PDO::ATTR_EMULATE_PREPARES => false,
                \Pdo\Pgsql::ATTR_DISABLE_PREPARES => true,
            ]);
        PostgresIdentity::verify($pdo, $database, 'cp_runtime', restricted: true);
        $central->setPdo($pdo);
        $central->setReconnector(static fn () => self::fail('Control Plane reconnected on the tenant hot path.'));
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [ControlPlaneCountingStatement::class, [$pdo]]);
        $before = $pdo->queries;
        self::assertSame(1, (int) $central->scalar('SELECT 1'));
        self::assertSame($before + 1, $pdo->queries, 'The PDO observer must see live SQL.');
        $pdo->queries = 0;

        return $pdo;
    }
}

final class SecurityQueryAudit
{
    public int $requests = 0;
    public int $fencedRequests = 0;
    public int $centralQueries = 0;
    public int $authorityErrors = 0;
    private bool $active = false;
    private ?Pgsql $transaction = null;
    private bool $currentTransactionFenced = false;
    private bool $sawFence = false;
    /** @var array<int, true> */
    private array $transactionBackends = [];
    /** @var array<int, true> */
    private array $backends = [];

    public function __construct(private readonly string $tenantDatabase, private readonly PDO $central) {}

    public function instrumentPdo(Pgsql $pdo): void
    {
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [SecurityAuditStatement::class, [WeakReference::create($pdo), $this]]);
    }

    public function instrument(Connection $connection): void
    {
        $connection->beforeExecuting(function (string $sql, array $bind, Connection $db): void {
            if (in_array($db->getName(), ['central', 'control_plane', 'tenant_pg_catalog'], true) || $db->getRawPdo() === $this->central) {
                ++$this->centralQueries;
            }
        });
    }

    public function connection(ConnectionEstablished $event): void
    {
        $this->instrument($event->connection);
    }

    public function beginTransaction(TransactionBeginning $event): void
    {
        $db = $event->connection;
        if (!$this->active || $db->getDatabaseName() !== $this->tenantDatabase || $db->transactionLevel() !== 1) {
            return;
        }
        $pdo = $db->getRawPdo();
        Assert::assertInstanceOf(Pgsql::class, $pdo);
        if ($pdo === $this->transaction || !$this->transaction?->inTransaction()) {
            $this->observeTransaction($pdo);
        }
    }

    public function startRequest(): void
    {
        $this->active = true;
        $this->transaction = null;
        $this->currentTransactionFenced = false;
        $this->sawFence = false;
        $this->transactionBackends = [];
        $this->backends = [];
    }

    public function finishRequest(): void
    {
        ++$this->requests;
        if ($this->sawFence) {
            ++$this->fencedRequests;
            Assert::assertCount(1, $this->backends, 'Tx1 used more than one live tenant PostgreSQL backend.');
        }
        $this->active = false;
        $this->transaction = null;
    }

    public function exception(Throwable $error): void
    {
        do {
            if (str_contains($error->getMessage(), 'authority_transaction') || ($error instanceof DomainProblem && $error->errorCode === 'access.authority_in_open_transaction')) {
                ++$this->authorityErrors;

                return;
            }
        } while (($error = $error->getPrevious()) !== null);
    }

    public function tenantStatement(Pgsql $pdo, string $sql): void
    {
        if (!$this->active) {
            return;
        }
        if (!$this->transaction?->inTransaction()) {
            $this->observeTransaction($pdo->inTransaction() ? $pdo : null);
        }
        if ($this->transaction === null) {
            return;
        }

        $pid = $pdo->getPid();
        Assert::assertGreaterThan(0, $pid);
        $this->transactionBackends[$pid] = true;
        if (str_contains($sql, 'access.acc_epoch_fence') && str_contains(strtoupper($sql), 'FOR SHARE')) {
            Assert::assertSame($this->transaction, $pdo);
            $this->currentTransactionFenced = true;
            $this->sawFence = true;
        }
        if ($this->currentTransactionFenced) {
            $this->backends += $this->transactionBackends;
        }
    }

    private function observeTransaction(?Pgsql $pdo): void
    {
        $this->transaction = $pdo;
        $this->currentTransactionFenced = false;
        $this->transactionBackends = [];
    }
}

// The tenant facility creates its PDO directly, then passes it to the binding verifier.
final class SecurityAuditBindingVerifier implements RuntimeConnectionVerifier
{
    public function __construct(private readonly RuntimeConnectionVerifier $verifier, private readonly SecurityQueryAudit $audit) {}

    public function verify(BindingVerificationInput $input): VerifiedBinding
    {
        return $this->verifier->verify($input);
    }

    public function verifyConnection(BindingVerificationInput $input, object $connection): VerifiedBinding
    {
        Assert::assertInstanceOf(Pgsql::class, $connection);
        $this->audit->instrumentPdo($connection);

        return $this->verifier->verifyConnection($input, $connection);
    }
}

final class SecurityAuditPostgresConnector extends PostgresConnector
{
    public function __construct(private readonly string $tenantDatabase, private readonly SecurityQueryAudit $audit) {}

    public function createConnection($dsn, array $config, array $options): PDO
    {
        if ($config['database'] !== $this->tenantDatabase) {
            return parent::createConnection($dsn, $config, $options);
        }

        $pdo = new SecurityAuditPdo($dsn, $config['username'], $config['password'], $options);
        $pdo->audit = $this->audit;
        $this->audit->instrumentPdo($pdo);

        return $pdo;
    }
}

final class SecurityAuditPdo extends Pgsql
{
    public SecurityQueryAudit $audit;

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $this->audit->tenantStatement($this, $query);

        return parent::query($query, $fetchMode, ...$fetchModeArgs);
    }

    public function exec(string $statement): int|false
    {
        $this->audit->tenantStatement($this, $statement);

        return parent::exec($statement);
    }
}

final class SecurityAuditStatement extends PDOStatement
{
    /** @param WeakReference<Pgsql> $pdo */
    protected function __construct(private readonly WeakReference $pdo, private readonly SecurityQueryAudit $audit) {}

    public function execute(?array $params = null): bool
    {
        $pdo = $this->pdo->get();
        Assert::assertInstanceOf(Pgsql::class, $pdo);
        $this->audit->tenantStatement($pdo, $this->queryString);

        return parent::execute($params);
    }
}
