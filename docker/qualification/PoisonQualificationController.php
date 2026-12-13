<?php

declare(strict_types=1);

namespace FlexCrm\Qualification;

use FlexChassis\Runtime\Fpm\FpmChildHygieneGuard;
use FlexChassis\Runtime\Http\ContextRequestBoundaryMiddleware;
use Illuminate\Container\Container;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use PDO;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tenant\Composition\CompositionBuilder;
use Tenant\Contracts\Context\ContextResolver;
use Tenant\Contracts\Runtime\Facility;
use Tenant\Contracts\Runtime\FrameState;
use Tenant\Contracts\Runtime\ParticipantFactory;
use Tenant\Contracts\Runtime\PhaseContext;
use Tenant\Contracts\Runtime\RestoreContext;
use Tenant\Data\Composition\ParticipantDeclaration;
use Tenant\Data\Context\ContextState;
use Tenant\Data\Context\FacetBindings;
use Tenant\Data\Context\IsolationContext;
use Tenant\Data\Context\IsolationIdentity;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Context\ResolvedIsolation;
use Tenant\Data\Context\Selection;
use Tenant\Enums\IsolationMode;
use Tenant\Enums\ParticipantStage;
use Tenant\Data\Verification\BindingExpectation;
use Tenant\Exceptions\Context\ContextDenied;
use Tenant\Laravel\Http\ContextRequestBoundary;
use Tenant\Runtime\SafeTenantRuntime;
use Throwable;

/**
 * Qualification-only HTTP/FastCGI probe controller mounted EXCLUSIVELY in
 * `docker/qualification/fpm-qualification.Dockerfile` at `/__qual/fpm-probe`.
 *
 * NEVER copied into production `cell-slim` or `cell-files-heavy` images (E11.2 §4).
 *
 * Exercises the real upstream `axiomasoft/tenant` (`SafeTenantRuntime`,
 * `ContextRequestBoundary`, `ProcessBoundary::stop()`), `ContextRequestBoundaryMiddleware`,
 * and `FpmChildHygieneGuard` across all qualification modes:
 * - ok
 * - stream
 * - download
 * - tenant_error
 * - poison_before_headers
 * - poison_after_stream
 */
final class QualificationFaultState
{
    public bool $poisonRestoreArmed = false;

    public int $simulatedTxLevel = 0;

    public ?PDO $livePdo = null;
}

final class PoisonQualificationController
{
    public const string ROUTE_PATH = '/__qual/fpm-probe';

    private static bool $pgSchemaBootstrapped = false;

    /**
     * @var array<string, array{
     *   tenant_id: string,
     *   account_id: string,
     *   db_role: string,
     *   tenant_marker: string,
     *   resource_ref: string,
     *   incarnation: string,
     *   sentinel: array{id: string, owner: string, secret: string}
     * }>
     */
    private const array TENANTS = [
        'a' => [
            'tenant_id' => 'tenant-a',
            'account_id' => '0194f3a0-aaaa-7000-8000-00000000000a',
            'db_role' => 'crm_core_runtime_a',
            'tenant_marker' => 'marker-tenant-a-inc-1',
            'resource_ref' => 'pg:qual-tenant-a',
            'incarnation' => 'inc-tenant-a-0001',
            'sentinel' => [
                'id' => 'sentinel-a',
                'owner' => 'tenant-a',
                'secret' => 'canary-alpha-isolated-a',
            ],
        ],
        'b' => [
            'tenant_id' => 'tenant-b',
            'account_id' => '0194f3a0-bbbb-7000-8000-00000000000b',
            'db_role' => 'crm_core_runtime_b',
            'tenant_marker' => 'marker-tenant-b-inc-1',
            'resource_ref' => 'pg:qual-tenant-b',
            'incarnation' => 'inc-tenant-b-0001',
            'sentinel' => [
                'id' => 'sentinel-b',
                'owner' => 'tenant-b',
                'secret' => 'canary-beta-isolated-b',
            ],
        ],
    ];

    public static function handleFromGlobals(?string $stateDir = null): void
    {
        $request = Request::capture();
        $resolvedStateDir = $stateDir
            ?? self::envString('QUAL_STATE_DIR')
            ?? (sys_get_temp_dir().'/flexcrm-fpm-qual-state');

        if (!is_dir($resolvedStateDir)) {
            mkdir($resolvedStateDir, 0700, true);
        }

        (new self($resolvedStateDir))->dispatch($request);
    }

