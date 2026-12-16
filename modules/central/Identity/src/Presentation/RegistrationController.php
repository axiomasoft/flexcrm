<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Presentation;

use FlexCrm\Modules\Identity\Application\Actions\RequestRegistrationAction;
use FlexCrm\Modules\Identity\Application\Actions\VerifyRegistrationAction;
use FlexCrm\Modules\Identity\Domain\Problems\IdentityProblems;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use SensitiveParameter;

final readonly class RegistrationController
{
    public function __construct(
        private RequestRegistrationAction $requestRegistration,
        private VerifyRegistrationAction $verifyRegistration,
    ) {}

    public function register(Request $request): JsonResponse
    {
        $input = self::validateBody($request, ['email' => 'required|string|email|max:254']);
        $this->requestRegistration->execute($input['email']);

        return response()->json(['status' => 'accepted'], 202);
    }

    public function verify(#[SensitiveParameter] Request $request): JsonResponse
    {
        $input = self::validateBody($request, [
            'token' => 'required|string|size:64',
            'full_name' => 'required|string|max:200',
            'password' => 'required|string|min:12|max:1024|confirmed',
            'password_confirmation' => 'required|string|max:1024',
        ]);
        $this->verifyRegistration->execute($input['token'], $input['full_name'], $input['password']);

        return response()->json(['status' => 'email_verified'], 201);
    }

    /** @param array<string, string> $rules @return array<string, string> */
    private static function validateBody(#[SensitiveParameter] Request $request, array $rules): array
    {
        if (!$request->isJson() || $request->query() !== []) {
            throw IdentityProblems::validationFailed('Registration requires a JSON body.');
        }
        $body = $request->json()->all();
        if (array_diff_key($body, $rules) !== []) {
            throw IdentityProblems::validationFailed();
        }

        return Validator::make($body, $rules)->validate();
    }
}
