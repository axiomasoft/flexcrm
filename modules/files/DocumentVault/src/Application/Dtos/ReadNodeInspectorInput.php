<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Dtos;

use FlexCrm\Sdk\Attributes\FromQuery;
use FlexCrm\Sdk\Attributes\FromRoute;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

final readonly class ReadNodeInspectorInput
{
    /** @param list<string> $sections */
    public function __construct(
        #[FromRoute] public string $node,
        #[FromQuery] public array $sections = ['properties', 'access'],
        #[FromQuery] public ?string $cursor = null,
    ) {
        if (!ReadDrivePageInput::uuid($node) || !array_is_list($sections) || !$sections
            || !array_all($sections, static fn ($value) => in_array($value, ['properties', 'access', 'activity', 'grants', 'shares', 'preview'], true))
            || count(array_unique($sections)) !== count($sections)
            || ($cursor !== null && (!in_array('activity', $sections, true) || !preg_match('/\A[A-Za-z0-9_-]{1,4096}\z/', $cursor)))) {
            throw new UnprocessableEntityHttpException();
        }
    }
}