    public function __construct(private readonly string $stateDir) {}

    public function dispatch(Request $request): void
    {
        $path = $request->getPathInfo();
        if ($path !== self::ROUTE_PATH && $path !== '/' && !str_ends_with($path, self::ROUTE_PATH)) {
            (new JsonResponse(['error' => 'Not found'], 404))->send();

            return;
        }

        $rawTenant = $request->query('tenant');
        $rawMode = $request->query('mode');
        $headerTenant = $request->header('X-Qual-Tenant', 'a');
        $headerMode = $request->header('X-Qual-Mode', 'ok');
        $tenantKey = strtolower(trim(is_string($rawTenant) ? $rawTenant : (is_string($headerTenant) ? $headerTenant : 'a')));
        $mode = strtolower(trim(is_string($rawMode) ? $rawMode : (is_string($headerMode) ? $headerMode : 'ok')));

        $childPid = getmypid();
        if ($childPid === false) {
            throw new RuntimeException('Unable to read child PID.');
        }
        $masterPid = function_exists('posix_getppid') ? posix_getppid() : self::readParentPidFromProc($childPid);
        $procStartTime = self::readProcStartTime($childPid);
        $requestSeq = $this->incrementChildRequestSequence($childPid, $procStartTime);
        $effectiveMaxRequests = (int) (self::envString('FPM_EFFECTIVE_MAX_REQUESTS') ?? '1');

        $app = new Container();
        $faultBox = new QualificationFaultState();

        $trackedConnection = new class($faultBox) {
            public function __construct(private readonly QualificationFaultState $box) {}

            public function transactionLevel(): int
            {
                return $this->box->simulatedTxLevel;
            }

            /** @return array<int|string, mixed> */
            public function getConfig(string $key = ''): array
            {
                return $key === 'options' ? [PDO::ATTR_PERSISTENT => false] : [];
            }

            public function getRawPdo(): ?PDO
            {
                return $this->box->livePdo;
            }

            public function getRawReadPdo(): ?PDO
            {
                return null;
            }
        };

        $builder = new CompositionBuilder([
            'tenant' => [
                'version' => 1,
                'modes' => ['tenant', 'central'],
            ],
        ]);

        $builder->register(new ParticipantDeclaration(
            id: 'qual:tenant-guard',
            spiVersion: 1,
            stage: ParticipantStage::Resource,
            provides: [],
            requires: [],
            exclusiveSlots: ['qual:active-tenant'],
            before: [],
            after: [],
            replaces: null,
            factory: new class($app, $faultBox) implements ParticipantFactory {
                public function __construct(
                    private readonly Container $app,
                    private readonly QualificationFaultState $faultBox,
                ) {}

                public function create(): Facility
                {
                    return new class($this->app, $this->faultBox) implements Facility {
                        public function __construct(
                            private readonly Container $app,
                            private readonly QualificationFaultState $faultBox,
                        ) {}

                        public function prepare(PhaseContext $context, FrameState $state): void
                        {
                            $previous = $this->app->bound('qual.active_tenant')
                                ? $this->app->make('qual.active_tenant')
                                : null;
                            $state->put('previous', $previous);
                            $candidate = $context->candidate()->context;
                            $state->put('current', $candidate?->identity->id);
                        }

                        public function activate(PhaseContext $context, FrameState $state): void
                        {
                            $this->app->instance('qual.active_tenant', $state->get('current'));
                        }

                        public function restore(RestoreContext $context, FrameState $state): void
                        {
                            if ($this->faultBox->poisonRestoreArmed === true) {
                                throw new RuntimeException('Qualification host participant restore() poisoned before headers.');
                            }
                            $prev = $state->get('previous');
                            if ($prev === null) {
                                $this->app->forgetInstance('qual.active_tenant');
                            } else {
                                $this->app->instance('qual.active_tenant', $prev);
                            }
                        }

                        public function verify(RestoreContext $context, FrameState $state): void
                        {
                            $active = $this->app->bound('qual.active_tenant')
                                ? $this->app->make('qual.active_tenant')
                                : null;
                            if ($active !== $state->get('previous')) {
                                throw new RuntimeException('Active tenant frame leak detected during verify().');
                            }
                        }
                    };
                }
            },
        ));

        $resolver = new class implements ContextResolver {
            public function resolve(Selection $selection, Purpose $purpose): ResolvedIsolation
            {
                if ($selection->mode === IsolationMode::Central) {
                    return new ResolvedIsolation(ContextState::central(), new FacetBindings([]));
                }
                if ($selection->identity === null || $selection->expectedBinding === null) {
                    throw new ContextDenied();
                }

                return new ResolvedIsolation(
                    ContextState::active(new IsolationContext(
                        IsolationMode::Tenant,
                        $selection->identity,
                        $selection->expectedProfile,
                        $selection->expectedBinding,
                        $selection->extensions,
                    )),
                    new FacetBindings([]),
                );
            }
        };

        $runtime = new SafeTenantRuntime($resolver, $builder->compile());
        $select = static function () use ($tenantKey, $mode): Selection {
            if ($mode === 'tenant_error' || !isset(self::TENANTS[$tenantKey])) {
                throw new ContextDenied();
            }
            $spec = self::TENANTS[$tenantKey];

            return Selection::tenant(
                new IsolationIdentity('account', $spec['account_id']),
                new ProfileRef('tenant', 1),
                [],
                new BindingExpectation($spec['resource_ref'], $spec['incarnation'], '1'),
            );
        };

        $hygieneGuard = new FpmChildHygieneGuard($this->stateDir.'/tmp');
        $boundary = new ContextRequestBoundary($runtime, $app, $select);
        $middleware = new ContextRequestBoundaryMiddleware(
            boundary: $boundary,
            problemTypePrefix: 'urn:flexcrm:error:',
            hygieneGuard: $hygieneGuard,
            hygieneSnapshotProvider: static fn (): array => [
                'connections' => ['tenant' => $trackedConnection],
                'redis' => [],
                'hasUnscopedCache' => static fn (): bool => FpmChildHygieneGuard::detectUnscopedApcuEntries(),
            ],
        );

        $identityHeaders = [
            'X-Qual-Master-Pid' => (string) $masterPid,
            'X-Qual-Child-Pid' => (string) $childPid,
            'X-Qual-Proc-Start-Time' => (string) $procStartTime,
            'X-Qual-Request-Seq' => (string) $requestSeq,
            'X-Qual-Tenant-Id' => self::TENANTS[$tenantKey]['tenant_id'] ?? 'denied',
            'Cache-Control' => 'no-store',
        ];

        if ($mode === 'stream' || $mode === 'download') {
            $middleware->send($request, function () use (
                $tenantKey,
                $mode,
                $masterPid,
                $childPid,
                $procStartTime,
                $requestSeq,
                $identityHeaders,
                $faultBox,
            ): Response {
                $row = $this->readTenantRecord($tenantKey, $faultBox);
                if ($mode === 'download') {
                    $headers = $identityHeaders + [
                        'Content-Type' => 'application/octet-stream',
                        'Content-Disposition' => sprintf('attachment; filename="%s-report.txt"', $row['tenant_id']),
                        'Cache-Control' => 'private, no-store',
                        'X-Content-Type-Options' => 'nosniff',
                    ];

                    return new StreamedResponse(static function () use ($row, $masterPid, $childPid, $procStartTime, $requestSeq): void {
                        echo sprintf(
                            "DOWNLOAD tenant=%s account=%s role=%s marker=%s sentinel=%s master=%d child=%d start=%d seq=%d\n",
                            $row['tenant_id'],
                            $row['account_id'],
                            $row['db_role'],
                            $row['tenant_marker'],
                            $row['sentinel']['secret'],
                            $masterPid,
                            $childPid,
                            $procStartTime,
                            $requestSeq,
                        );
                        flush();
                    }, 200, $headers);
                }

                $headers = $identityHeaders + ['Content-Type' => 'application/x-ndjson'];

                return new StreamedResponse(static function () use ($row, $masterPid, $childPid, $procStartTime, $requestSeq): void {
                    echo json_encode([
                        'chunk' => 1,
                        'master_pid' => $masterPid,
                        'child_pid' => $childPid,
                        'proc_start_time' => $procStartTime,
                        'request_seq' => $requestSeq,
                        'tenant_id' => $row['tenant_id'],
                        'db_role' => $row['db_role'],
                        'tenant_marker' => $row['tenant_marker'],
                    ], JSON_THROW_ON_ERROR)."\n";
                    flush();
                    echo json_encode([
                        'chunk' => 2,
                        'tenant_id' => $row['tenant_id'],
                        'sentinel' => $row['sentinel'],
                    ], JSON_THROW_ON_ERROR)."\n";
                    flush();
                }, 200, $headers);
            });

            return;
        }

        if ($mode === 'poison_after_stream') {
            $this->appendJsonLine($this->stateDir.'/poison-events.ndjson', [
                'event' => 'poison_after_stream',
                'master_pid' => $masterPid,
                'child_pid' => $childPid,
                'proc_start_time' => $procStartTime,
                'tenant_id' => self::TENANTS[$tenantKey]['tenant_id'] ?? $tenantKey,
                'request_seq' => $requestSeq,
            ]);

            $stateDir = $this->stateDir;
            $middleware->send(
                $request,
                function () use ($tenantKey, $masterPid, $childPid, $procStartTime, $requestSeq, $identityHeaders, $faultBox, $stateDir): Response {
                    $row = $this->readTenantRecord($tenantKey, $faultBox);
                    $headers = $identityHeaders + ['Content-Type' => 'application/x-ndjson'];

                    return new StreamedResponse(static function () use ($row, $masterPid, $childPid, $procStartTime, $requestSeq, $stateDir): void {
                        echo json_encode([
                            'chunk' => 'stream_before_poison',
                            'master_pid' => $masterPid,
                            'child_pid' => $childPid,
                            'proc_start_time' => $procStartTime,
                            'request_seq' => $requestSeq,
                            'tenant_id' => $row['tenant_id'],
                            'sentinel' => $row['sentinel'],
                        ], JSON_THROW_ON_ERROR)."\n";
                        flush();
                        file_put_contents(
                            $stateDir.'/stream-poison-headers.json',
                            json_encode([
                                'child_pid' => $childPid,
                                'proc_start_time' => $procStartTime,
                                'headers_sent' => headers_sent(),
                            ], JSON_THROW_ON_ERROR),
                        );
                    }, 200, $headers);
                },
                static function () use ($faultBox): void {
                    // Induce post-stream cleanup TX leak -> FpmChildHygieneGuard throws ChildHygienePoisonException
                    // -> ContextRequestBoundaryMiddleware routes to ProcessBoundary::stop() (SIGKILL).
                    if ($faultBox->livePdo instanceof PDO) {
                        $faultBox->livePdo->beginTransaction();
                    }
                    $faultBox->simulatedTxLevel = 1;
                },
            );

            // UNREACHABLE when ProcessBoundary::stop() terminates the FPM child via SIGKILL.
            $this->recordForbiddenPostPoisonEffect('poison_after_stream', $childPid, $procStartTime, $faultBox);

            return;
        }

        if ($mode === 'poison_before_headers') {
            $this->appendJsonLine($this->stateDir.'/poison-events.ndjson', [
                'event' => 'poison_before_headers',
                'master_pid' => $masterPid,
                'child_pid' => $childPid,
                'proc_start_time' => $procStartTime,
                'tenant_id' => self::TENANTS[$tenantKey]['tenant_id'] ?? $tenantKey,
                'request_seq' => $requestSeq,
            ]);

            $response = $middleware->handle($request, static function () use ($faultBox): Response {
                // Arm host participant restore() failure BEFORE any headers are sent.
                $faultBox->poisonRestoreArmed = true;

                return new JsonResponse(['unexpected' => 'must_never_be_sent'], 200);
            });

            // UNREACHABLE when ProcessBoundary::stop() terminates the FPM child via SIGKILL.
            $this->recordForbiddenPostPoisonEffect('poison_before_headers', $childPid, $procStartTime, $faultBox);
            $response->send();

            return;
        }

        // Standard modes: `ok` and `tenant_error`
        $response = $middleware->handle($request, function () use (
            $tenantKey,
            $masterPid,
            $childPid,
            $procStartTime,
            $requestSeq,
            $effectiveMaxRequests,
            $app,
            $hygieneGuard,
            $faultBox,
        ): Response {
            $row = $this->readTenantRecord($tenantKey, $faultBox);
            $activeTenantInFrame = $app->bound('qual.active_tenant') ? $app->make('qual.active_tenant') : null;
            if ($activeTenantInFrame !== $row['account_id']) {
                throw new RuntimeException('Active tenant frame binding mismatch.');
            }

            // Write an ephemeral per-request canary inside requestTmpDir to verify automatic cleanup.
            $reqTmp = $hygieneGuard->requestTmpDir();
            file_put_contents($reqTmp.'/canary.txt', $row['sentinel']['secret']);

            return new JsonResponse([
                'ok' => true,
                'master_pid' => $masterPid,
                'child_pid' => $childPid,
                'proc_start_time' => $procStartTime,
                'tenant_id' => $row['tenant_id'],
                'account_id' => $row['account_id'],
                'db_role' => $row['db_role'],
                'tenant_marker' => $row['tenant_marker'],
                'request_seq' => $requestSeq,
                'sentinel' => $row['sentinel'],
                'effective_pm_max_requests' => $effectiveMaxRequests,
                'sapi' => PHP_SAPI,
                'host_primitive' => PHP_SAPI.':posix_kill(SIGKILL)',
                'rss_kib' => self::readProcessRssKib($childPid),
            ], 200);
        });

        foreach ($identityHeaders as $headerName => $headerVal) {
            $response->headers->set($headerName, $headerVal);
        }
        $response->send();
    }

