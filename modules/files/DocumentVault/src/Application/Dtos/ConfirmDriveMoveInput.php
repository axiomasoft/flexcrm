<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Dtos;

use FlexCrm\Sdk\Attributes\FromRoute;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/** Both operations use the same transition. Only confirmation accepts the sealed preview. */
final readonly class ConfirmDriveMoveInput
{
    public function __construct(
        #[FromRoute] public string $node,
        public string $targetId,
        public string $sourceEtag,
        public string $targetEtag,
        public ?string $confirmation = null,
    ) {
        if (!ReadDrivePageInput::uuid($node) || !ReadDrivePageInput::uuid($targetId)
            || !preg_match('/\A"[\x21\x23-\x7e]{1,200}"\z/', $sourceEtag)
            || !preg_match('/\A"[\x21\x23-\x7e]{1,200}"\z/', $targetEtag)
            || ($confirmation !== null && !preg_match('/\A[A-Za-z0-9_-]{1,4096}\z/', $confirmation))) {
            throw new UnprocessableEntityHttpException();
        }
    }

    public function validateRequest(Request $request, bool $confirm): void
    {
        $body = $request->json()->all();
        $expected = ['targetId' => $this->targetId, 'sourceEtag' => $this->sourceEtag, 'targetEtag' => $this->targetEtag];
        if ($confirm) {
            $expected['confirmation'] = $this->confirmation;
        }
        if ($confirm !== ($this->confirmation !== null) || $request->route('node') !== $this->node
            || $request->query() !== [] || count($expected) !== count($body)
            || !array_all($expected, static fn ($value, $key) => ($body[$key] ?? null) === $value)) {
            throw new UnprocessableEntityHttpException();
        }
    }
}
