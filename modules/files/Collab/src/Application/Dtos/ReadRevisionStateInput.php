<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Application\Dtos;

use FlexCrm\Sdk\Attributes\FromQuery;
use FlexCrm\Sdk\Attributes\FromRoute;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

final readonly class ReadRevisionStateInput
{
    public function __construct(
        #[FromRoute] public string $id,
        #[FromQuery] public ?string $revisionId = null,
    ) {
        if (!Str::isUuid($id) || ($revisionId !== null && !Str::isUuid($revisionId))) {
            throw new UnprocessableEntityHttpException();
        }
    }

    public function validateRequest(Request $request): void
    {
        $query = $this->revisionId === null ? [] : ['revisionId' => $this->revisionId];
        if ($request->route('id') !== $this->id || $request->getContent() !== ''
            || $request->query() !== $query
            || (string) $request->server->get('QUERY_STRING') !== http_build_query($query)) {
            throw new UnprocessableEntityHttpException();
        }
    }
}
