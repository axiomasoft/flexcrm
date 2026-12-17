<?php

declare(strict_types=1);

use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexChassis\Runtime\Tenancy\CellTenantBinding;
use FlexChassis\Runtime\Tenancy\CellTenantRuntimeFactory;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexCrm\Files\FilesHttpTenantResolver;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\FlexCrmVaulterTenantResolver;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Log\Context\Repository;
use Illuminate\Support\Facades\Facade;
use Packman\Context\Data\ScopeRef;
use Packman\Context\Exceptions\ScopeUnavailableException;
use Tenant\Data\Context\Purpose;
use Tenant\Runtime\RuntimeScopeResolver;
use Vaulter\Configuration\TenancyOptions;
use Vaulter\Contracts\Tenancy\HostTenantResolver;
use Vaulter\Contracts\Tenancy\TenantResolver;
use Vaulter\Tenancy\PackmanTenantResolver;
use Vaulter\Tenancy\RestoreTenantContext;

$flexcrm = dirname(__DIR__, 4);
$requireHost = in_array('--require-host-resolver', $argv, true);
$args = array_values(array_diff(array_slice($argv, 1), ['--require-host-resolver']));
$packages = $args[0] ?? getenv('HOME').'/projects/packages';
$loader = require $packages.'/vaulter/vendor/autoload.php';
foreach ([
    'FlexChassis\\Kernel\\' => $flexcrm.'/packages/kernel/src',
    'FlexChassis\\Runtime\\' => $flexcrm.'/packages/runtime/src',
    'FlexCrm\\Files\\' => $flexcrm.'/apps/files/bootstrap',
    'FlexCrm\\Modules\\DocumentVault\\' => $flexcrm.'/modules/files/DocumentVault/src',
    'Packman\\' => $packages.'/packman/packages/core/src',
    'Tenant\\' => $packages.'/tenant/packages/core/src',
    'Vaulter\\' => $packages.'/vaulter/packages/core/src',
] as $namespace => $source) {
    $loader->addPsr4($namespace, $source, true);
}

function verify(bool $condition, string $test): void
{
    if (!$condition) {
        throw new RuntimeException($test);
    }
}

function rejects(Closure $attempt, string $exception): bool
{
    try {
        $attempt();
    } catch (Throwable $failure) {
        if (!$failure instanceof $exception) {
            throw $failure;
        }

        return true;
    }

    return false;
}

foreach ([PackmanTenantResolver::class => 'vaulter', RestoreTenantContext::class => 'vaulter',
    ScopeRef::class => 'packman', RuntimeScopeResolver::class => 'tenant'] as $class => $repository) {
    $path = (new ReflectionClass($class))->getFileName();
    verify(is_string($path) && str_starts_with($path, realpath($packages.'/'.$repository).'/packages/core/src/'), 'package source provenance');
}

$account = '018f1500-0000-7000-8000-000000000001';
$companies = ['018f1500-0000-7000-8000-000000000002', '018f1500-0000-7000-8000-000000000003'];
$binding = new TenantBindingExpectation('fixture-resource', 'fixture-incarnation', 'fixture-generation');
$deployed = new CellTenantBinding($account, $binding->incarnation, $binding->resourceRef, $binding->recoveryGeneration);
$runtime = CellTenantRuntimeFactory::buildRuntime(static fn (): CellTenantBinding => $deployed);
$packman = new PackmanTenantResolver(new RuntimeScopeResolver($runtime, namespace: 'account'));
$namespaced = new PackmanTenantResolver(new RuntimeScopeResolver($runtime));

$container = new Container();
$container->instance(Repository::class, new Repository(new Dispatcher($container)));
Facade::setFacadeApplication($container);
$database = new Manager($container);
$database->addConnection(['driver' => 'sqlite', 'database' => ':memory:'], 'pgsql');
$connection = $database->getConnection('pgsql');
$guard = new TenantSqlGuard();
$host = new FlexCrmVaulterTenantResolver($guard, $database->getDatabaseManager());
$restore = new RestoreTenantContext($container);
$projected = new class($host) implements HostTenantResolver {
    public function __construct(private readonly FlexCrmVaulterTenantResolver $host) {}

    public function current(): ?string
    {
        return $this->host->current() ?? throw new ScopeUnavailableException();
    }
};
$scopeFor = static fn (string $company): ScopeContext => new ScopeContext(
    gucPrefix: 'flexcrm',
    accountId: $account,
    incarnation: $binding->incarnation,
    scopeId: $company,
    scopeMode: ScopeMode::Scoped,
    visibleScopeIds: [$company],
    actorId: '018f1500-0000-7000-8000-000000000004',
    activeRoleId: '018f1500-0000-7000-8000-000000000005',
    searchPath: SchemaSearchPath::from(['files']),
    scopeGucNoun: 'company',
    binding: $binding,
);
$configure = static function (TenantResolver $resolver) use ($container): void {
    $container->instance(TenancyOptions::class, new TenancyOptions(true, $resolver::class));
    $container->instance(TenantResolver::class, $resolver);
};
$restored = static fn (): ?string => RestoreTenantContext::current();

