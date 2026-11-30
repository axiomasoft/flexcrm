<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Presentation\Http\Requests;

use FlexCrm\Modules\OrgStructure\Application\Ports\OrgTransactionPort;
use FlexCrm\Modules\OrgStructure\Contracts\Data\OrgActorContext;
use FlexCrm\Modules\OrgStructure\Infrastructure\Persistence\PgConnectionResolver;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Resources\OrgResource;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Support\OpaqueCursorCodec;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;

final readonly class OrgRead
{
    private const array COLLECTIONS = [
        'companies' => ['org.org_companies', ['entry.id', 'entry.created_at', 'entry.updated_at', 'parent_company_id as parent_id', 'path as path_ltree',
            'entry.kind', 'entry.name', 'entry.short_name', 'entry.is_holding_root', 'entry.is_primary', 'entry.quota_freeze_status'], OrgResource::COMPANY],
        'departments' => ['org.org_departments', ['entry.id', 'entry.created_at', 'entry.updated_at', 'entry.company_id', 'entry.parent_id', 'path as path_ltree',
            'entry.name', 'entry.code', 'entry.head_user_id', 'entry.sort_order'], OrgResource::DEPARTMENT],
        'users' => ['org.org_users', ['entry.id', 'entry.created_at', 'entry.full_name', 'entry.status'], OrgResource::USER],
    ];

    public function __construct(
        private PgConnectionResolver $connections,
        private OrgTransactionPort $transactions,
        private OpaqueCursorCodec $cursors,
    ) {}

    public function page(Request $request, OrgActorContext $actor, string $collection): array
    {
        $limit = OrgRequest::limit($request);
        $scope = self::cursorScope($request, $actor, $collection);
        $cursor = $this->cursors->decode($request->query->all()['cursor'] ?? null, $scope);

        return $this->transactions->run(function () use ($collection, $limit, $scope, $cursor, $request): array {
            $rows = array_map($this->row(...), $this->cursors->select($this->query($collection), 'entry.created_at', 'entry.id', $cursor, $limit));
            $page = $this->cursors->page($rows, $limit, $scope, $cursor, static fn (array $row): array => [$row['created_at'], $row['id']]);
            $page['data'] = array_map(fn (array $row): array => $this->project($request, $collection, $row), $page['data']);

            return $page;
        });
    }

    public function tree(Request $request, string $collection): array
    {
        return $this->transactions->run(fn (): array => $this->query($collection)->orderBy('entry.path')->orderBy('entry.id')->get()
            ->map(fn (object $row): array => $this->project($request, $collection, $this->row($row)))->all());
    }

    public function one(string $collection, string $id, bool $lock = false): array
    {
        $query = $this->query($collection)->where('entry.id', $id);
        if ($lock) {
            $query->lockForUpdate();
        }
        $row = $query->first();
        if ($row === null) {
            throw new OrgProblem('resource_not_found', 404);
        }

        return $this->row($row);
    }

    public function project(Request $request, string $collection, array $row): array
    {
        return (new OrgResource($row, self::COLLECTIONS[$collection][2]))->resolve($request);
    }

    public static function cursorScope(Request $request, OrgActorContext $actor, string $collection): string
    {
        $proof = $request->attributes->get(OrgAccessProof::class);

        return hash('sha256', json_encode([
            $actor->accountId, $actor->companyId, $actor->actorId, $actor->activeRoleId, $actor->companyMode,
            $proof->principalType, $proof->principalId, $proof->accessEpoch, $collection,
        ], JSON_THROW_ON_ERROR));
    }

    public static function visibleUser(Builder $query): void
    {
        $query->whereExists(static function (Builder $member): void {
            $member->from('org.org_company_members as membership')->whereColumn('membership.user_id', 'entry.id')
                ->whereNull('membership.deleted_at')
                ->whereRaw("membership.company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])");
        });
    }

    private function query(string $collection): Builder
    {
        [$table, $columns] = self::COLLECTIONS[$collection];
        $query = $this->connections->connection()->table($table.' as entry')->select($columns)->whereNull('entry.deleted_at');
        if ($collection === 'users') {
            self::visibleUser($query);
        }

        return $query;
    }

    private function row(object $row): array
    {
        $values = get_object_vars($row);
        if (isset($values['quota_freeze_status'])) {
            $values['is_read_only'] = $values['quota_freeze_status'] !== 'active';
        }
        if (isset($values['updated_at'])) {
            $values['version'] = (int) (new \DateTimeImmutable($values['updated_at']))->format('Uu');
        }

        return $values;
    }
}
