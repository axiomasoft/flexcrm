<?php

declare(strict_types=1);

namespace FlexChassis\Runtime\Tests;

use FlexChassis\Runtime\ConnectionHygiene;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Runtime\QueueContextBoundary;
use FlexChassis\Runtime\QueueRegistry;
use FlexChassis\Runtime\Tenancy\CellTenantBinding;
use FlexChassis\Runtime\Tenancy\CellTenantRuntimeFactory;
use FlexChassis\Runtime\Tenancy\QueueBoundaryFactory;
use Illuminate\Container\Container;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Request;
use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Tenant\Data\Context\ExtensionRef;
use Tenant\Data\Context\IsolationIdentity;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Context\Selection;
use Tenant\Data\Verification\BindingExpectation;
use Tenant\Enums\ContextKind;
use Tenant\Exceptions\Context\ContextDenied;
use Tenant\Exceptions\Context\ContextUnavailable;
use Tenant\Exceptions\Context\UnsupportedExtension;
use Tenant\Exceptions\Verification\BindingMismatch;
use Tenant\Exceptions\Verification\StaleIncarnation;
use Tenant\Exceptions\Verification\StaleRoute;

final class CellTenantRuntimeFactoryAssignmentTest extends TestCase
{
    private const string ACCOUNT_A = '0194f3a0-0001-7000-8000-00000000000a';
    private const string ACCOUNT_B = '0194f3a0-0001-7000-8000-00000000000b';
    private const string COMPANY_A = '0194f3a0-0002-7000-8000-00000000000a';
    private const string COMPANY_B = '0194f3a0-0002-7000-8000-00000000000b';
    private const string ORG_A = 'org_alpha';
    private const string ORG_B = 'org_beta';
    private const string GEN_A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string GEN_B = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const string GEN_OLD = 'cccccccccccccccccccccccccccccccc';

    /** @var array<string, int> */
    private const array BASE_VERSIONS = [
        'binding_version' => 12,
        'placement_epoch' => 4,
        'policy_epoch' => 6,
        'staff_epoch' => 9,
    ];

    private string $directory;
    private string $sqlitePath;
    private ConnectionHygiene $hygiene;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/c05-assignment-'.bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
        file_put_contents($this->directory.'/queue-hmac.json', json_encode([
            'active' => 'current',
            'keys' => ['current' => base64_encode(str_repeat('k', 32))],
        ], JSON_THROW_ON_ERROR));
        $this->sqlitePath = $this->directory.'/i4.sqlite';
        $pdo = $this->openSqlite($this->sqlitePath);
        $pdo->exec('CREATE TABLE outcomes (operation_key TEXT PRIMARY KEY, status TEXT NOT NULL, job_type TEXT NOT NULL, scope TEXT NOT NULL, command_fingerprint TEXT NOT NULL, result_json TEXT)');
        $pdo->exec('CREATE TABLE effects (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant TEXT NOT NULL, org_id TEXT NOT NULL, op_key TEXT NOT NULL, amount INTEGER NOT NULL)');