if ($requireHost) {
    verify($host instanceof HostTenantResolver, 'real FlexCRM HostTenantResolver is required after F1.7');
    verify($host instanceof Vaulter\Contracts\Tenancy\ResolvesOwnerTenant, 'owner SPI must survive update');
    verify(rejects($host->current(...), ScopeUnavailableException::class), 'real adapter rejects an absent frame');
    $projected = $host;
} else {
    verify(!$host instanceof HostTenantResolver && $host->current() === null, 'baseline lacks host-owned marker');
}
verify(rejects($packman->current(...), ScopeUnavailableException::class), 'Packman requires a Tenant frame');
$observations = [];
foreach ($companies as $index => $company) {
    $other = $companies[1 - $index];
    $request = Request::create('/fixture');
    $scope = $scopeFor($company);
    $request->attributes->set(ScopeContext::class, $scope);
    $selection = FilesHttpTenantResolver::principalSelection($request, $deployed);
    verify($selection?->identity?->namespace === 'account' && $selection->identity->id === $account, 'Files selects an account');

    $observations[] = $runtime->run($selection, new Purpose('files:probe'), static function () use (
        $connection, $guard, $scope, $account, $company, $other, $request, $packman, $namespaced, $host, $projected, $restore, $configure, $restored, $requireHost,
    ): array {
        // SQLite models the already-admitted SQL frame. PostgreSQL RLS and real request middleware are outside this probe.
        if ($requireHost) {
            $connection->transaction(static fn () => $guard->within($connection, $scope,
                static fn () => verify(rejects($host->current(...), ScopeUnavailableException::class),
                    'a company frame without the Vaulter GUC is unavailable')));
        }

        return $connection->transaction(static fn (): array => $guard->within($connection, OfficeFilesTransactionContext::forCompany($scope), static function () use (
            $account, $company, $other, $request, $packman, $namespaced, $host, $projected, $restore, $configure, $restored,
        ): array {
            $configure($packman);
            $packmanRequest = $restore->handle($request, $restored);
            $verifyAccount = $restore->matches($account) && !$restore->matches($company);
            verify($packman->current() === $account && $packmanRequest === $account && $verifyAccount, 'Packman restores the account in both companies');
            verify($namespaced->current() === 'account:'.$account, 'unrestricted Packman projection still represents the account');
            verify(rejects(static fn () => $restore->run($company, $restored), InvalidArgumentException::class), 'Packman rejects the company work key');

            $configure($host);
            $hostRequest = $restore->handle($request, $restored);
            verify($host->current() === $company && $hostRequest === $company, 'FlexCRM current and HTTP restoration use the active company');
            verify($restore->hostResolver() === ($host instanceof HostTenantResolver ? $host : null), 'host resolver marker matches the adapter');

            $configure($projected);
            verify($restore->hostResolver() === $projected, 'Vaulter recognizes the company projection as host-owned');
            verify($restore->matches($company) && !$restore->matches($account) && !$restore->matches($other), 'company projection verifies only the active company');
            verify($restore->run($company, $restored) === $company, 'run accepts the active company');
            verify(rejects(static fn () => $restore->run($other, $restored), InvalidArgumentException::class), 'run rejects a different company');
            verify(rejects(static fn () => $restore->run($account, $restored), InvalidArgumentException::class), 'run rejects account as company');
            $restoredCompany = $restore->handle((object) ['tenantId' => $company], $restored);
            $rejectedCompany = rejects(static fn () => $restore->handle((object) ['tenantId' => $other], $restored), InvalidArgumentException::class);
            $rejectedAccount = rejects(static fn () => $restore->handle((object) ['tenantId' => $account], $restored), InvalidArgumentException::class);
            verify($restoredCompany === $company && $rejectedCompany && $rejectedAccount && $restored() === null, 'company jobs cannot replace or leak the host scope');

            return ['active_company' => $company, 'packman_http_context' => $packmanRequest, 'flexcrm_http_context' => $hostRequest,
                'host_owned_job_context' => $restoredCompany, 'other_company_job_rejected' => $rejectedCompany, 'account_key_job_rejected' => $rejectedAccount];
        }));
    });
}

$missingFrame = rejects(static fn () => $restore->handle((object) ['tenantId' => $companies[0]], $restored), ScopeUnavailableException::class);
$cleared = $requireHost ? rejects($host->current(...), ScopeUnavailableException::class) : $host->current() === null;
verify($cleared && $restored() === null && $missingFrame && rejects(static fn () => $restore->run($companies[0], $restored), ScopeUnavailableException::class), 'frames cleaned and missing host frame unavailable');
echo json_encode([
    'php' => PHP_VERSION,
    'database' => 'sqlite-memory; admitted SQL frame fixture only',
    'account' => $account,
    'source_provenance' => 'vaulter, packman and tenant core checkout source verified',
    'packman_company_work_key' => 'rejected',
    'flexcrm_host_owned_marker' => $host instanceof HostTenantResolver,
    'host_owned_missing_frame' => 'rejected',
    'companies' => $observations,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), PHP_EOL;
