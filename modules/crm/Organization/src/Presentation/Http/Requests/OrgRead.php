<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Presentation\Http\Requests;

use FlexCrm\Modules\Organization\Domain\Problems\OrganizationProblems;
use FlexCrm\Modules\Organization\Contracts\AccessProof;
use FlexCrm\Modules\Organization\Application\Ports\OrgTransaction;
use FlexCrm\Modules\Organization\Contracts\Data\OrgActorContext;
use FlexCrm\Modules\Organization\Application\Ports\OrgDirectoryRepository;
use FlexCrm\Modules\Organization\Presentation\Http\Resources\OrgResource;
use FlexCrm\Modules\Organization\Presentation\Http\Support\OpaqueCursorCodec;
use Illuminate\Http\Request;

final readonly class OrgRead
{
    private const array PROJECTIONS = [
        'companies' => OrgResource::COMPANY,
        'departments' => OrgResource::DEPARTMENT,
        'users' => OrgResource::USER,
    ];

    public function __construct(
        private OrgDirectoryRepository $directory,
        private OrgTransaction $transactions,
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
            ?? throw OrganizationProblems::fromCode('resource_not_found', 404);
    }

    public function project(Request $request, string $collection, array $row): array
    {
        return (new OrgResource($row, self::PROJECTIONS[$collection]))->resolve($request);
    }

    public static function cursorScope(Request $request, OrgActorContext $actor, string $collection): string
    {
        $proof = $request->attributes->get(AccessProof::REQUEST_ATTRIBUTE);

        return hash('sha256', json_encode([
            $actor->accountId, $actor->companyId, $actor->actorId, $actor->activeRoleId, $actor->companyMode,
            $proof->principalType(), $proof->principalId(), $proof->accessEpoch(), $collection,
        ], JSON_THROW_ON_ERROR));
    }
}
