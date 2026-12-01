<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Template\Services;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Entitlements\LocalEntityCapPort;
use FlexCrm\Modules\AccessControl\Contracts\AccessPipelinePort;
use FlexCrm\Modules\AccessControl\Contracts\FieldPolicyEnforcerPort;
use FlexCrm\Modules\Tasks\Application\Task\Services\TaskAccess;
use FlexCrm\Modules\Tasks\Application\Template\Ports\TaskTemplateRepository;
use FlexCrm\Modules\Tasks\Domain\Task\TaskRuleViolation;
use FlexCrm\Modules\Tasks\Domain\Template\TaskTemplateTree;
use FlexCrm\Modules\Tasks\Domain\Template\TemplateNode;
use LogicException;

final readonly class TaskTemplateService
{
    public const string PERMISSION = 'tsk.project.manage';
    public const string QUOTA = 'tasks.templates.max';
    private const array BLUEPRINT_FIELDS = [
        'title', 'nodes', 'nodes.node_key', 'nodes.parent_node_key', 'nodes.title', 'nodes.relative_start_offset_min',
        'nodes.relative_due_offset_min', 'nodes.calendar_mode', 'nodes.intra_dependencies_json',
        'nodes.intra_dependencies_json.predecessor_node_key', 'nodes.intra_dependencies_json.dependency_type',
        'nodes.intra_dependencies_json.lag_minutes',
    ];

    public function __construct(
        private ScopedDatabasePort $db,
        private AccessPipelinePort $access,
        private FieldPolicyEnforcerPort $fields,
        private LocalEntityCapPort $caps,
        private TaskTemplateRepository $templates,
    ) {}

    public function create(string $title, TaskTemplateTree $tree): string
    {
        $title = self::title($title);
        [$company, $actor] = $this->identity();
        $grant = $this->access->prepare(
            self::PERMISSION, self::BLUEPRINT_FIELDS, feature: TaskAccess::FEATURE,
            input: ['title' => $title, 'nodes' => self::nodeFields($tree)],
            resource: self::facts($company, $actor),
        );
        $cap = $this->caps->prepare($grant->accountId, 'tasks.template.create', self::QUOTA, $grant->policyEpoch);

        return $this->access->execute($grant, function () use ($company, $actor, $title, $tree, $cap): string {
            $cap->assertAndIncrement($company, self::QUOTA);

            return $this->templates->create($company, $actor, $title, $tree);
        });
    }

    /** @return array<string, mixed> */
    public function read(string $id): array
    {
        [$company, $template, $tree] = $this->snapshot($id);
        $grant = $this->access->prepare(
            self::PERMISSION, ['id', 'version', ...self::BLUEPRINT_FIELDS],
            feature: TaskAccess::FEATURE, resource: self::facts($company, $template['author_id']),
        );

        return $this->access->execute($grant, function () use ($company, $template, $tree, $grant): array {
            $this->assertCurrent($company, $template);
            unset($template['author_id']);

            return $this->fields->projectRead($grant->fields, $template + [
                'nodes' => self::nodeFields($tree ?? throw new LogicException('A template tree is required.')),
            ]);
        });
    }

    public function replace(string $id, int $version, string $title, TaskTemplateTree $tree): void
    {
        $title = self::title($title);
        [$company, $template] = $this->snapshot($id, includeTree: false);
        $grant = $this->access->prepare(
            self::PERMISSION, self::BLUEPRINT_FIELDS, feature: TaskAccess::FEATURE,
            input: ['title' => $title, 'nodes' => self::nodeFields($tree)],
            resource: self::facts($company, $template['author_id']),
        );
        if ($template['version'] !== $version) {
            throw self::stale();
        }
        $this->access->execute($grant, function () use ($company, $template, $title, $tree): void {
            $this->assertCurrent($company, $template, lock: true);
            $this->templates->replace($company, $template['id'], $title, $tree);
        });
    }

    public function archive(string $id): void
    {
        [$company, $template] = $this->snapshot($id, includeTree: false);
        $grant = $this->access->prepare(
            self::PERMISSION, [], feature: TaskAccess::FEATURE, input: [], resource: self::facts($company, $template['author_id']),
        );
        $cap = $this->caps->prepare($grant->accountId, 'tasks.template.archive', self::QUOTA, $grant->policyEpoch);
        $this->access->execute($grant, function () use ($company, $template, $cap): void {
            $this->assertCurrent($company, $template, lock: true);
            $cap->assertAndIncrement($company, self::QUOTA, -1);
            $this->templates->archive($company, $template['id']);
        });
    }

    /** @return array{string, array{id: string, title: string, author_id: string, version: int}, TaskTemplateTree|null} */
    public function snapshot(string $id, bool $includeTree = true): array
    {
        [$company] = $this->identity();

        return $this->db->run(fn (): array => [
            $company, $this->templates->find($company, $id),
            $includeTree ? $this->templates->tree($company, $id) : null,
        ]);
    }

    /** @param array{id: string, title: string, author_id: string, version: int} $snapshot */
    public function assertCurrent(string $company, array $snapshot, bool $lock = false): void
    {
        if ($this->templates->find($company, $snapshot['id'], $lock) !== $snapshot) {
            throw self::stale();
        }
    }

    /** @return array{company_id: string, owner_id: string} */
    public static function facts(string $company, string $owner): array
    {
        return ['company_id' => $company, 'owner_id' => $owner];
    }

    /** @return array{string, string} */
    private function identity(): array
    {
        $scope = $this->db->run($this->db->scope(...));
        if ($scope->scopeId === null || $scope->actorId === null) {
            throw TaskRuleViolation::denied('authorization_denied', 'An active company and actor are required.');
        }

        return [$scope->scopeId, $scope->actorId];
    }

    /** @return list<array<string, mixed>> */
    private static function nodeFields(TaskTemplateTree $tree): array
    {
        return array_map(static fn (TemplateNode $node): array => $node->fields(), $tree->nodes);
    }

    private static function title(string $title): string
    {
        if (trim($title) === '' || mb_strlen($title) > 255) {
            throw TaskRuleViolation::invalidInput('Invalid template title.', 'validation_failed');
        }

        return trim($title);
    }

    private static function stale(): TaskRuleViolation
    {
        return TaskRuleViolation::conflict('stale_version', 'The template changed. Refresh and retry.');
    }
}
