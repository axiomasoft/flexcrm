<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Infrastructure\Persistence\Repositories;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\DocumentTemplates\Domain\Problems\DocumentTemplatesProblems;
use FlexCrm\Modules\DocumentTemplates\Domain\Template\TemplateCatalog;
use FlexCrm\Modules\DocumentTemplates\Domain\Template\TemplateDefinition;
use FlexCrm\Modules\DocumentTemplates\Domain\Template\TemplateEngine;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;

final readonly class PgTemplateCatalog implements TemplateCatalog
{
    private const string TEMPLATES = 'files.doc_templates';
    private const string VERSIONS = 'files.doc_template_versions';

    public function __construct(
        private DatabaseManager $database,
        private OfficeFilesTransactionContext $transaction,
        private VaultRenderDestinationRepository $vault,
    ) {}

    public function list(ScopeContext $scope, ?string $after): array
    {
        return $this->transaction->run($this->database->connection('pgsql'), $scope, function (Connection $db) use ($scope, $after): array {
            $query = $this->active($db, $scope)->where('t.created_by_user_id', $scope->actorId);
            if ($after !== null) {
                $query->where('t.id', '>', $after);
            }
            $rows = [];
            foreach ($query->orderBy('t.id')->limit(50)->get($this->columns()) as $row) {
                $rows[] = $this->fields($row);
            }

            return $rows;
        });
    }

    public function find(ScopeContext $scope, string $id): array
    {
        return $this->transaction->run($this->database->connection('pgsql'), $scope, function (Connection $db) use ($scope, $id): array {
            $row = $this->active($db, $scope)->where('t.id', $id)->first($this->columns())
                ?? throw DocumentTemplatesProblems::fromCode('template_not_found', 404);
            $this->vault->authorizeSource($scope, $row->source_node_id, $id);

            return $this->fields($row);
        });
    }

    public function save(ScopeContext $scope, ?string $id, TemplateDefinition $input, string $sha256): array
    {
        try {
            return $this->transaction->run($this->database->connection('pgsql'), $scope, function (Connection $db) use ($scope, $id, $input, $sha256): array {
                $this->vault->authorizeSource($scope, $input->node, $input->revision);
                if ($id === null) {
                    $id = (string) Str::uuid7();
                    $db->table(self::TEMPLATES)->insert([
                        'id' => $id, 'company_id' => $scope->scopeId, 'code' => $input->code, 'title' => $input->title,
                        'engine' => $input->engine->value, 'entity_scope' => $input->entityScope,
                        'is_system' => $input->engine === TemplateEngine::TypstSystem, 'created_by_user_id' => $scope->actorId,
                    ]);
                } else {
                    $current = $this->owned($db, $scope, $id)->lockForUpdate()->first()
                        ?? throw DocumentTemplatesProblems::fromCode('template_not_found', 404);
                    if ($current->code !== $input->code || $current->engine !== $input->engine->value || $current->entity_scope !== $input->entityScope) {
                        throw DocumentTemplatesProblems::fromCode('immutable_template_identity', 409);
                    }
                }
                $version = (string) Str::uuid7();
                $number = (int) $db->table(self::VERSIONS)->where('company_id', $scope->scopeId)->where('template_id', $id)->max('version_no') + 1;
                $db->table(self::VERSIONS)->insert([
                    'id' => $version, 'company_id' => $scope->scopeId, 'template_id' => $id, 'version_no' => $number,
                    'source_node_id' => $input->node, 'source_revision_id' => $input->revision, 'source_blob_sha256' => $sha256,
                    'schema_variables' => json_encode($input->variables, JSON_THROW_ON_ERROR),
                    'sanitizer_report' => '{"validated":true}', 'created_by_user_id' => $scope->actorId,
                ]);
                $this->owned($db, $scope, $id)->update([
                    'active_version_id' => $version, 'title' => $input->title, 'updated_at' => $db->raw('statement_timestamp()'),
                ]);
                $row = $this->active($db, $scope)->where('t.id', $id)->first($this->columns());

                return $this->fields($row ?? throw DocumentTemplatesProblems::fromCode('template_not_found', 404));
            });
        } catch (QueryException $failure) {
            if (($failure->errorInfo[0] ?? null) === '23505') {
                throw DocumentTemplatesProblems::fromCode('template_code_conflict', 409);
            }
            throw $failure;
        }
    }

    public function deactivate(ScopeContext $scope, string $id): void
    {
        $this->transaction->run($this->database->connection('pgsql'), $scope, function (Connection $db) use ($scope, $id): void {
            if ($this->owned($db, $scope, $id)->update(['is_active' => false, 'updated_at' => $db->raw('statement_timestamp()')]) !== 1) {
                throw DocumentTemplatesProblems::fromCode('template_not_found', 404);
            }
        });
    }

    private function active(Connection $db, ScopeContext $scope): Builder
    {
        return $db->table(self::TEMPLATES.' as t')->join(self::VERSIONS.' as v', static fn ($join) =>
            $join->on('v.id', 't.active_version_id')->on('v.company_id', 't.company_id')->on('v.template_id', 't.id'))
            ->where('t.company_id', $scope->scopeId)->where('t.is_active', true);
    }

    private function owned(Connection $db, ScopeContext $scope, string $id): Builder
    {
        return $db->table(self::TEMPLATES)->where('company_id', $scope->scopeId)->where('id', $id)
            ->where('created_by_user_id', $scope->actorId)->where('is_active', true);
    }

    /** @return list<string> */
    private function columns(): array
    {
        return ['t.id', 't.code', 't.title', 't.engine', 't.entity_scope', 'v.id as version_id', 'v.version_no', 'v.source_node_id', 'v.schema_variables'];
    }

    /** @return array<string,mixed> */
    private function fields(object $row): array
    {
        return [
            'id' => $row->id, 'code' => $row->code, 'title' => $row->title, 'engine' => $row->engine, 'entity_scope' => $row->entity_scope,
            'active_version_id' => $row->version_id, 'version_no' => (int) $row->version_no,
            'schema_variables' => json_decode($row->schema_variables, flags: JSON_THROW_ON_ERROR),
        ];
    }
}
