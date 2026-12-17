<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Infrastructure\Tariffler;

use DateInterval;
use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexCrm\Modules\Entitlements\Application\Ports\CatalogRepository;
use FlexCrm\Modules\Entitlements\Domain\CatalogVersion;
use FlexCrm\Modules\Entitlements\Domain\TariffCatalog;
use FlexCrm\Modules\Entitlements\Infrastructure\Database\CentralDatabase;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\PostgresConnection;
use Illuminate\Support\Str;
use RuntimeException;
use Tariffler\Core\Catalog\BuiltinFeatureEvaluator;
use Tariffler\Core\Catalog\PublishPlanVersion;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\OverridePolicy;
use Tariffler\Core\Enums\RuleState;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Core\Storage\CommandJournal;

final readonly class TarifflerCatalogRepository implements CatalogRepository
{
    public function __construct(
        private CentralDatabase $database,
        private Repository $config,
        private CatalogStore $store,
        private PublishPlanVersion $publisher,
        private StateMachineSqlGuard $guard,
    ) {}

    public function seed(TariffCatalog $catalog): array
    {
        $spaceId = $this->config->get('tariffler.space_id');
        $slug = $this->config->get('tariffler.space_slug');
        if (!is_string($spaceId) || preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $spaceId) !== 1
            || !is_string($slug) || preg_match('/\A[a-z][a-z0-9_]{1,63}\z/', $slug) !== 1) {
            throw new RuntimeException('Invalid configured Tariffler space.');
        }
        $db = $this->database->verifiedControlPlane();
        if ($db->getConfig('username') !== 'cp_worker') {
            throw new RuntimeException('Catalog seeding requires cp_worker.');
        }

        $pdo = $db->getPdo();
        $store = $this->store->connection();
        if ($store !== $db || $store->getPdo() !== $pdo) {
            throw new RuntimeException('Catalog seeding requires the verified Tariffler connection.');
        }

        return $db->transaction(function () use ($db, $pdo, $spaceId, $slug, $catalog): array {
            $db->statement("SELECT pg_catalog.set_config('lock_timeout', '2000ms', true)");
            $this->ensureSpace($db, $spaceId, $slug);
            $versions = [];
            foreach ($catalog->versions as $version) {
                $baseId = $version->baseCode === null ? null : $versions[$version->baseCode];
                $inherit = $catalog->inheritedTerms($version->code);
                $versions[$version->code] = $this->publish($db, $spaceId, $version, $baseId, $inherit);
            }
            foreach ($catalog->verticals() as $slot => $vertical) {
                $db->table('entitlements.cp_vertical_catalog')->insertOrIgnore([
                    'slot_key' => $slot,
                    'module_slug' => Str::snake($vertical['module']),
                    'tariff_feature_key' => $vertical['feature'],
                ]);
                $row = $db->table('entitlements.cp_vertical_catalog')->where('slot_key', $slot)->first();
                if ($row === null || $row->module_slug !== Str::snake($vertical['module'])
                    || $row->tariff_feature_key !== $vertical['feature']) {
                    throw new RuntimeException("Vertical catalog drift for {$slot}.");
                }
            }

            if ($this->store->connection() !== $db || $db->getPdo() !== $pdo) {
                throw new RuntimeException('Tariffler connection changed during catalog seeding.');
            }

            return $versions;
        });
    }

    private function ensureSpace(PostgresConnection $db, string $id, string $slug): void
    {
        $scope = [
            'seller_namespace' => 'flexcrm', 'seller_type' => 'service', 'seller_external_id' => 'central',
            'environment' => 'production', 'namespace' => 'flexcrm', 'space_key' => $slug,
        ];
        $db->table('entitlements.trf_spaces')->insertOrIgnore(['id' => $id] + $scope);
        $row = $db->table('entitlements.trf_spaces')->where('id', $id)->lock('for update nowait')->first();
        if ($row === null || array_intersect_key((array) $row, $scope) !== $scope) {
            throw new RuntimeException('Tariffler space identity conflicts with the catalog.');
        }
    }

    /** @param array<string, bool|string|null> $inherit */
    private function publish(
        PostgresConnection $db,
        string $space,
        CatalogVersion $version,
        ?string $baseId,
        array $inherit,
    ): string {
        $plan = $db->table('entitlements.trf_plans')->where('space_id', $space)->where('plan_key', $version->code);
        $db->table('entitlements.trf_plans')->insertOrIgnore([
            'space_id' => $space, 'id' => (string) Str::uuid7(), 'plan_key' => $version->code,
            'family_key' => $version->slot, 'title' => $version->title,
        ]);
        $row = $plan->first();
        if ($row === null || $row->family_key !== $version->slot || $row->title !== $version->title || $row->retired_at !== null) {
            throw new RuntimeException("Tariff plan drift for {$version->code}.");
        }
        $terms = [];
        foreach ($version->terms + $inherit as $key => $value) {
            $terms[$key] = [
                'featureId' => $this->ensureFeature($db, $space, $key, is_bool($value)),
                'ruleState' => match ($value) {
                    true => RuleState::Enabled,
                    false => RuleState::Denied,
                    null => RuleState::Unlimited,
                    default => RuleState::Limited,
                },
                'limitMinor' => is_string($value) ? $value : null,
                'overridePolicy' => OverridePolicy::Allowed,
            ];
        }
        $existing = $db->table('entitlements.trf_plan_versions')
            ->where('space_id', $space)->where('plan_id', $row->id)->where('version', 1)->first();
        if ($existing !== null) {
            $this->assertPublished($space, $existing->id, $baseId, $existing->base_version_id, $existing->state, $terms);

            return $existing->id;
        }

        $changes = array_filter(
            $terms,
            static fn (string $key): bool => array_key_exists($key, $version->terms) && (!array_key_exists($key, $inherit) || $inherit[$key] !== $version->terms[$key]),
            ARRAY_FILTER_USE_KEY,
        );
        $id = $this->store->createDraft($space, $row->id, 1, $baseId, $changes);
        $draft = $this->store->version($db, $space, $id) ?? throw new RuntimeException('Tariff draft disappeared.');
        $actor = new Ref('flexcrm', 'service', 'central');
        $source = new Ref('flexcrm', 'catalog', 'bootstrap');
        $action = PublishPlanVersion::ACTION;
        $operation = 'catalog:v1:'.$version->code;
        $input = $this->publisher->input($space, $id);
        $digest = AdminProof::digest($actor, $source, $space, $action, $id, $operation, $draft->draft_revision, $input);
        $proof = new AdminProof($actor, $source, $space, $action, $id, $operation, $digest, CommandJournal::now($db)->add(new DateInterval('PT60S')));
        $published = $this->guard->runGuarded(
            'tariffler.publish_plan_version',
            ['entitlements.trf_plan_versions'],
            fn () => $this->publisher->publish($space, $id, $draft->draft_revision, $operation, $proof),
            $db,
        );
        if ($published->resultRef !== $id) {
            throw new RuntimeException("Tariff publication failed for {$version->code}: {$published->rejection}.");
        }

        return $id;
    }

    /** @param array<string, array{featureId: string, ruleState: RuleState, limitMinor: ?string, overridePolicy: OverridePolicy}> $terms */
    private function assertPublished(string $space, string $id, ?string $baseId, ?string $existingBase, string $state, array $terms): void
    {
        $published = $this->store->terms($space, $id);
        if ($baseId !== $existingBase || $state !== 'published' || count($published) !== count($terms)) {
            throw new RuntimeException('Tariff catalog version drift.');
        }
        foreach ($published as $term) {
            $expected = $terms[$term->featureKey] ?? null;
            if ($expected === null || $expected['featureId'] !== $term->featureId || $expected['ruleState'] !== $term->ruleState
                || $expected['limitMinor'] !== $term->limitMinor || $expected['overridePolicy'] !== $term->overridePolicy) {
                throw new RuntimeException("Tariff rule drift for {$term->featureKey}.");
            }
        }
    }

    private function ensureFeature(PostgresConnection $db, string $space, string $key, bool $flag): string
    {
        $kind = $flag ? 'boolean' : 'metered';
        $criteria = ['space_id' => $space, 'feature_key' => $key, 'definition_version' => 1];
        $definition = [
            'kind' => $kind, 'requires_context' => false,
            'handler_id' => BuiltinFeatureEvaluator::ID, 'handler_version' => BuiltinFeatureEvaluator::VERSION,
            'config_schema_version' => '1',
        ];
        $schema = new Ref('flexcrm', 'schema', 'catalog-term-v1');
        $db->table('entitlements.trf_features')->insertOrIgnore(
            $criteria + $definition + ['id' => (string) Str::uuid7(), 'config_schema_ref' => $schema->key()],
        );
        $row = $db->table('entitlements.trf_features')->where($criteria)->first();
        if ($row === null || array_intersect_key((array) $row, $definition) !== $definition
            || Ref::fromKey($row->config_schema_ref)?->key() !== $schema->key()) {
            throw new RuntimeException("Tariff feature definition drift for {$key}.");
        }

        return $row->id;
    }
}