    /**
     * Idempotently bootstraps qualification tables, distinct NOLOGIN per-tenant roles
     * (`crm_core_runtime_a` / `crm_core_runtime_b`) granted to the active PG user,
     * table privileges, and tenant A/B seed rows inside a short transactional lock.
     */
    public static function bootstrapPostgresSchema(PDO $pdo, bool $truncatePostPoisonEffects = false): void
    {
        $pdo->beginTransaction();
        try {
            $pdo->exec('SELECT pg_advisory_xact_lock(7112001)');
            $pdo->exec(
                'CREATE TABLE IF NOT EXISTS qual_tenants ('
                .'tenant_id TEXT PRIMARY KEY, account_id TEXT NOT NULL, tenant_marker TEXT NOT NULL, '
                .'sentinel_id TEXT NOT NULL, sentinel_secret TEXT NOT NULL)',
            );
            $pdo->exec(
                'CREATE TABLE IF NOT EXISTS qual_post_poison_effects ('
                .'id BIGSERIAL PRIMARY KEY, event TEXT NOT NULL, child_pid INTEGER NOT NULL, proc_start_time BIGINT NOT NULL)',
            );
            $pdo->exec(<<<'SQL'
                DO $qual_init$
                BEGIN
                    IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'crm_core_runtime_a') THEN
                        BEGIN
                            CREATE ROLE crm_core_runtime_a NOLOGIN;
                        EXCEPTION WHEN duplicate_object THEN
                            NULL;
                        END;
                    END IF;
                    IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'crm_core_runtime_b') THEN
                        BEGIN
                            CREATE ROLE crm_core_runtime_b NOLOGIN;
                        EXCEPTION WHEN duplicate_object THEN
                            NULL;
                        END;
                    END IF;
                    EXECUTE format('GRANT crm_core_runtime_a TO %I', current_user);
                    EXECUTE format('GRANT crm_core_runtime_b TO %I', current_user);
                END
                $qual_init$;
                SQL);
            $pdo->exec('GRANT USAGE ON SCHEMA public TO crm_core_runtime_a, crm_core_runtime_b');
            $pdo->exec('GRANT SELECT ON TABLE qual_tenants TO crm_core_runtime_a, crm_core_runtime_b');
            $pdo->exec('GRANT INSERT, SELECT ON TABLE qual_post_poison_effects TO crm_core_runtime_a, crm_core_runtime_b');
            $pdo->exec('GRANT USAGE, SELECT ON SEQUENCE qual_post_poison_effects_id_seq TO crm_core_runtime_a, crm_core_runtime_b');

