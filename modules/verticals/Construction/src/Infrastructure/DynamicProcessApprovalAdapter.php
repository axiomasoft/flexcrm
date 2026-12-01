<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Infrastructure;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Verticals\Construction\Domain\ConstructionVerticalModule;
use Packman\Modules\Contracts\Lifecycle\EnableHook;
use Packman\Modules\Data\Lifecycle\ModuleRuntimeContext;

final readonly class DynamicProcessApprovalAdapter implements EnableHook
{
    public function __construct(private ConstructionVerticalModule $vertical, private ScopedDatabasePort $database) {}

    public function __invoke(ModuleRuntimeContext $ctx): void
    {
        foreach ($this->vertical->roleTemplates() as $template) {
            $ctx->records->claim($ctx->module, 'role', $template['slug'], $template);
        }
        $db = $this->database->connection();
        $company = $this->database->scope()->scopeId ?? throw new \RuntimeException('An active company is required.');
        foreach ($this->vertical->processTemplateDrafts() as $draft) {
            $db->table('tasks.proc_templates')->insertOrIgnore([
                'company_id' => $company, 'slug' => $draft['slug'], 'kind' => 'dag_workflow',
                'source' => 'vertical', 'vertical_key' => 'construction',
                'blueprint_json' => json_encode(['graph' => $draft['graph'], 'status' => 'draft'], JSON_THROW_ON_ERROR),
            ]);
            $id = $db->table('tasks.proc_templates')->where('company_id', $company)->where('slug', $draft['slug'])
                ->where('source', 'vertical')->where('vertical_key', 'construction')->value('id');
            if (!is_string($id)) {
                throw new \RuntimeException('Construction approval template slug is already owned.');
            }
            $ctx->records->claim($ctx->module, 'blueprint', $id, ['status' => 'draft']);
        }
    }
}
