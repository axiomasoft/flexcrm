<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Presentation\Http\Controllers;

use DateTimeImmutable;
use FlexCrm\Modules\Calendar\Application\Services\PublicBookingHandler;
use FlexCrm\Modules\Calendar\Presentation\Http\Requests\CalendarRequest as Input;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final readonly class PublicBookingController
{
    public function __construct(private PublicBookingHandler $booking) {}

    public function slots(Request $request, string $token): JsonResponse
    {
        $window = Input::dates(Input::validated($request, Input::window(), true));

        return new JsonResponse($this->booking->slots($token, (string) $request->ip(), ...$window));
    }

    public function hold(Request $request, string $token): JsonResponse
    {
        $input = Input::validated($request, ['starts_at' => ['required', ...Input::INSTANT]]);

        return new JsonResponse($this->booking->hold($token, (string) $request->ip(), new DateTimeImmutable($input['starts_at'])), 201);
    }

    public function confirm(Request $request, string $token): JsonResponse
    {
        $input = Input::validated($request, [
            'id' => ['required', 'uuid'], 'hold_token' => ['required', 'regex:/\A[0-9a-f]{64}\z/'],
            'pdn_consent' => ['sometimes', 'boolean'], 'pdn_consent_version' => ['sometimes', 'string', 'max:100'],
        ]);
        $this->booking->confirm($token, (string) $request->ip(), $input['id'], $input['hold_token'],
            ($input['pdn_consent'] ?? false) === true, $input['pdn_consent_version'] ?? '');

        return new JsonResponse(['id' => $input['id'], 'status' => 'confirmed']);
    }
}
