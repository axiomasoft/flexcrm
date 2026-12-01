<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Domain;

use FlexCrm\Modules\VerticalHost\Contracts\VerticalModuleContract;
use FlexCrm\Modules\VerticalHost\Contracts\VerticalTombstoneResolverPort;
use FlexCrm\Verticals\Construction\Infrastructure\DynamicProcessApprovalAdapter;
use FlexCrm\Verticals\Construction\Infrastructure\Eloquent\ConstructionRepository;
use Packman\Modules\Contracts\Definition\ModuleDefinition;
use Packman\Modules\Data\Lifecycle\ModuleManifest;

final class ConstructionVerticalModule extends ModuleDefinition implements VerticalModuleContract
{
    public function manifest(): ModuleManifest
    {
        return ModuleManifest::make('flexcrm/construction')->title('Construction')->tablePrefix('cns')
            ->onEnable(DynamicProcessApprovalAdapter::class);
    }

    public function moduleManifest(): ModuleManifest
    {
        return $this->manifest();
    }

    public function schemaSetName(): string
    {
        return 'vert-construction';
    }

    public function tariffSlot(): string
    {
        return 'app:construction';
    }

    public function roleTemplates(): array
    {
        $permissions = [
            'cns_project_director' => self::metadata()['permissions'],
            'cns_foreman' => ['cns.object.view', 'cns.work_order.view', 'cns.work.record', 'cns.request.create'],
            'cns_pto_engineer' => ['cns.object.view', 'cns.work_order.view', 'cns.work.record', 'cns.ks_act.view', 'cns.ks_act.create'],
            'cns_estimator' => ['cns.object.view', 'cns.estimate.view', 'cns.estimate.validate', 'cns.estimate.edit'],
            'cns_procurement' => ['cns.object.view', 'cns.request.create', 'cns.request.approve', 'cns.work_order.view', 'cns.work_order.create'],
            'cns_subcontractor_viewer' => ['cns.object.view', 'cns.work_order.view', 'cns.work.record', 'cns.ks_act.view', 'cns.ks_act.create'],
        ];

        $templates = [];
        foreach ($permissions as $slug => $grants) {
            $templates[] = [
                'slug' => $slug, 'clone_to_customize' => true, 'base_classification' => $slug,
                'data_scope' => $slug === 'cns_subcontractor_viewer' ? 'own' : 'company',
                'permissions' => $grants,
            ];
        }

        return $templates;
    }

    public function processTemplateDrafts(): array
    {
        $roles = ['cns_foreman', 'cns_pto_engineer', 'cns_procurement', 'cfo'];
        $nodes = [['id' => 'start', 'type' => 'start']];
        $edges = [];
        $previous = 'start';
        foreach ($roles as $role) {
            $nodes[] = ['id' => $role, 'type' => 'approval', 'approvers' => [['type' => 'role', 'role' => $role]]];
            $edges[] = ['from' => $previous, 'to' => $role];
            $previous = $role;
        }
        $nodes[] = ['id' => 'end', 'type' => 'end'];
        $edges[] = ['from' => $previous, 'to' => 'end'];

        return [[
            'slug' => 'cns_request_approval', 'status' => 'draft',
            'approval_chain' => $roles, 'graph' => ['nodes' => $nodes, 'edges' => $edges],
        ]];
    }

    public function driveProfiles(): array
    {
        return self::metadata()['drive_profiles'];
    }

    public function discussionEntityTypes(): array
    {
        return self::metadata()['discussion_entity_types'];
    }

    public function mcpToolDefinitions(): array
    {
        return array_map(static fn (string $name): array => ['name' => $name], self::metadata()['mcp_tools']);
    }

    public function tombstoneResolver(): VerticalTombstoneResolverPort
    {
        return app(ConstructionRepository::class);
    }

    public static function metadata(): array
    {
        $manifest = file_get_contents(__DIR__.'/../../manifest.json');
        if ($manifest === false) {
            throw new \RuntimeException('Construction manifest is unavailable.');
        }

        return json_decode($manifest, true, flags: JSON_THROW_ON_ERROR);
    }
}
