<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Presentation\Http\Controllers;

use FlexCrm\Modules\Sales\Application\Conversation\Actions\ConvertConversationAction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final readonly class ConvertConversationController
{
    public function __construct(private ConvertConversationAction $convert) {}

    public function __invoke(Request $request, string $id): JsonResponse
    {
        $input = CrmEndpointInput::body($request, [
            'version' => ['required', 'integer', 'between:1,2147483647'],
            'subject' => ['required', 'string', 'max:255'],
        ]);

        return CrmEndpointInput::json($this->convert->execute(strtolower($id), (int) $input['version'], $input['subject'],
            CrmEndpointInput::command($request, [$id, $input])));
    }
}
