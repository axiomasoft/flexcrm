<?php

declare(strict_types=1);

namespace App\Workspace;

use App\Tenancy\SpaAssertionHttpAdmission;
use FlexCMS\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\Access\Application\Workspace\WorkspaceAccess;
use FlexCrm\Modules\Collab\Infrastructure\Vaulter\CollaborationDrainSnapshot;
use FlexCrm\Modules\Collab\Infrastructure\Workspace\CompanyOffice;
use FlexCrm\Modules\DocumentVault\Infrastructure\Workspace\CompanyDisk;
use FlexCrm\Modules\Messenger\Infrastructure\Workspace\Discussions;
use FlexCrm\Modules\Organization\Application\Workspace\LocalStaff;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\ControlPlaneClaims;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgLocalPolicy;
use FlexCrm\Modules\Organization\Application\Workspace\TeamDirectory;
use FlexCrm\Modules\Organization\Contracts\AccessProof;
use FlexCrm\Modules\Organization\Contracts\Data\OrgActorContext;
use FlexCrm\Modules\Organization\Contracts\DepartmentTreeService;
use FlexCrm\Modules\Projects\Application\Workspace\ProjectDirectory;
use FlexCrm\Modules\Provisioning\Infrastructure\Workspace\LocalStaffIdentity;
use FlexCrm\Modules\Tasks\Application\Workspace\WorkList;
use FlexCrm\Modules\Tasks\Domain\Task\TaskRuleViolation;
use FlexCrm\Modules\Tasks\Domain\Task\TaskTransition;
use FlexCMS\Sdk\Operations\OperationContext;
use FlexCMS\Sdk\ValueObjects\UuidV7 as SdkUuidV7;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\PostgresConnection;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Vaulter\Collaboration\Configuration\CollaborationOptions;
use Vaulter\Collaboration\Drain\DrainState;
use Vaulter\Drive\Models\Drive;