            if ($truncatePostPoisonEffects) {
                $pdo->exec('TRUNCATE TABLE qual_post_poison_effects');
            }

            $stmt = $pdo->prepare(
                'INSERT INTO qual_tenants(tenant_id, account_id, tenant_marker, sentinel_id, sentinel_secret) '
                .'VALUES (:tid, :acc, :m, :sid, :sec) '
                .'ON CONFLICT (tenant_id) DO UPDATE SET account_id = EXCLUDED.account_id, '
                .'tenant_marker = EXCLUDED.tenant_marker, sentinel_id = EXCLUDED.sentinel_id, sentinel_secret = EXCLUDED.sentinel_secret',
            );
            foreach (self::TENANTS as $spec) {
                $stmt->execute([
                    ':tid' => $spec['tenant_id'],
                    ':acc' => $spec['account_id'],
                    ':m' => $spec['tenant_marker'],
                    ':sid' => $spec['sentinel']['id'],
                    ':sec' => $spec['sentinel']['secret'],
                ]);
            }

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * @return array{
     *   tenant_id: string,
     *   account_id: string,
     *   db_role: string,
     *   tenant_marker: string,
     *   sentinel: array{id: string, owner: string, secret: string}
     * }
     */
    private function readTenantRecord(string $tenantKey, QualificationFaultState $faultBox): array
    {
        if (!isset(self::TENANTS[$tenantKey])) {
            throw new ContextDenied();
        }
        $spec = self::TENANTS[$tenantKey];

        $pgDsn = self::envString('QUAL_PG_DSN') ?? self::envString('FLEXCRM_TEST_PG_DSN');
        if ($pgDsn !== null) {
            $pdo = new PDO(
                $pgDsn,
                self::envString('QUAL_PG_USER') ?? self::envString('FLEXCRM_TEST_PG_USER'),
                self::envString('QUAL_PG_PASSWORD') ?? self::envString('FLEXCRM_TEST_PG_PASSWORD'),
                [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_PERSISTENT => false,
                    PDO::ATTR_EMULATE_PREPARES => false,
                ],
            );
            $faultBox->livePdo = $pdo;

            if (!self::$pgSchemaBootstrapped) {
                self::bootstrapPostgresSchema($pdo, truncatePostPoisonEffects: false);
                self::$pgSchemaBootstrapped = true;
            }

            $role = $spec['db_role'];
            if (!in_array($role, ['crm_core_runtime_a', 'crm_core_runtime_b'], true)) {
                throw new ContextDenied();
            }

            $pdo->beginTransaction();
            try {
                // Bind distinct per-tenant PG role and transactional LOCAL account GUC,
                // then commit so inTransaction() returns to false for clean requests.
                $pdo->exec('SET LOCAL ROLE '.$role);
                $gucStmt = $pdo->prepare("SELECT set_config('flexcrm.account_id', :acc, true)");
                $gucStmt->execute([':acc' => $spec['account_id']]);

                $stmt = $pdo->prepare(
                    'SELECT tenant_id, account_id, tenant_marker, sentinel_id, sentinel_secret, current_user AS db_role '
                    .'FROM qual_tenants WHERE tenant_id = :tid AND account_id = current_setting(\'flexcrm.account_id\', true)',
                );
                $stmt->execute([':tid' => $spec['tenant_id']]);
                /** @var array<string, mixed>|false $row */
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }

            if (!is_array($row)) {
                throw new ContextDenied();
            }

            return [
                'tenant_id' => (string) $row['tenant_id'],
                'account_id' => (string) $row['account_id'],
                'db_role' => (string) $row['db_role'],
                'tenant_marker' => (string) $row['tenant_marker'],
                'sentinel' => [
                    'id' => (string) $row['sentinel_id'],
                    'owner' => (string) $row['tenant_id'],
                    'secret' => (string) $row['sentinel_secret'],
                ],
            ];
        }

        $dbFile = $this->stateDir.'/db/tenant-'.$tenantKey.'.json';
        if (is_file($dbFile)) {
            $decoded = json_decode((string) file_get_contents($dbFile), true);
            if (is_array($decoded) && is_array($decoded['sentinel'] ?? null)) {
                return [
                    'tenant_id' => (string) $decoded['tenant_id'],
                    'account_id' => (string) $decoded['account_id'],
                    'db_role' => (string) $decoded['db_role'],
                    'tenant_marker' => (string) $decoded['tenant_marker'],
                    'sentinel' => [
                        'id' => (string) $decoded['sentinel']['id'],
                        'owner' => (string) $decoded['sentinel']['owner'],
                        'secret' => (string) $decoded['sentinel']['secret'],
                    ],
                ];
            }
        }

        return [
            'tenant_id' => $spec['tenant_id'],
            'account_id' => $spec['account_id'],
            'db_role' => $spec['db_role'],
            'tenant_marker' => $spec['tenant_marker'],
            'sentinel' => $spec['sentinel'],
        ];
    }

