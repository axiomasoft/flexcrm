<?php

declare(strict_types=1);

use AzGuard\Authorization\Internal\Query\PredicateCompiler;
use AzGuard\Kernel\Decision\AccessPredicate;
use FlexCrm\Modules\Access\Domain\ValueObjects\EpochVector;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\FourEpochCacheKeySaltProvider;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\OrgScopeResourceMatcher;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User;
use Tenant\Exceptions\TenantFailure;
use TenantTests\RuntimeRig;
use Vaulter\AzGuard\AzGuardGuardAdapter;

if ($argc !== 7) {
    fwrite(STDERR, "Usage: php azguard-probe.php AUTOLOAD AZGUARD TENANT VAULTER TENANT_RIG FLEXCRM\n");
    exit(2);
}

[, $autoload, $azguard, $tenant, $vaulter, $runtimeRig, $flexcrm] = $argv;
$loader = require $autoload;
$loader->addPsr4('AzGuard\\', $azguard.'/packages/core/src', true);
$loader->addPsr4('Tenant\\', $tenant.'/packages/core/src', true);
$loader->addPsr4('Vaulter\\AzGuard\\', $vaulter.'/packages/azguard/src', true);
$loader->addPsr4('FlexCrm\\Modules\\Access\\', $flexcrm.'/modules/crm/Access/src', true);
require $runtimeRig;

final class ScopeProbeRecord extends Model
{
    protected $table = 'scope_probe_records';

    public $timestamps = false;
}

function check(bool $result, string $test): void
{
    if (!$result) {
        throw new RuntimeException($test);
    }
}

foreach ([AccessPredicate::class => $azguard, Tenant\Tenant::class => $tenant, AzGuardGuardAdapter::class => $vaulter] as $class => $source) {
    $location = (new ReflectionClass($class))->getFileName();
    check(is_string($location) && str_starts_with($location, realpath($source).DIRECTORY_SEPARATOR), 'package source provenance');
}

$rig = new RuntimeRig();
$rig->tenant->run(RuntimeRig::selection('A'), RuntimeRig::purpose(), function () use ($rig): void {
    check($rig->tenant->current()->context?->identity->id === 'A', 'account A entered');
    $rig->tenant->run(RuntimeRig::selection('B'), RuntimeRig::purpose(), function () use ($rig): void {
        check($rig->tenant->current()->context?->identity->id === 'B', 'account B entered');
    });
    check($rig->tenant->current()->context?->identity->id === 'A', 'account A restored');

    $rig->resolver->denied['B'] = true;
    try {
        $rig->tenant->run(RuntimeRig::selection('B'), RuntimeRig::purpose(), function (): void {
            throw new RuntimeException('denied account entered');
        });
        throw new RuntimeException('resolver denial discarded');
    } catch (TenantFailure $failure) {
        check($failure->reason() === 'denied', 'selection revalidated');
    }
    check($rig->tenant->current()->context?->identity->id === 'A', 'account A preserved after denial');
});
check($rig->tenant->current()->context === null, 'frame released');

$database = new Manager();
$database->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
$database->bootEloquent();
$database->getConnection()->getSchemaBuilder()->create('scope_probe_records', function ($table): void {
    $table->increments('id');
    $table->string('account_key');
    $table->string('company_id');
    $table->string('scope_tag')->nullable();
});

$records = [
    ['account-1', 'A', 'X'],
    ['account-1', 'A', 'Y'],
    ['account-1', 'B', 'Y'],
    ['account-1', 'B', 'X'],
    ['account-2', 'A', 'X'],
    ['account-1', 'A-child', 'X'],
    ['account-1', 'B', null],
];
foreach ($records as [$account, $company, $tag]) {
    ScopeProbeRecord::query()->insert(['account_key' => $account, 'company_id' => $company, 'scope_tag' => $tag]);
}

$compiler = new PredicateCompiler();
$account = AccessPredicate::eq('account_key', 'account-1');
$workspaceA = AccessPredicate::eq('company_id', 'A');
$admin = AccessPredicate::all($account, $workspaceA);
check($compiler->constrain(ScopeProbeRecord::query(), $admin)->orderBy('id')->pluck('id')->all() === [1, 2], 'workspace A excludes child and foreign account');

// scope_tag exists only in this test fixture and represents a hypothetical future dimension.
$future = AccessPredicate::all($account, AccessPredicate::any(
    AccessPredicate::all($workspaceA, AccessPredicate::eq('scope_tag', 'X')),
    AccessPredicate::all(AccessPredicate::eq('company_id', 'B'), AccessPredicate::eq('scope_tag', 'Y')),
));
$query = $compiler->constrain(ScopeProbeRecord::query(), $future)->orderBy('id');
check((clone $query)->pluck('id')->all() === [1, 3], 'grants remain paired');
check((clone $query)->count() === 2, 'count inherits filter');
check((clone $query)->limit(1)->offset(1)->pluck('id')->all() === [3], 'second page inherits filter');
check((clone $query)->getBindings() === ['account-1', 'A', 'X', 'B', 'Y'], 'all values bound');

$emptySubtree = AccessPredicate::all($account, AccessPredicate::deny());
check($compiler->constrain(ScopeProbeRecord::query(), $emptySubtree)->count() === 0, 'empty subtree yields no rows');
$claims = ['company_id' => 'A', 'actor_id' => 'actor-1'];
$snapshot = ['subtree_companies' => [], 'visible_companies' => ['A', 'B']];
$record = (object) ['company_id' => 'A'];
$grant = ['data_scope' => 'holding_subtree'];
check(!OrgScopeResourceMatcher::allows($claims, $snapshot, $grant, 'sales.request.view', $record), 'host point check denies empty subtree');
$snapshot['subtree_companies'] = ['A', 'A-child'];
check(OrgScopeResourceMatcher::allows($claims, $snapshot, $grant, 'sales.request.view', $record), 'host point check uses explicit subtree');
check(!OrgScopeResourceMatcher::allows($claims, $snapshot, $grant, 'sales.request.view', (object) ['company_id' => 'B']), 'host point check excludes other branch');

$epochs = new EpochVector(1, 2, 3, 4, '0123456789abcdef');
$revoked = new EpochVector(2, 2, 3, 4, '0123456789abcdef');
$cacheKey = static fn (string $company, string $role, EpochVector $version): string =>
    FourEpochCacheKeySaltProvider::permissionSetCacheKey('account-1', 'crm', 'actor-1', $company, $role, $version);
check(count(array_unique([
    $cacheKey('A', 'admin', $epochs),
    $cacheKey('B', 'admin', $epochs),
    $cacheKey('A', 'member', $epochs),
    $cacheKey('A', 'admin', $revoked),
])) === 4, 'host permission cache keys isolate company, role and revocation epoch');

$actor = new class extends User {};
$guard = new AzGuardGuardAdapter();
check(!$guard->hasPermissionIn($actor, 'company', 'A', 'documents.view'), 'Vaulter bridge denies unknown actor in workspace');
check(!$guard->hasScopedPermission($actor, 'documents.view', new ScopeProbeRecord()), 'Vaulter bridge denies unknown actor for node');

fwrite(STDOUT, json_encode([
    'php' => PHP_VERSION,
    'database' => 'sqlite-memory',
    'package_sources' => 'verified',
    'tenant_selection_and_restore' => 'passed',
    'azguard_workspace_and_account' => 'passed',
    'azguard_paired_grants_count_page_bound_values' => 'passed',
    'host_matcher_empty_explicit_subtree' => 'passed',
    'host_permission_cache_key_separation' => 'passed',
    'vaulter_bridge_unknown_actor' => 'passed',
], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL);
