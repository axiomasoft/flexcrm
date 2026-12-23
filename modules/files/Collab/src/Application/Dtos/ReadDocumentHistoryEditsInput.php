<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Application\Dtos;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\Sdk\Attributes\FromQuery;
use FlexCrm\Sdk\Attributes\FromRoute;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

final readonly class ReadDocumentHistoryEditsInput
{
    public function __construct(
        #[FromRoute] public string $id,
        #[FromQuery] public string $toRevisionId = '',
        #[FromQuery] public ?string $fromRevisionId = null,
    ) {
        if (!UuidV7::isValid($this->id) || !UuidV7::isValid($this->toRevisionId)
            || ($this->fromRevisionId !== null && !UuidV7::isValid($this->fromRevisionId))) {
            throw new UnprocessableEntityHttpException('Valid document and revision UUIDs are required.');
        }
    }

    public function validateRequest(Request $request): void
    {
        if (array_diff(array_keys($request->query()), ['toRevisionId', 'fromRevisionId']) !== []) {
            throw new UnprocessableEntityHttpException('Unexpected query parameters.');
        }
    }
}
