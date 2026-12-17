<?php

declare(strict_types=1);

use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexCrm\Files\FilesHttpTenantResolver;
use FlexCrm\Modules\DocumentVault\Application\Stream\Services\StreamGrant;
use FlexCrm\Modules\DocumentVault\Infrastructure\Crypto\LaravelStreamGrantCodec;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\FilesScope;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\FlexCrmVaulterTenantResolver;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use FlexChassis\Runtime\Tenancy\CellTenantBinding;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Encryption\Encrypter;
use Illuminate\Http\Request;
use Vaulter\Configuration\IdsOptions;
use Vaulter\Configuration\TenancyOptions;
use Vaulter\Contracts\Tenancy\ResolvesOwnerTenant;
use Vaulter\Contracts\Tenancy\TenantResolver;
use Vaulter\Drive\Configuration\DriveOptions;
use Vaulter\Drive\Exceptions\Nodes\NodeNotFoundException;
use Vaulter\Drive\Tenancy\TenancyBoundary;
use Vaulter\Exceptions\Tenancy\TenancyMisconfiguredException;
use Vaulter\Tenancy\TenancyBypass;

$root = dirname(__DIR__, 4);
$loader = require $root . '/vendor/autoload.php';
foreach ([
    'FlexChassis\\Kernel\\' => 'packages/kernel/src',
    'FlexChassis\\Runtime\\' => 'packages/runtime/src',
    'FlexCrm\\Modules\\DocumentVault\\' => 'modules/files/DocumentVault/src',
    'FlexCrm\\Files\\' => 'apps/files/bootstrap',
    'Packman\\' => '.private-vendor/packman/packages/core/src',
    'Tenant\\' => '.private-vendor/tenant/packages/core/src',
    'Vaulter\\' => '.private-vendor/vaulter/packages/core/src',
    'Vaulter\\Drive\\' => '.private-vendor/vaulter/packages/drive/src',
    'Vaulter\\Media\\' => '.private-vendor/vaulter/packages/media/src',
] as $namespace => $directory) {
    $loader->addPsr4($namespace, $root . '/' . $directory, prepend: true);
}

function check(bool $condition, string $label): void
{
    if (!$condition) {
        throw new LogicException('Failed: ' . $label);
    }
    echo 'OK ', $label, PHP_EOL;
}

function rejects(string $expected, Closure $run, string $label): void
{
    try {
        $run();
    } catch (Throwable $failure) {
        if (!$failure instanceof $expected) {
            throw $failure;
        }
        check(true, $label);
        return;
    }
    check(false, $label);
}

$account = '018f1500-0000-7000-8000-000000000001';
$companyA = '018f1500-0000-7000-8000-000000000002';
$companyB = '018f1500-0000-7000-8000-000000000003';
$actor = '018f1500-0000-7000-8000-000000000004';
$role = '018f1500-0000-7000-8000-000000000005';
$node = '018f1500-0000-7000-8000-000000000006';
$revision = '018f1500-0000-7000-8000-000000000007';
$binding = new TenantBindingExpectation('fixture-resource', 'fixture-incarnation', 'fixture-generation');
$deployed = new CellTenantBinding($account, $binding->incarnation, $binding->resourceRef, $binding->recoveryGeneration);
$scopeFor = static fn (string $company, ?TenantBindingExpectation $expected = null): ScopeContext => new ScopeContext(
    gucPrefix: 'flexcrm',
    accountId: $account,
    incarnation: $binding->incarnation,
    scopeId: $company,
    scopeMode: ScopeMode::Scoped,
    visibleScopeIds: [$company],
    actorId: $actor,
    activeRoleId: $role,
    searchPath: SchemaSearchPath::from(['files', 'ext']),
    extensionGucs: ['vaulter.tenant_id' => $companyB],
    scopeGucNoun: 'company',
    binding: $expected,
);

$scopes = [];
foreach ([$companyA, $companyB] as $company) {
    $request = Request::create('/fixture');
    check(FilesHttpTenantResolver::principalSelection($request, $deployed) === null, 'selection_requires_admitted_scope');
    $scope = $scopeFor($company, $binding);
    $request->attributes->set(ScopeContext::class, $scope);
    $selected = FilesHttpTenantResolver::principalSelection($request, $deployed);
    check($selected?->identity?->namespace === 'account' && $selected->identity->id === $account, 'tenant_selection_is_account');
    $normalized = OfficeFilesTransactionContext::forCompany($scope);
    check($normalized->scopeId === $company && $normalized->extensionGucs['vaulter.tenant_id'] === $company, 'vaulter_scope_is_verified_company');
    $scopes[$company] = new FilesScope($normalized);
}
rejects(LogicException::class, static fn () => OfficeFilesTransactionContext::forCompany($scopeFor($companyA)), 'vault_requires_binding');

$cipher = new Encrypter(random_bytes(32), 'AES-256-CBC');
$grants = new StreamGrant(new LaravelStreamGrantCodec($cipher));
$grant = $grants->issue($scopes[$companyA], $node, $revision, 120, 1000);
check($grants->verify($scopes[$companyA], $grant, 1001) === [$node, $revision], 'stream_grant_keeps_exact_revision');
rejects(RuntimeException::class, static fn () => $grants->verify($scopes[$companyB], $grant, 1001), 'stream_grant_rejected_in_other_company');
rejects(RuntimeException::class, static fn () => $grants->verify($scopes[$companyA], $grant, 1120), 'stream_grant_expires');