final readonly class WorkspaceController
{
    public const PROJECT = 'project';
    public const TASK = 'task';

    private const DISK_WRITES = ['folder', 'document', 'document-rename', 'upload', 'document-comment', 'document-reply', 'document-resolve', 'document-ai'];
    public const DISK = ['drive', 'document-session', 'document-info', 'document-comments', 'download', ...self::DISK_WRITES];

    public function __construct(private ScopedDatabasePort $db, private SpaAssertionHttpAdmission $admission) {}

    public function hub(Request $request, string $operation): JsonResponse
    {
        $proof = $request->attributes->get(AccessProof::REQUEST_ATTRIBUTE);
        $node = $request->attributes->get('workspace.hub.node');
        abort_unless($proof instanceof AccessProof && is_string($node), 403);
        if (in_array($operation, ['append', 'commands/settle', 'checkpoint'], true)) {
            app(DrainState::class)->assertAccepting();
            app()->instance(DrainState::class, CollaborationDrainSnapshot::forHub(app('cache'), app(CollaborationOptions::class), true));
        }
        $scope = $this->db->run(fn () => $this->crm($proof, 'document-session', []));
        $reply = $this->disk($proof, $scope['write'])->handle($proof->companyId(), $proof->actorId(), $scope['projects'], 'hub',
            ['id' => $node, 'operation' => $operation]);

        return $reply['response'];
    }

    public function __invoke(Request $request, string $action = 'index'): JsonResponse
    {
        $proof = $request->attributes->get(AccessProof::REQUEST_ATTRIBUTE);
        abort_unless($proof instanceof AccessProof && $proof->principalType() === 'spa', 403);
        if ($request->header('FlexCrm-Company-Id') !== $proof->companyId()
            || $request->header('FlexCrm-Active-Role') !== $proof->roleId()) {
            return $this->error(409, 'Рабочий контекст изменился. Обновите страницу.');
        }

        if (in_array($action, [self::PROJECT, 'member'], true)) {
            return $this->error(409, 'Создавайте проекты и меняйте состав участников в карточке проекта.');
        }

        try {
            $input = $this->validated($request, $action);
            if ($action === 'employee') {
                $result = $this->employee($request, $proof, $input);
                $this->prepareSpace($proof, 'company', $proof->companyId());

                return new JsonResponse($result, 201, ['Cache-Control' => 'no-store']);
            }
            $result = $this->db->run(fn () => $this->crm($proof, $action, $input));
            if ($action === 'transition') {
                $keys = $request->headers->all('Idempotency-Key');
                abort_if(count($keys) > 1 || ($keys !== [] && !OperationContext::isValidIdempotencyKey($keys[0])), 422);
                $context = new OperationContext(
                    appId: 'crm',
                    accountId: SdkUuidV7::fromString($proof->accountId()), activeScopeId: SdkUuidV7::fromString($proof->companyId()),
                    scopeMode: 'scoped', visibleScopeIds: [$proof->companyId()], actorId: SdkUuidV7::fromString($proof->actorId()),
                    activeRoleId: SdkUuidV7::fromString($proof->roleId()), scopePath: null, licensedAppSlots: [],
                    policyEpoch: $proof->policyEpoch(), operationId: SdkUuidV7::fromString(\FlexCMS\Kernel\Identifiers\UuidV7::generate()),
                    idempotencyKey: $keys[0] ?? null, traceparent: '00-'.bin2hex(random_bytes(16)).'-'.bin2hex(random_bytes(8)).'-01',
                    deadline: hrtime(true) + 5_000_000_000, channel: 'rest',
                );
                app(WorkList::class)->transition($proof, $input['id'], $input['version'], TaskTransition::from($input['action']), $input['reason'] ?? null, $context);
            }
            // No cell connection or object storage I/O while the CRM transaction is open.
            if ($action === self::TASK) {
                $this->prepareSpace($proof, $action, $result['id']);
            }
            if (in_array($action, ['threads', 'thread', 'send'], true)) {
                $store = new Discussions($this->cell($proof, 'messenger'));
                $result = $store->handle($proof->companyId(), $proof->actorId(), $result, $action, $input);
            }
            if (in_array($action, self::DISK, true)) {
                $result = $this->disk($proof, $result['write'])->handle($proof->companyId(), $proof->actorId(), $result['projects'], $action, $input);
            }

            if ($action === 'document-session') {
                HubAdmission::remember($request, $result, $input['id']);
                $result['endpoint'] = '/collaboration';
            }

            return new JsonResponse($result, 200, ['Cache-Control' => 'no-store']);
        } catch (TaskRuleViolation $e) {
            return $this->error($e->status, 'Переход в этот статус недоступен.');
        } catch (HttpExceptionInterface $e) {
            return $this->error($e->getStatusCode(), match ($e->getStatusCode()) {
                403 => 'У активной роли нет доступа.',
                404 => 'Объект не найден или доступ отозван.',
                412 => 'Другой участник уже изменил название. Нажмите Esc, чтобы увидеть его вариант.',
                409 => match ($action) {
                    'document-rename' => 'В этой папке уже есть объект с таким именем.',
                    'document-reply', 'document-resolve' => 'Обсуждение изменилось. Проверьте его состояние.',
                    default => 'Данные изменились или имя уже занято. Обновите список.',
                },
                default => 'Проверьте введённые данные.',
            });
        }
    }

    private function disk(AccessProof $actor, bool $write = false): CompanyDisk
    {
        $db = $this->cell($actor, 'files');

        $storage = realpath(storage_path());
        if ($storage === false) {
            throw new \RuntimeException('Local Workspace storage is unavailable.');
        }

        return new CompanyDisk($db, dirname($storage).'/internal_files',
            static fn (Drive $drive) => new CompanyOffice($drive, $actor->actorId(), $write));
    }

    /** The persisted subject IDs also let first access retry each resource independently. */
    private function prepareSpace(AccessProof $actor, string $kind, string $id): void
    {
        $company = $actor->companyId();
        $user = $actor->actorId();
        if ($actor->allows('messenger.chats.read')) {
            try {
                $subjects = $this->db->run(fn () => $this->crm($actor, 'thread', ['kind' => $kind, 'id' => $id]));
                (new Discussions($this->cell($actor, 'messenger')))->handle($company, $user, $subjects, 'threads', []);
            } catch (\Throwable $e) {
                logger()->warning('Workspace discussion initialization deferred', ['subject' => $id, 'exception_type' => $e::class]);
            }
        }
        if ($kind !== self::TASK && $actor->allows('files.objects.read')) {
            try {
                $projects = $this->db->run(fn () => $this->crm($actor, 'drive', [])['projects']);
                $this->disk($actor)->handle($company, $user, array_filter($projects, fn ($project) => $project->id === $id), 'drive', []);
            } catch (\Throwable $e) {
                logger()->warning('Workspace folder initialization deferred', ['subject' => $id, 'exception_type' => $e::class]);
            }
        }
    }

    /**
     * @param array<string, mixed> $input
     * @return array{id: string}
     */
    private function employee(Request $request, AccessProof $actor, #[\SensitiveParameter] array $input): array
    {
        $email = mb_strtolower(trim($input['email']));
        $identity = new LocalStaffIdentity();
        $staff = app(LocalStaff::class);
        $claims = app(ControlPlaneClaims::class)->capture($request);
        $policy = app(OrgLocalPolicy::class);
        $policy->preloadKeys($actor->accountId());
        $invite = $staff->reserve($actor, $input['operation'], $email, fn () => $policy->limit($actor->accountId(), 'org.seats.max'));
        $id = $invite['id'];
        if (! $invite['accepted']) {
            $identity->prepare($id, $input['name'], $email, $input['password']);
            $staff->accept($claims, $invite, $input['name'], $email);
        }
        // Retry an unconfirmed Identity activation even if Organization already committed.
        $identity->activate($id, $actor->accountId(), $actor->companyId());

        return ['id' => $id];
    }

    private function error(int $status, string $detail): JsonResponse
    {
        return new JsonResponse(['status' => $status, 'title' => 'Рабочая область', 'detail' => $detail, 'type' => 'about:blank'], $status, ['Cache-Control' => 'no-store']);
    }

    private function cell(AccessProof $actor, string $cell): PostgresConnection
    {
        $db = $this->admission->workspaceConnection($actor, $cell);
        if ($cell === 'files') {
            // Laravel installs its dispatcher on first resolution. Bind the transaction
            // listener afterwards so the second upload transaction also restores scope.
            config(['database.connections.workspace_files' => ['driver' => 'pgsql']]);
            DB::extend('workspace_files', static fn () => $db);
            if (DB::connection('workspace_files') !== $db) {
                throw new \LogicException('The Files connection changed during the request.');
            }
        }
        $events = new Dispatcher;
        $db->setEventDispatcher($events);
        $events->listen(TransactionBeginning::class, static function () use ($actor, $db, $cell) {
            if ($db->transactionLevel() !== 1) {
                return;
            }
            if ($cell === 'files') {
                $db->statement('SET LOCAL search_path TO pg_catalog, files');
            }
            $company = $actor->companyId();
            $db->getPdo()->prepare("SELECT set_config('flexcrm.account_id',?,true),set_config('flexcrm.actor_id',?,true),
                    set_config('flexcrm.active_role_id',?,true),set_config('flexcrm.company_id',?,true),
                    set_config('flexcrm.active_company_id',?,true),set_config('flexcrm.visible_company_ids',?,true),
                    set_config('flexcrm.company_mode','scoped',true),set_config('vaulter.tenant_id',?,true)")->execute(
                [$actor->accountId(), $actor->actorId(), $actor->roleId(), $company, $company, '{'.$company.'}', $company]);
        });

        return $db;
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, string $action): array
    {
        $parent = ['parent' => 'nullable|uuid'];
        $name = ['name' => 'required|string|max:180|not_regex:~[/\\\\\x00-\x1f]~'];
        $thread = ['kind' => 'required|in:company,project,task', 'id' => 'required|uuid'];
        $rules = match ($action) {
            'view' => [
                'view' => 'required|in:tasks,task,projects,project,options,team,people,drive',
                'id' => 'required_if:view,task,project|uuid',
                'project' => 'nullable|uuid', 'q' => 'nullable|string|max:200',
                'page' => 'integer|between:1,1000000', 'size' => 'integer|between:1,100',
                'role' => 'in:all,self,author', 'status' => 'in:all,open,late,done', 'sort' => 'in:due',
            ],
            'index', 'threads' => [],
            'thread' => $thread + ['before' => 'nullable|integer|min:1'],
            'send' => $thread + ['text' => 'required|string|max:5000', 'client_id' => 'required|uuid'],
            'drive' => $parent,
            'folder' => $parent + $name,
            'document' => $parent + ['name' => 'sometimes|'.$name['name']],
            'document-rename' => $name + ['id' => 'required|uuid', 'sequence' => 'required|integer|min:0'],
            'upload' => $parent + $name + ['data' => 'required|string|max:6990510', 'operation' => 'required|uuid'],
            'document-comment' => [
                'id' => 'required|uuid', 'body' => 'required|string|max:4000', 'quote' => 'required|string|max:512',
                'start' => 'required|string|max:128|regex:~^[A-Za-z0-9+/]+={0,2}$~',
                'end' => 'required|string|max:128|regex:~^[A-Za-z0-9+/]+={0,2}$~',
            ],
            'document-reply' => ['id' => 'required|uuid', 'thread' => 'required|uuid', 'body' => 'required|string|max:4000'],
            'document-resolve' => [
                'id' => 'required|uuid', 'thread' => 'required|uuid', 'version' => 'required|integer|min:0', 'resolved' => 'required|boolean',
            ],
            'document-ai' => ['id' => 'required|uuid', 'prompt' => 'required|string|max:2000', 'selection' => 'nullable|string|max:8000'],
            'download', 'document-session', 'document-info', 'document-comments' => ['id' => 'required|uuid'],
            self::PROJECT => ['title' => 'required|string|max:140'],
            'member' => ['user' => 'required|uuid', 'project' => 'required|uuid', 'enabled' => 'required|boolean'],
            'employee' => ['name' => 'required|string|max:140', 'email' => 'required|email|max:254', 'password' => 'required|string|min:12|max:120', 'operation' => 'required|uuid'],
            'assignment' => ['user' => 'required|uuid', 'role' => 'required|uuid', 'enabled' => 'required|boolean', 'all_projects' => 'required|boolean', 'chat_write' => 'required|boolean', 'disk_write' => 'required|boolean', 'task_submit' => 'sometimes|boolean'],
            'department' => $parent + $name,
            'department-member' => ['department' => 'required|uuid', 'user' => 'required|uuid'],
            self::TASK => ['title' => 'required|string|max:255', 'description' => 'nullable|string|max:10000',
                'assignee_id' => 'required|uuid', 'project_id' => 'nullable|uuid', 'due_at' => 'nullable|date',
                'priority' => 'required|integer|between:1,3', 'requires_acceptance' => 'required|boolean'],
            'transition' => ['id' => 'required|uuid', 'version' => 'required|integer|min:1',
                'action' => 'required|in:start,pause,resume,complete,submit,accept,reject,cancel', 'reason' => 'nullable|string|max:2000'],
            default => abort(404),
        };
        $validator = Validator::make($request->json()->all(), $rules);
        abort_if($validator->fails(), 422);

        return $validator->validated();
    }

    /** Bounded read models for the local workspace. The original unfiltered index stays available. */
    private function readView(
        AccessProof $actor,
        WorkspaceAccess $access,
        TeamDirectory $team,
        ProjectDirectory $directory,
        array $rights,
        array $input,
    ): array {
        $view = $input['view'];
        $size = (int) ($input['size'] ?? 50);
        $work = app(WorkList::class);
        $users = $team->users();
        $projects = [];
        $result = [];
        if ($view === 'projects') {
            $page = $directory->page($rights['all_projects'], trim($input['q'] ?? ''), (int) ($input['page'] ?? 1), $size);
            $projects = $page['items'];
            $counts = $work->countsByProject($actor, array_keys($projects));
            foreach ($projects as $project) {
                $project->task_count = (int) ($counts[$project->id] ?? 0);
            }
            $result = ['total' => $page['total'], 'size' => $size];
            $users = array_intersect_key($users, array_flip(array_column($projects, 'owner_user_id')));
        } elseif ($view !== 'people') {
            $projects = $directory->visible($rights['all_projects'], in_array($view, ['options', 'team', 'project'], true),
                $view === 'project' ? $input['id'] : null);
        }
        if ($view === 'tasks' || $view === 'task') {
            $wide = $access->companyScope('tasks.task.view');
            if ($view === 'tasks') {
                $result = $work->page($actor, $projects, $users, $wide, $input, $size) + ['size' => $size];
            } else {
                $result['tasks'] = array_values($work->visible($actor, array_keys($projects), $wide, $input['id']));
                $projects = array_intersect_key($projects, array_flip(array_filter(array_column($result['tasks'], 'project_id'))));
            }
            $ids = [...array_column($result['tasks'], 'author_id'), ...array_column($result['tasks'], 'assignee_id')];
            $users = array_intersect_key($users, array_flip($ids));
        } elseif ($view === 'team') {
            $result = ['departments' => array_values($team->departments())] + $access->directory();
        }

        return $result + [
            'actor' => $actor->actorId(), 'company' => $actor->companyId(), 'permissions' => $actor->effectivePermissions(),
            'users' => array_values($users), 'projects' => array_values($projects),
            'tasks' => [], 'departments' => [], 'assignments' => [], 'roles' => [],
        ] + $rights;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<array-key, mixed>
     */
    private function crm(AccessProof $actor, string $action, array $input): array
    {
        $db = $this->db->connection();
        $access = new WorkspaceAccess($db, $actor);
        $directory = new ProjectDirectory($db, $actor);
        $team = new TeamDirectory($db, $actor);
        $rights = $access->rights();
        if ($action === 'view') {
            return $this->readView($actor, $access, $team, $directory, $rights, $input);
        }
        $chat = in_array($action, ['threads', 'thread', 'send'], true);
        if ($chat) {
            abort_unless($actor->allows('messenger.chats.read'), 403);
        }
        $needsTasks = in_array($action, ['index', 'transition', 'threads'], true) || ($input['kind'] ?? '') === self::TASK;
        $needsProjects = $needsTasks || in_array($action, ['member', self::TASK, ...self::DISK], true)
            || ($input['kind'] ?? '') === self::PROJECT;
        $projects = $needsProjects ? $directory->visible($rights['all_projects']) : [];
        $work = app(WorkList::class);
        $users = $action === 'index' || $action === self::TASK || isset($input['user']) ? $team->users() : [];
        $tasks = $needsTasks ? $work->visible($actor, array_keys($projects), $access->companyScope('tasks.task.view'), $input['id'] ?? null) : [];
        if (isset($input['user'])) {
            abort_unless(isset($users[$input['user']]), 404);
        }

        switch ($action) {
            case 'index':
                return [
                    'actor' => $actor->actorId(), 'company' => $actor->companyId(),
                    'users' => array_values($users), 'departments' => array_values($team->departments()),
                    'projects' => array_values($directory->withChannelLinks($projects)), 'tasks' => array_values($tasks),
                    'permissions' => $actor->effectivePermissions(),
                ] + $rights + $access->directory();
            case 'assignment':
                $access->change($input['user'], $input['role'], $input['enabled'], array_intersect_key($input, $rights));
                break;
            case 'department':
            case 'department-member':
                abort_unless($actor->allows('org.departments.manage'), 403);
                $tree = app(DepartmentTreeService::class);
                $context = new OrgActorContext($actor->accountId(), $actor->companyId(), 'scoped', $actor->actorId(), $actor->roleId());
                if ($action === 'department') {
                    $node = $tree->createDepartment($context, $actor->companyId(), $input['name'], $input['parent'] ?? null);

                    return ['id' => $node->id];
                }
                abort_unless(isset($team->departments()[$input['department']]), 404);
                $tree->assignMember($context, $actor->companyId(), $input['department'], $input['user']);
                break;
            case self::TASK:
                abort_unless(isset($users[$input['assignee_id']]), 404);
                abort_if((bool) $input['requires_acceptance'] && ! $actor->allows('tasks.task.accept'), 403);
                if (isset($input['project_id'])) {
                    $project = $projects[$input['project_id']] ?? abort(404);
                    abort_unless($actor->actorId() === $input['assignee_id'] || in_array($input['assignee_id'], $project->members, true), 403);
                }
                if (isset($input['due_at'])) {
                    $input['due_at'] = (new \DateTimeImmutable($input['due_at']))->format(DATE_ATOM);
                }

                return ['id' => $work->create($actor, $input)];
            case 'transition':
                abort_unless(isset($tasks[$input['id']]), 404);
                $work->assertTransition($actor, TaskTransition::from($input['action']), $rights['task_submit']);
                break;
            case 'threads':
            case 'thread':
            case 'send':
                $subjects = ['company:'.$actor->companyId() => ['kind' => 'company', 'id' => $actor->companyId(), 'title' => 'Общий чат']];
                foreach ($projects as $project) {
                    if ($project->chat_space_id === null) {
                        continue;
                    }
                    $subjects[self::PROJECT.':'.$project->id] = [
                        'kind' => self::PROJECT, 'id' => $project->id,
                        'title' => $project->title, 'channel' => $project->chat_space_id,
                    ];
                }
                foreach ($tasks as $task) {
                    $subjects[self::TASK.':'.$task->id] = ['kind' => self::TASK, 'id' => $task->id, 'title' => $task->title];
                }
                if ($action !== 'threads') {
                    $key = $input['kind'].':'.$input['id'];
                    abort_unless(isset($subjects[$key]), 404);
                    if ($action === 'send') {
                        abort_unless($rights['chat_write'], 403);
                    }

                    return [$subjects[$key]];
                }

                return array_values($subjects);
            default:
                abort_unless($actor->allows('files.objects.read'), 403);
                if (in_array($action, self::DISK_WRITES, true)) {
                    abort_unless($rights['disk_write'], 403);
                }

                $legacy = array_filter($projects, static fn (object $project) => $project->drive_id !== null);

                return ['projects' => array_values($legacy), 'write' => $rights['disk_write']];
        }

        return ['ok' => true];
    }
}
