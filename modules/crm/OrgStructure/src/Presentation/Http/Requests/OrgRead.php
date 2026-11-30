<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Presentation\Http\Requests;

use FlexCrm\Modules\OrgStructure\Contracts\AccessProofContract;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgTransactionPort;
use FlexCrm\Modules\OrgStructure\Contracts\Data\OrgActorContext;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgDirectoryRepositoryPort;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Resources\OrgResource;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Support\OpaqueCursorCodec;
use Illuminate\Http\Request;

final readonly class OrgRead
{
    private const array PROJECTIONS = [
        'companies' => OrgResource::COMPANY,
        'departments' => OrgResource::DEPARTMENT,
        'users' => OrgResource::USER,
    ];

    public function __construct(
        private OrgDirectoryRepositoryPort $directory,
        private OrgTransactionPort $transactions,
        private OpaqueCursorCodec $cursors,
    ) {}

    public function page(Request $request, OrgActorContext $actor, string $collection): array
    {
        $limit = OrgRequest::limit($request);
        $scope = self::cursorScope($request, $actor, $collection);
        $cursor = $this->cursors->decode($request->query->all()['cursor'] ?? null, $scope);

        return $this->transactions->run(function () use ($collection, $limit, $scope, $cursor, $request): array {
            $rows = $this->directory->page($collection, $cursor, $limit);
            $page = $this->cursors->page($rows, $limit, $scope, $cursor, static fn (array $row): array => [$row['created_at'], $row['id']]);
            $page['data'] = array_map(fn (array $row): array => $this->project($request, $collection, $row), $page['data']);

            return $page;
        });
    }

    public function tree(Request $request, string $collection): array
    {
        return $this->transactions->run(fn (): array => array_map(
            fn (array $row): array => $this->project($request, $collection, $row),
            $this->directory->tree($collection),
        ));
    }

    public function one(string $collection, string $id, bool $lock = false): array
    {
        return $this->directory->one($collection, $id, $lock)
            ?? throw new OrgProblem('resource_not_found', 404);
    }

    public function project(Request $request, string $collection, array $row): array
    {
        return (new OrgResource($row, self::PROJECTIONS[$collection]))->resolve($request);
    }

    public static function cursorScope(Request $request, OrgActorContext $actor, string $collection): string
    {
        $proof = $request->attributes->get(AccessProofContract::REQUEST_ATTRIBUTE);

        return hash('sha256', json_encode([
            $actor->accountId, $actor->companyId, $actor->actorId, $actor->activeRoleId, $actor->companyMode,
            $proof->principalType(), $proof->principalId(), $proof->accessEpoch(), $collection,
        ], JSON_THROW_ON_ERROR));
    }
}