$container = new Container();
$plain = new class implements TenantResolver {
    public ?string $tenant = null;

    public function current(): ?string
    {
        return $this->tenant;
    }
};
$container->instance(TenantResolver::class, $plain);
$boundary = new TenancyBoundary(new TenancyOptions(enabled: true), new DriveOptions(), new IdsOptions(hostKeys: 'uuid'), $container, new TenancyBypass());
rejects(TenancyMisconfiguredException::class, $boundary->current(...), 'strict_vaulter_requires_current_company');
$plain->tenant = $companyA;
check($boundary->current() === $companyA, 'strict_vaulter_accepts_projected_company');
$owner = new class extends Model {};
check($boundary->assertOwner($owner) === $owner, 'plain_tenant_resolver_does_not_validate_owner');
$require = in_array('--require-owner-spi', $argv, true);
check(is_a(FlexCrmVaulterTenantResolver::class, ResolvesOwnerTenant::class, true) === $require, $require ? 'flexcrm_requires_owner_spi' : 'flexcrm_has_plain_tenant_resolver');
$container->instance(TenantResolver::class, new class($companyA) implements TenantResolver, ResolvesOwnerTenant {
    public function __construct(private readonly string $company) {}

    public function current(): string
    {
        return $this->company;
    }

    public function tenantOf(Model $owner): ?string
    {
        return null;
    }
});
rejects(NodeNotFoundException::class, static fn () => $boundary->assertOwner($owner), 'owner_resolver_contract_rejects_unsaved_owner');

if ($require) {
    // F1.12 supplies the isolated application fixture. Never resolve a production connection here.
    $path = $root . '/apps/files/tests/Support/WorkspaceOwnerProbe.php';
    check(is_file($path), 'real_files_owner_fixture_present');
    $runWithFixture = require $path;
    check($runWithFixture instanceof Closure, 'real_files_owner_runner');
    $runs = [];
    $runWithFixture(static function (
        FlexCrmVaulterTenantResolver $resolver,
        TenancyBoundary $live,
        string $expectedCompany,
        Model $own,
        Model $foreign,
        Model $missing,
        Model $removed,
    ) use (&$runs): void {
        check($resolver->current() === $expectedCompany && $live->current() === $expectedCompany, 'owner_company_verified');
        check($own->exists && $foreign->exists && !$missing->exists, 'real_persisted_owner_cases');
        check($resolver->tenantOf($own) === $expectedCompany, 'owner_local_tenant');
        check($resolver->tenantOf($foreign) !== $expectedCompany, 'owner_foreign_tenant');
        $fresh = $live->assertOwner($own);
        check($fresh->is($own), 'real_files_owner_accepted');
        rejects(NodeNotFoundException::class, static fn () => $live->assertOwner($foreign), 'real_foreign_owner_denied');
        rejects(NodeNotFoundException::class, static fn () => $live->assertOwner($missing), 'real_unsaved_owner_denied');
        check($removed->exists, 'stale_owner_loaded_before_removal');
        rejects(NodeNotFoundException::class, static fn () => $live->assertOwner($removed), 'removed_real_owner_denied');
        $tampered = clone $own;
        $tampered->setAttribute($own->getKeyName(), $foreign->getKey());
        rejects(NodeNotFoundException::class, static fn () => $live->assertOwner($tampered), 'changed_real_owner_key_denied');
        check(!isset($runs[$expectedCompany]), 'distinct_company_frames');
        $runs[$expectedCompany] = true;
    });
    check(count($runs) === 2, 'two_isolated_company_frames');
}

// Real Eloquent reread by Vaulter against throwaway rows. This adapter does not replace the Files check above.
$capsule = new Illuminate\Database\Capsule\Manager();
$capsule->addConnection(['driver'=>'sqlite','database'=>':memory:']);
$capsule->bootEloquent();
$memory = $capsule->getConnection();
$memory->statement('CREATE TABLE fixture_owners (id INTEGER PRIMARY KEY, company_id TEXT NOT NULL)');
$memory->table('fixture_owners')->insert([['id'=>1,'company_id'=>$companyA],['id'=>2,'company_id'=>$companyB]]);
$fixture = new class extends Model {
    protected $table = 'fixture_owners';
    public $timestamps = false;
};
$container->instance(TenantResolver::class, new class($companyA) implements TenantResolver, ResolvesOwnerTenant {
    public function __construct(private readonly string $company) {}
    public function current(): string { return $this->company; }
    public function tenantOf(Model $owner): ?string { return $owner->getRawOriginal('company_id'); }
});
$own = $fixture->newQuery()->findOrFail(1);
$foreign = $fixture->newQuery()->findOrFail(2);
check($boundary->assertOwner($own)->is($own), 'vaulter_accepts_saved_same_company_owner');
$foreign->company_id = $companyA;
rejects(NodeNotFoundException::class, static fn () => $boundary->assertOwner($foreign), 'vaulter_rereads_foreign_owner');
$memory->table('fixture_owners')->where('id', 1)->delete();
rejects(NodeNotFoundException::class, static fn () => $boundary->assertOwner($own), 'vaulter_rejects_deleted_owner');