    private function recordForbiddenPostPoisonEffect(string $event, int $childPid, int $procStartTime, QualificationFaultState $faultBox): void
    {
        $this->appendJsonLine($this->stateDir.'/post-poison-effects.ndjson', [
            'event' => $event,
            'child_pid' => $childPid,
            'proc_start_time' => $procStartTime,
            'forbidden' => true,
        ]);

        if ($faultBox->livePdo instanceof PDO) {
            $stmt = $faultBox->livePdo->prepare(
                'INSERT INTO qual_post_poison_effects(event, child_pid, proc_start_time) VALUES (:ev, :pid, :st)',
            );
            $stmt->execute([':ev' => $event, ':pid' => $childPid, ':st' => $procStartTime]);
        }
    }

    private function incrementChildRequestSequence(int $childPid, int $procStartTime): int
    {
        $seqDir = $this->stateDir.'/seq';
        if (!is_dir($seqDir)) {
            @mkdir($seqDir, 0700, true);
        }
        $file = sprintf('%s/child-%d-%d.seq', $seqDir, $childPid, $procStartTime);
        $fp = fopen($file, 'c+');
        if ($fp === false) {
            return 1;
        }
        try {
            if (!flock($fp, LOCK_EX)) {
                return 1;
            }
            $raw = stream_get_contents($fp);
            $next = (is_string($raw) && trim($raw) !== '' ? (int) trim($raw) : 0) + 1;
            rewind($fp);
            ftruncate($fp, 0);
            fwrite($fp, (string) $next);
            fflush($fp);
            flock($fp, LOCK_UN);

            return $next;
        } finally {
            fclose($fp);
        }
    }