        $db = $this->createStub(DatabaseManager::class);
        $db->method('getConnections')->willReturn([]);
        $this->hygiene = new ConnectionHygiene($db);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory.'/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->directory);
    }

    /**
     * C05: Separate Flex account UUID and Paritone org_ identifier; mutate one field at a time and verify
     * rejection reason, zero writes, happy path, and retry after refresh.
     */
    public function testAccountAndOrgSeparationAndSingleFieldMutationMatrix(): void
    {
        // orgLinkExtension rejects non-org_ prefixes (no string prefix substitution allowed).
        foreach ([self::ACCOUNT_A, 'ten_alpha', 'pac_alpha', 'acc_alpha', ''] as $invalidOrg) {
            try {
                CellTenantRuntimeFactory::orgLinkExtension($invalidOrg, '12');
                self::fail("Invalid org id {$invalidOrg} must be rejected.");
            } catch (InvalidArgumentException) {
            }
        }

        $bindingA = new CellTenantBinding(self::ACCOUNT_A, 'inc-1', 'pg:A', self::GEN_A);
        $now = 1_700_000_000;
        /** @var ?array<string, mixed> $assignment */
        $assignment = [
            'account_id' => self::ACCOUNT_A,
            'org_id' => self::ORG_A,
            'company_id' => self::COMPANY_A,
            'binding_version' => '12',
            'resource_ref' => 'pg:A',
            'incarnation' => 'inc-1',
            'recovery_generation' => self::GEN_A,
            'valid_until' => $now + 300,
        ];
        $deployed = $bindingA;

        $runtime = CellTenantRuntimeFactory::buildRuntime(
            static function () use (&$deployed): ?CellTenantBinding {
                return $deployed;
            },
            assignmentResolver: static function () use (&$assignment): ?array {
                return $assignment;
            },
            unixSeconds: static function () use (&$now): int {
                return $now;
            },
        );

        $validSelection = CellTenantRuntimeFactory::withOrgLink(
            $bindingA->toSelection(),
            self::ORG_A,
            '12',
            self::COMPANY_A,
        );

        // Happy path.
        $entered = 0;
        $runtime->run($validSelection, new Purpose('tenant:http'), static function () use (&$entered): void {
            $entered++;
        });
        self::assertSame(1, $entered);
        self::assertSame(ContextKind::Missing, $runtime->current()->kind);

        // Single-field mutations on Selection.
        $selectionCases = [
            'org_namespace_instead_of_account' => [
                Selection::tenant(
                    new IsolationIdentity('org', self::ORG_A),
                    new ProfileRef(CellTenantBinding::DEFAULT_PROFILE, 1),
                    [],
                    new BindingExpectation('pg:A', 'inc-1', self::GEN_A),
                ),
                ContextDenied::class,
            ],
            'org_id_stuffed_into_account_namespace' => [
                Selection::tenant(
                    new IsolationIdentity('account', self::ORG_A),
                    new ProfileRef(CellTenantBinding::DEFAULT_PROFILE, 1),
                    [],
                    new BindingExpectation('pg:A', 'inc-1', self::GEN_A),
                ),
                ContextDenied::class,
            ],
            'wrong_account_id' => [
                CellTenantRuntimeFactory::withOrgLink(
                    (new CellTenantBinding(self::ACCOUNT_B, 'inc-1', 'pg:A', self::GEN_A))->toSelection(),
                    self::ORG_A,
                    '12',
                    self::COMPANY_A,
                ),
                ContextDenied::class,
            ],
            'stale_resource_ref' => [
                CellTenantRuntimeFactory::withOrgLink(
                    (new CellTenantBinding(self::ACCOUNT_A, 'inc-1', 'pg:A-old', self::GEN_A))->toSelection(),
                    self::ORG_A,
                    '12',
                    self::COMPANY_A,
                ),
                StaleIncarnation::class,
            ],
            'stale_incarnation' => [
                CellTenantRuntimeFactory::withOrgLink(
                    (new CellTenantBinding(self::ACCOUNT_A, 'inc-0', 'pg:A', self::GEN_A))->toSelection(),
                    self::ORG_A,
                    '12',
                    self::COMPANY_A,
                ),
                StaleIncarnation::class,
            ],
            'stale_recovery_generation' => [
                CellTenantRuntimeFactory::withOrgLink(
                    (new CellTenantBinding(self::ACCOUNT_A, 'inc-1', 'pg:A', self::GEN_OLD))->toSelection(),
                    self::ORG_A,
                    '12',
                    self::COMPANY_A,
                ),
                StaleRoute::class,
            ],
            'wrong_org_id' => [
                CellTenantRuntimeFactory::withOrgLink(
                    $bindingA->toSelection(),
                    self::ORG_B,
                    '12',
                    self::COMPANY_A,
                ),
                ContextDenied::class,
            ],
            'stale_binding_version' => [
                CellTenantRuntimeFactory::withOrgLink(
                    $bindingA->toSelection(),
                    self::ORG_A,
                    '11',
                    self::COMPANY_A,
                ),
                StaleRoute::class,
            ],
            'wrong_company_id' => [
                CellTenantRuntimeFactory::withOrgLink(
                    $bindingA->toSelection(),
                    self::ORG_A,
                    '12',
                    self::COMPANY_B,
                ),
                ContextDenied::class,
            ],
        ];

        foreach ($selectionCases as $label => [$mutatedSelection, $expectedException]) {
            $writes = 0;
            try {
                $runtime->run($mutatedSelection, new Purpose('tenant:queue'), static function () use (&$writes): void {
                    $writes++;
                });
                self::fail("Case {$label} must be rejected.");
            } catch (\Throwable $e) {
                self::assertInstanceOf($expectedException, $e, "Unexpected exception for {$label}: ".$e::class);
            }
            self::assertSame(0, $writes, "Zero writes for {$label}");
            self::assertSame(ContextKind::Missing, $runtime->current()->kind);
        }

        // Single-field mutations on current assignment state (revoked, ambiguous, expired, unavailable, malformed flags, validity window).
        $assignmentMutations = [
            'assignment_unavailable' => [null, ContextUnavailable::class],
            'assignment_revoked' => [array_merge($assignment, ['revoked' => true]), ContextDenied::class],
            'assignment_revoked_int_1' => [array_merge($assignment, ['revoked' => 1]), ContextDenied::class],
            'assignment_revoked_str_true' => [array_merge($assignment, ['revoked' => 'true']), ContextDenied::class],
            'assignment_revoked_null' => [array_merge($assignment, ['revoked' => null]), ContextDenied::class],
            'assignment_inactive' => [array_merge($assignment, ['active' => false]), ContextDenied::class],
            'assignment_active_int_0' => [array_merge($assignment, ['active' => 0]), ContextDenied::class],
            'assignment_active_str_false' => [array_merge($assignment, ['active' => 'false']), ContextDenied::class],
            'assignment_active_null' => [array_merge($assignment, ['active' => null]), ContextDenied::class],
            'assignment_ambiguous' => [array_merge($assignment, ['ambiguous' => true]), ContextDenied::class],
            'assignment_ambiguous_int_1' => [array_merge($assignment, ['ambiguous' => 1]), ContextDenied::class],
            'assignment_ambiguous_str_true' => [array_merge($assignment, ['ambiguous' => 'true']), ContextDenied::class],
            'assignment_ambiguous_null' => [array_merge($assignment, ['ambiguous' => null]), ContextDenied::class],
            'assignment_not_yet_valid' => [array_merge($assignment, ['valid_from' => $now + 1]), ContextDenied::class],
            'assignment_valid_from_non_int' => [array_merge($assignment, ['valid_from' => (string) $now]), ContextDenied::class],
            'assignment_expired' => [array_merge($assignment, ['valid_until' => $now]), ContextDenied::class],
            'assignment_valid_until_non_int' => [array_merge($assignment, ['valid_until' => (string) ($now + 300)]), ContextDenied::class],
        ];

        $baseAssignment = $assignment;
        foreach ($assignmentMutations as $label => [$mutatedAssignment, $expectedException]) {
            $assignment = $mutatedAssignment;
            $writes = 0;
            try {
                $runtime->run($validSelection, new Purpose('tenant:http'), static function () use (&$writes): void {
                    $writes++;
                });
                self::fail("Assignment mutation {$label} must be rejected.");
            } catch (\Throwable $e) {
                self::assertInstanceOf($expectedException, $e, "Unexpected exception for {$label}: ".$e::class);
            }
            self::assertSame(0, $writes, "Zero writes for {$label}");
            self::assertSame(ContextKind::Missing, $runtime->current()->kind);
        }

        // Exact validity boundaries (valid_from === now, valid_until === now + 1, explicit clean booleans) succeed.
        $assignment = array_merge($baseAssignment, [
            'revoked' => false,
            'active' => true,
            'ambiguous' => false,
            'valid_from' => $now,
            'valid_until' => $now + 1,
        ]);
        $runtime->run($validSelection, new Purpose('tenant:http'), static function () use (&$entered): void {
            $entered++;
        });
        self::assertSame(2, $entered);

        // Retry after refusal with refreshed assignment version 13 succeeds.
        $assignment = array_merge($baseAssignment, ['binding_version' => '13']);
        $refreshedSelection = CellTenantRuntimeFactory::withOrgLink(
            $bindingA->toSelection(),
            self::ORG_A,
            '13',
            self::COMPANY_A,
        );
        $runtime->run($refreshedSelection, new Purpose('tenant:http'), static function () use (&$entered): void {
            $entered++;
        });
        self::assertSame(3, $entered);
        self::assertSame(ContextKind::Missing, $runtime->current()->kind);

        // Malformed extension references (optional, wrong version, unknown key, duplicate) are rejected fail-closed.
        $assignment = $baseAssignment;
        $malformedSelections = [
            'optional_org_link' => [
                Selection::tenant(
                    $bindingA->toSelection()->identity,
                    $bindingA->toSelection()->expectedProfile,
                    [new ExtensionRef(CellTenantRuntimeFactory::ORG_LINK_EXTENSION, 1, false, ['orgId' => self::ORG_A, 'bindingVersion' => '12'])],
                    $bindingA->toSelection()->expectedBinding,
                ),
                ContextDenied::class,
            ],
            'wrong_extension_version' => [
                Selection::tenant(
                    $bindingA->toSelection()->identity,
                    $bindingA->toSelection()->expectedProfile,
                    [new ExtensionRef(CellTenantRuntimeFactory::ORG_LINK_EXTENSION, 2, true, ['orgId' => self::ORG_A, 'bindingVersion' => '12'])],
                    $bindingA->toSelection()->expectedBinding,
                ),
                UnsupportedExtension::class,
            ],
            'unknown_ref_key' => [
                Selection::tenant(
                    $bindingA->toSelection()->identity,
                    $bindingA->toSelection()->expectedProfile,
                    [new ExtensionRef(CellTenantRuntimeFactory::ORG_LINK_EXTENSION, 1, true, ['orgId' => self::ORG_A, 'bindingVersion' => '12', 'roleId' => 'admin'])],
                    $bindingA->toSelection()->expectedBinding,
                ),
                ContextDenied::class,
            ],
        ];
        foreach ($malformedSelections as $label => [$badSelection, $expectedException]) {
            try {
                $runtime->run($badSelection, new Purpose('tenant:http'), static function (): void {
                    self::fail('Malformed extension must not enter runtime.');
                });
                self::fail("Malformed extension {$label} must be rejected.");
            } catch (\Throwable $e) {
                self::assertInstanceOf($expectedException, $e, "Unexpected exception for {$label}: ".$e::class);
            }
            self::assertSame(ContextKind::Missing, $runtime->current()->kind);
        }
        try {
            Selection::tenant(
                $bindingA->toSelection()->identity,
                $bindingA->toSelection()->expectedProfile,
                [
                    CellTenantRuntimeFactory::orgLinkExtension(self::ORG_A, '12'),
                    CellTenantRuntimeFactory::orgLinkExtension(self::ORG_A, '12'),
                ],
                $bindingA->toSelection()->expectedBinding,
            );
            self::fail('Duplicate flex:org_link extension must be rejected.');
        } catch (InvalidArgumentException) {
        }
    }

    /**
     * C05: Verify assignment version and revocation right before entering the resource (BindingVerifier phase).
     */
    public function testRevocationOrVersionDriftBetweenResolveAndVerifyBlocksResourceEntry(): void
    {
        $bindingA = new CellTenantBinding(self::ACCOUNT_A, 'inc-1', 'pg:A', self::GEN_A);
        $now = 1_700_000_000;
        foreach (['revoked_before_entry', 'version_bumped_before_entry', 'company_dropped_before_entry', 'expired_before_entry'] as $mode) {
            $calls = 0;
            $clock = $now;
            $runtime = CellTenantRuntimeFactory::buildRuntime(
                static fn (): CellTenantBinding => $bindingA,
                assignmentResolver: static function () use (&$calls, &$clock, $mode, $now): array {
                    $calls++;
                    if ($calls === 1) {
                        return [
                            'account_id' => self::ACCOUNT_A,
                            'org_id' => self::ORG_A,
                            'company_id' => self::COMPANY_A,
                            'binding_version' => '12',
                            'valid_until' => $now + 1,
                        ];
                    }
                    if ($mode === 'expired_before_entry') {
                        $clock = $now + 1;

                        return [
                            'account_id' => self::ACCOUNT_A,
                            'org_id' => self::ORG_A,
                            'company_id' => self::COMPANY_A,
                            'binding_version' => '12',
                            'valid_until' => $now + 1,
                        ];
                    }

                    return match ($mode) {
                        'revoked_before_entry' => [
                            'account_id' => self::ACCOUNT_A,
                            'org_id' => self::ORG_A,
                            'company_id' => self::COMPANY_A,
                            'binding_version' => '12',
                            'revoked' => true,
                        ],
                        'company_dropped_before_entry' => [
                            'account_id' => self::ACCOUNT_A,
                            'org_id' => self::ORG_A,
                            'company_id' => null,
                            'binding_version' => '12',
                        ],
                        default => [
                            'account_id' => self::ACCOUNT_A,
                            'org_id' => self::ORG_A,
                            'company_id' => self::COMPANY_A,
                            'binding_version' => '13',
                        ],
                    };
                },
                unixSeconds: static function () use (&$clock): int {
                    return $clock;
                },
            );

            $selection = CellTenantRuntimeFactory::withOrgLink($bindingA->toSelection(), self::ORG_A, '12', self::COMPANY_A);
            $writes = 0;
            try {
                $runtime->run($selection, new Purpose('tenant:queue'), static function () use (&$writes): void {
                    $writes++;
                });
                self::fail("Mode {$mode} must fail in pre-resource BindingVerifier.");
            } catch (BindingMismatch) {
            }
            self::assertSame(2, $calls, "Resolver must be checked in both resolve and verify for {$mode}");
            self::assertSame(0, $writes, "Resource must never execute when {$mode}");
            self::assertSame(ContextKind::Missing, $runtime->current()->kind);
        }
    }

    /**
     * C05: HTTP boundary resolves current account-to-org link per request and isolates A from B on a reused process.
     */
    public function testHttpBoundaryResolvesCurrentAccountOrgLinkAndIsolatesReusedProcess(): void
    {
        $bindingA = new CellTenantBinding(self::ACCOUNT_A, 'inc-1', 'pg:A', self::GEN_A);
        $bindingB = new CellTenantBinding(self::ACCOUNT_B, 'inc-1', 'pg:B', self::GEN_B);
        $deployed = $bindingA;
        $assignment = [
            'account_id' => self::ACCOUNT_A,
            'org_id' => self::ORG_A,
            'company_id' => self::COMPANY_A,
            'binding_version' => '12',
        ];

        $runtime = CellTenantRuntimeFactory::buildRuntime(
            static function () use (&$deployed): CellTenantBinding {
                return $deployed;
            },
            assignmentResolver: static function () use (&$assignment): array {
                return $assignment;
            },
        );

        $boundary = CellTenantRuntimeFactory::buildBoundary(
            $runtime,
            new Container(),
            static function (Request $request) use ($bindingA, $bindingB): Selection {
                return $request->header('X-Account') === self::ACCOUNT_A
                    ? $bindingA->toSelection()
                    : $bindingB->toSelection();
            },
            static function (Request $request, Selection $selection): Selection {
                $orgId = (string) $request->header('X-Org-Id');
                $version = (string) $request->header('X-Binding-Version');
                $companyId = $request->header('X-Company-Id');

                return CellTenantRuntimeFactory::withOrgLink(
                    $selection,
                    $orgId,
                    $version,
                    is_string($companyId) && $companyId !== '' ? $companyId : null,
                );
            },
        );

        $handled = [];
        $kernel = $this->createStub(Kernel::class);
        $kernel->method('handle')->willReturnCallback(static function (Request $request) use ($runtime, &$handled): Response {
            $ctx = $runtime->current()->context;
            $handled[] = [
                'account' => $ctx?->identity->id,
                'org' => $ctx?->extensions[0]->refs['orgId'] ?? null,
                'version' => $ctx?->extensions[0]->refs['bindingVersion'] ?? null,
            ];

            return new Response('ok', 200);
        });

        // 1. Valid HTTP request for A.
        $reqA = Request::create('/api/v1/ledger', 'POST');
        $reqA->headers->set('X-Account', self::ACCOUNT_A);
        $reqA->headers->set('X-Org-Id', self::ORG_A);
        $reqA->headers->set('X-Binding-Version', '12');
        $reqA->headers->set('X-Company-Id', self::COMPANY_A);
        self::assertSame(200, $boundary->handle($reqA, $kernel)->getStatusCode());
        self::assertSame(ContextKind::Missing, $runtime->current()->kind);

        // 2. Stale binding version in HTTP request for A -> rejected before kernel.
        $reqStale = Request::create('/api/v1/ledger', 'POST');
        $reqStale->headers->set('X-Account', self::ACCOUNT_A);
        $reqStale->headers->set('X-Org-Id', self::ORG_A);
        $reqStale->headers->set('X-Binding-Version', '11');
        $reqStale->headers->set('X-Company-Id', self::COMPANY_A);
        try {
            $boundary->handle($reqStale, $kernel);
            self::fail('Stale HTTP binding version must be rejected.');
        } catch (StaleRoute) {
        }
        self::assertCount(1, $handled);

        // 3. Reused process switches to B; stale A request is rejected, valid B succeeds with zero A state.
        $deployed = $bindingB;
        $assignment = [
            'account_id' => self::ACCOUNT_B,
            'org_id' => self::ORG_B,
            'company_id' => self::COMPANY_B,
            'binding_version' => '21',
        ];
        try {
            $boundary->handle($reqA, $kernel);
            self::fail('Old A request must not execute on reused process bound to B.');
        } catch (ContextDenied) {
        }
        self::assertCount(1, $handled);

        $reqB = Request::create('/api/v1/ledger', 'POST');
        $reqB->headers->set('X-Account', self::ACCOUNT_B);
        $reqB->headers->set('X-Org-Id', self::ORG_B);
        $reqB->headers->set('X-Binding-Version', '21');
        $reqB->headers->set('X-Company-Id', self::COMPANY_B);
        self::assertSame(200, $boundary->handle($reqB, $kernel)->getStatusCode());

        self::assertSame([
            ['account' => self::ACCOUNT_A, 'org' => self::ORG_A, 'version' => '12'],
            ['account' => self::ACCOUNT_B, 'org' => self::ORG_B, 'version' => '21'],
        ], $handled);
        self::assertSame(ContextKind::Missing, $runtime->current()->kind);
    }

    /**
     * Experience I4:
     * 1. Send job A, restart worker between commit and response receipt -> replay returns receipt with 0 duplicate writes.
     * 2. Reused process switches to B -> stale job A cannot write through reused process; job B runs with zero A state.
     * 3. Revoke access before executing A2 -> 0 new effects; operator sees reason and original operation_ref.
     */
    public function testExperienceI4RestartReuseAndRevocation(): void
    {
        $pdo = $this->openSqlite($this->sqlitePath);
        $bindingA = new CellTenantBinding(self::ACCOUNT_A, 'inc-1', 'pg:A', self::GEN_A);
        $bindingB = new CellTenantBinding(self::ACCOUNT_B, 'inc-1', 'pg:B', self::GEN_B);

        $deployed = $bindingA;
        $assignment = [
            'account_id' => self::ACCOUNT_A,
            'org_id' => self::ORG_A,
            'company_id' => self::COMPANY_A,
            'binding_version' => '12',
            'resource_ref' => 'pg:A',
            'incarnation' => 'inc-1',
            'recovery_generation' => self::GEN_A,
        ];
        $currentVersions = self::BASE_VERSIONS;
        $reconciliations = [];

        $makeWorker = function (bool $crashAfterCommit) use ($pdo, &$deployed, &$assignment, &$currentVersions, &$reconciliations): array {
            $runtime = CellTenantRuntimeFactory::buildRuntime(
                static function () use (&$deployed): ?CellTenantBinding {
                    return $deployed;
                },
                assignmentResolver: static function () use (&$assignment): ?array {
                    return $assignment;
                },
            );
            $registry = new QueueRegistry(new FileSecrets($this->directory), $this->hygiene);
            $boundary = new QueueContextBoundary($registry, $this->hygiene);
            $factory = new QueueBoundaryFactory($registry, $runtime, static function () use (&$deployed): string {
                return $deployed?->recoveryGeneration ?? self::GEN_A;
            });

            $factory->registerReevaluated(
                'flex.c05.i4',
                static function (array $payload): Selection {
                    $accountId = (string) $payload['tenant_ref'];
                    $binding = new CellTenantBinding(
                        $accountId,
                        (string) $payload['incarnation'],
                        (string) $payload['resource_ref'],
                        (string) $payload['recovery_generation'],
                    );

                    return CellTenantRuntimeFactory::withOrgLink(
                        $binding->toSelection(),
                        (string) $payload['org_id'],
                        (string) $payload['binding_version'],
                        (string) $payload['company_id'],
                    );
                },
                static function (array $payload) use ($pdo, $runtime): string {
                    $ctx = $runtime->current()->context;
                    $account = $ctx?->identity->id ?? 'none';
                    $org = $ctx?->extensions[0]->refs['orgId'] ?? 'none';
                    $pdo->prepare('INSERT INTO effects (tenant, org_id, op_key, amount) VALUES (?, ?, ?, ?)')
                        ->execute([$account, $org, $payload['operation_ref'], $payload['amount']]);

                    return "committed:{$account}:{$org}:{$payload['operation_ref']}:{$payload['amount']}";
                },
                fn (string $key, array $identity): array => $this->sqliteClaim($pdo, $key, $identity),
                function (string $key, array $outcome) use ($pdo, $crashAfterCommit): void {
                    $this->sqliteFinish($pdo, $key, $outcome);
                    if ($crashAfterCommit && $outcome['status'] === 'committed') {
                        throw new RuntimeException('simulated_worker_restart_after_commit');
                    }
                },
                static function (array $entry) use (&$reconciliations): void {
                    $reconciliations[] = $entry;
                },
                static function () use (&$currentVersions): array {
                    return $currentVersions;
                },
            );

            return [$registry, $boundary, $runtime];
        };

        // Step 1: Worker 1 commits job A, then crashes/restarts before delivering response.
        [$reg1, $bound1, $rt1] = $makeWorker(true);
        $envA = $reg1->seal('flex.c05.i4', QueueBoundaryFactory::envelopePayload(
            'op-i4-A-1',
            self::GEN_A,
            self::BASE_VERSIONS,
            [
                'tenant_ref' => self::ACCOUNT_A,
                'org_id' => self::ORG_A,
                'company_id' => self::COMPANY_A,
                'resource_ref' => 'pg:A',
                'incarnation' => 'inc-1',
                'amount' => 100,
            ],
        ));
        try {
            $bound1->run($envA);
            self::fail('Worker 1 must crash after commit before returning response.');
        } catch (RuntimeException $e) {
            self::assertSame('simulated_worker_restart_after_commit', $e->getMessage());
        }
        self::assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM effects WHERE op_key='op-i4-A-1'")->fetchColumn());
        self::assertSame(ContextKind::Missing, $rt1->current()->kind);

        // Worker 2 (restarted process) replays identical envelope A -> returns committed receipt, 0 duplicate writes.
        $reconciliations = [];
        [$reg2, $bound2, $rt2] = $makeWorker(false);
        self::assertSame(
            'committed:'.self::ACCOUNT_A.':'.self::ORG_A.':op-i4-A-1:100',
            $bound2->run($envA),
        );
        self::assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM effects WHERE op_key='op-i4-A-1'")->fetchColumn());
        self::assertSame([], $reconciliations);
        self::assertSame(ContextKind::Missing, $rt2->current()->kind);

        // Step 2: Reused worker 2 switches to assignment B.
        $deployed = $bindingB;
        $assignment = [
            'account_id' => self::ACCOUNT_B,
            'org_id' => self::ORG_B,
            'company_id' => self::COMPANY_B,
            'binding_version' => '21',
            'resource_ref' => 'pg:B',
            'incarnation' => 'inc-1',
            'recovery_generation' => self::GEN_B,
        ];
        $currentVersions = [
            'binding_version' => 21,
            'placement_epoch' => 4,
            'policy_epoch' => 6,
            'staff_epoch' => 9,
        ];

        // Stale job A delivered to reused process bound to B -> blocked, 0 writes, operator sees reason & op_ref.
        $envAStale = $reg2->seal('flex.c05.i4', QueueBoundaryFactory::envelopePayload(
            'op-i4-A-stale',
            self::GEN_A,
            self::BASE_VERSIONS,
            [
                'tenant_ref' => self::ACCOUNT_A,
                'org_id' => self::ORG_A,
                'company_id' => self::COMPANY_A,
                'resource_ref' => 'pg:A',
                'incarnation' => 'inc-1',
                'amount' => 55,
            ],
        ));
        try {
            $bound2->run($envAStale);
            self::fail('Old assignment job A must not write through reused process bound to B.');
        } catch (\Throwable) {
        }
        self::assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM effects WHERE op_key='op-i4-A-stale'")->fetchColumn());
        self::assertCount(1, $reconciliations);
        self::assertSame('op-i4-A-stale', $reconciliations[0]['operation_ref']);
        self::assertNotSame('', $reconciliations[0]['reason']);

        // Job B on the same reused process succeeds with zero A state.
        $envB = $reg2->seal('flex.c05.i4', QueueBoundaryFactory::envelopePayload(
            'op-i4-B-1',
            self::GEN_B,
            $currentVersions,
            [
                'tenant_ref' => self::ACCOUNT_B,
                'org_id' => self::ORG_B,
                'company_id' => self::COMPANY_B,
                'resource_ref' => 'pg:B',
                'incarnation' => 'inc-1',
                'amount' => 250,
            ],
        ));
        self::assertSame(
            'committed:'.self::ACCOUNT_B.':'.self::ORG_B.':op-i4-B-1:250',
            $bound2->run($envB),
        );
        self::assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM effects WHERE tenant='".self::ACCOUNT_B."' AND org_id='".self::ORG_B."' AND op_key='op-i4-B-1'")->fetchColumn());
        self::assertSame(ContextKind::Missing, $rt2->current()->kind);

        // Step 3: Separately revoke access for A BEFORE executing job A2 -> 0 new effects, operator sees reason & op_ref.
        $deployed = $bindingA;
        $assignment = [
            'account_id' => self::ACCOUNT_A,
            'org_id' => self::ORG_A,
            'company_id' => self::COMPANY_A,
            'binding_version' => '12',
            'resource_ref' => 'pg:A',
            'incarnation' => 'inc-1',
            'recovery_generation' => self::GEN_A,
            'revoked' => true,
        ];
        $currentVersions = self::BASE_VERSIONS;
        $reconciliations = [];

        $envARevoked = $reg2->seal('flex.c05.i4', QueueBoundaryFactory::envelopePayload(
            'op-i4-A-revoked',
            self::GEN_A,
            self::BASE_VERSIONS,
            [
                'tenant_ref' => self::ACCOUNT_A,
                'org_id' => self::ORG_A,
                'company_id' => self::COMPANY_A,
                'resource_ref' => 'pg:A',
                'incarnation' => 'inc-1',
                'amount' => 77,
            ],
        ));
        try {
            $bound2->run($envARevoked);
            self::fail('Revoked assignment must block execution before any effect.');
        } catch (ContextDenied) {
        }
        self::assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM effects WHERE op_key='op-i4-A-revoked'")->fetchColumn());
        self::assertCount(1, $reconciliations);
        self::assertSame('access_revoked', $reconciliations[0]['reason']);
        self::assertSame('op-i4-A-revoked', $reconciliations[0]['operation_ref']);
        self::assertSame(ContextKind::Missing, $rt2->current()->kind);
    }

    /**
     * C05 Rollback check: legacy buildRuntime() and new assignment-verified buildRuntime() share the same profile
     * and behave consistently on identical base Selection, while rollback preserves accepted command receipts.
     */
    public function testSameProfileCompatibilityAndRollbackPreservesAcceptedReceipts(): void
    {
        $bindingA = new CellTenantBinding(self::ACCOUNT_A, 'inc-1', 'pg:A', self::GEN_A);
        $baseSelection = $bindingA->toSelection();
        $purpose = new Purpose('tenant:http');

        $legacyRuntime = CellTenantRuntimeFactory::buildRuntime(static fn (): CellTenantBinding => $bindingA);
        $newRuntime = CellTenantRuntimeFactory::buildRuntime(
            static fn (): CellTenantBinding => $bindingA,
            assignmentResolver: static fn (): array => [
                'account_id' => self::ACCOUNT_A,
                'org_id' => self::ORG_A,
                'binding_version' => '12',
            ],
        );

        // Identical valid input accepted on both branches in the same profile.
        self::assertSame('ok', $legacyRuntime->run($baseSelection, $purpose, static fn (): string => 'ok'));
        self::assertSame('ok', $newRuntime->run($baseSelection, $purpose, static fn (): string => 'ok'));

        // Legacy runtime fails closed if a required flex:org_link extension is presented without an assignment resolver.
        try {
            $legacyRuntime->run(
                CellTenantRuntimeFactory::withOrgLink($baseSelection, self::ORG_A, '12'),
                $purpose,
                static fn (): string => 'nope',
            );
            self::fail('Legacy runtime must reject required flex:org_link extension.');
        } catch (UnsupportedExtension) {
        }

        // Identical stale route rejected with StaleRoute on both branches.
        $staleRouteSelection = (new CellTenantBinding(self::ACCOUNT_A, 'inc-1', 'pg:A', self::GEN_OLD))->toSelection();
        foreach ([$legacyRuntime, $newRuntime] as $rt) {
            try {
                $rt->run($staleRouteSelection, $purpose, static fn (): string => 'nope');
                self::fail('Stale route must be rejected.');
            } catch (StaleRoute) {
            }
        }

        // Rollback preserves accepted queue command receipt without duplicate write.
        $pdo = $this->openSqlite($this->sqlitePath);
        $writes = 0;
        $reg1 = new QueueRegistry(new FileSecrets($this->directory), $this->hygiene);
        $bound1 = new QueueContextBoundary($reg1, $this->hygiene);
        $fwd = new QueueBoundaryFactory($reg1, $newRuntime, static fn (): string => self::GEN_A);
        $fwd->registerReevaluated(
            'flex.c05.rb',
            static fn (): Selection => $baseSelection,
            static function (array $p) use (&$writes, $pdo): string {
                $writes++;
                $pdo->prepare('INSERT INTO effects (tenant, org_id, op_key, amount) VALUES (?, ?, ?, ?)')
                    ->execute([self::ACCOUNT_A, self::ORG_A, $p['operation_ref'], $p['amount']]);

                return 'committed:'.$p['operation_ref'];
            },
            fn (string $k, array $id): array => $this->sqliteClaim($pdo, $k, $id),
            function (string $k, array $out) use ($pdo): void {
                $this->sqliteFinish($pdo, $k, $out);
            },
            static function (): void {},
            static fn (): array => self::BASE_VERSIONS,
        );
        $env = $reg1->seal('flex.c05.rb', QueueBoundaryFactory::envelopePayload(
            'op-c05-rb-1',
            self::GEN_A,
            self::BASE_VERSIONS,
            ['amount' => 33],
        ));
        self::assertSame('committed:op-c05-rb-1', $bound1->run($env));
        self::assertSame(1, $writes);

        $reg2 = new QueueRegistry(new FileSecrets($this->directory), $this->hygiene);
        $bound2 = new QueueContextBoundary($reg2, $this->hygiene);
        $rb = new QueueBoundaryFactory($reg2, $legacyRuntime, static fn (): string => self::GEN_A);
        $rb->registerCompatibleRollback(
            'flex.c05.rb',
            static fn (): Selection => $baseSelection,
            static function () use (&$writes): string {
                $writes++;

                return 'duplicate-write-forbidden';
            },
            fn (string $k): ?array => $this->sqliteLookup($pdo, $k),
            static function (): void {},
        );
        self::assertSame('committed:op-c05-rb-1', $bound2->run($env));
        self::assertSame(1, $writes);
    }

    private function openSqlite(string $path): PDO
    {
        $pdo = new PDO('sqlite:'.$path);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA busy_timeout = 5000');

        return $pdo;
    }

    /** @param array{type: string, scope: string, command_fingerprint: string} $identity @return array{status: string, type?: string, scope?: string, command_fingerprint?: string, result?: mixed} */
    private function sqliteClaim(PDO $pdo, string $key, array $identity): array
    {
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $stmt = $pdo->prepare('SELECT status, job_type, scope, command_fingerprint, result_json FROM outcomes WHERE operation_key = ?');
            $stmt->execute([$key]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                $pdo->exec('COMMIT');

                return [
                    'status' => (string) $row['status'],
                    'type' => (string) $row['job_type'],
                    'scope' => (string) $row['scope'],
                    'command_fingerprint' => (string) $row['command_fingerprint'],
                    'result' => is_string($row['result_json']) ? json_decode($row['result_json'], true, flags: JSON_THROW_ON_ERROR) : null,
                ];
            }
            $ins = $pdo->prepare('INSERT INTO outcomes (operation_key, status, job_type, scope, command_fingerprint, result_json) VALUES (?, ?, ?, ?, ?, NULL)');
            $ins->execute([$key, 'in_progress', $identity['type'], $identity['scope'], $identity['command_fingerprint']]);
            $pdo->exec('COMMIT');

            return ['status' => 'claimed'];
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->exec('ROLLBACK');
            }
            throw $e;
        }
    }

    /** @param array{status: string, type: string, scope: string, command_fingerprint: string, result?: mixed} $outcome */
    private function sqliteFinish(PDO $pdo, string $key, array $outcome): void
    {
        $json = array_key_exists('result', $outcome) ? json_encode($outcome['result'], JSON_THROW_ON_ERROR) : null;
        $stmt = $pdo->prepare('UPDATE outcomes SET status = ?, result_json = ? WHERE operation_key = ? AND job_type = ? AND scope = ? AND command_fingerprint = ?');
        $stmt->execute([$outcome['status'], $json, $key, $outcome['type'], $outcome['scope'], $outcome['command_fingerprint']]);
    }

    /** @return ?array{status: string, type?: string, scope?: string, command_fingerprint?: string, result?: mixed} */
    private function sqliteLookup(PDO $pdo, string $key): ?array
    {
        $stmt = $pdo->prepare('SELECT status, job_type, scope, command_fingerprint, result_json FROM outcomes WHERE operation_key = ?');
        $stmt->execute([$key]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }

        return [
            'status' => (string) $row['status'],
            'type' => (string) $row['job_type'],
            'scope' => (string) $row['scope'],
            'command_fingerprint' => (string) $row['command_fingerprint'],
            'result' => is_string($row['result_json']) ? json_decode($row['result_json'], true, flags: JSON_THROW_ON_ERROR) : null,
        ];
    }
}