    /** @param array<string, mixed> $payload */
    private function appendJsonLine(string $path, array $payload): void
    {
        file_put_contents(
            $path,
            json_encode($payload, JSON_THROW_ON_ERROR)."\n",
            FILE_APPEND | LOCK_EX,
        );
    }

    public static function readProcStartTime(int $pid): int
    {
        $stat = @file_get_contents("/proc/{$pid}/stat");
        if (!is_string($stat)) {
            throw new RuntimeException("Unable to read /proc/{$pid}/stat.");
        }
        $rparen = strrpos($stat, ')');
        if ($rparen === false) {
            throw new RuntimeException("Malformed /proc/{$pid}/stat.");
        }
        $fields = preg_split('/\s+/', trim(substr($stat, $rparen + 1)));
        if (!is_array($fields) || !isset($fields[19])) {
            throw new RuntimeException("Missing field 22 (starttime) in /proc/{$pid}/stat.");
        }

        return (int) $fields[19];
    }

    private static function readParentPidFromProc(int $pid): int
    {
        $stat = @file_get_contents("/proc/{$pid}/stat");
        if (!is_string($stat)) {
            return 0;
        }
        $rparen = strrpos($stat, ')');
        if ($rparen === false) {
            return 0;
        }
        $fields = preg_split('/\s+/', trim(substr($stat, $rparen + 1)));

        return is_array($fields) && isset($fields[1]) ? (int) $fields[1] : 0;
    }

    private static function readProcessRssKib(int $pid): int
    {
        $status = @file_get_contents("/proc/{$pid}/status");
        if (is_string($status) && preg_match('/^VmRSS:\s+(\d+)\s+kB/m', $status, $m) === 1) {
            return (int) $m[1];
        }

        return (int) round(memory_get_usage(true) / 1024);
    }

    private static function envString(string $key): ?string
    {
        $val = getenv($key);

        return is_string($val) && trim($val) !== '' ? trim($val) : null;
    }
}
