<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Presentation\Http\Requests;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use Illuminate\Foundation\Http\FormRequest;

final class MessengerRequest extends FormRequest
{
    public function access(): MessengerAccess
    {
        $access = $this->attributes->get(MessengerAccess::class);

        return $access instanceof MessengerAccess
            ? $access
            : throw new DomainProblem(ProblemCategory::Authorization, 'messenger.access_denied', 'Messenger access denied.');
    }

    public function authorize(): bool
    {
        return $this->attributes->get(MessengerAccess::class) instanceof MessengerAccess;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return match ($this->route()?->getName()) {
            'comms.direct' => ['recipient_id' => ['required', 'uuid']],
            'comms.channels.index' => ['after' => ['sometimes', 'uuid']],
            'comms.channels.store' => [
                'type' => ['required', 'in:group_dm,team_public,team_private,announcement'],
                'title' => ['required', 'string', 'max:255'],
            ],
            'comms.messages.index' => ['cursor' => ['sometimes', 'string', 'max:512']],
            'comms.messages.store' => [
                'body' => ['required', 'string', 'max:4000'],
                'client_message_id' => ['required', 'string', 'max:128'],
            ],
            'comms.messages.search' => [
                'q' => ['required', 'string', 'max:256'],
                'cursor' => ['sometimes', 'string', 'max:512'],
            ],
            'comms.messages.edit' => [
                'body' => ['required', 'string', 'max:4000'],
                'revision' => ['required', 'integer', 'min:1'],
            ],
            'comms.messages.remove' => ['revision' => ['required', 'integer', 'min:1']],
            'comms.reactions.set' => [
                'emoji' => ['required', 'string', 'max:16'],
                'present' => ['required', 'boolean'],
                'operation_id' => ['required', 'uuid'],
            ],
            'comms.members.change' => [
                'role' => ['present', 'nullable', 'in:participant,moderator'],
                'history_visible' => ['required', 'boolean'],
            ],
            'comms.messages.read' => ['message_id' => ['required', 'uuid']],
            'comms.reactions.store' => ['emoji' => ['required', 'string', 'max:16']],
            'comms.polls.store' => [
                'question' => ['required', 'string', 'max:255'],
                'options' => ['required', 'array', 'list', 'min:2', 'max:10'],
                'options.*' => ['required', 'string', 'max:255', 'distinct'],
                'client_message_id' => ['required', 'string', 'max:128'],
            ],
            'comms.attachments.store' => [
                'file' => ['required', 'file', 'max:102400'],
                'voice' => ['sometimes', 'boolean'],
                'operation_id' => ['required', 'uuid:7'],
                'message_id' => ['required', 'uuid'],
            ],
            default => [],
        };
    }

    protected function failedValidation(\Illuminate\Contracts\Validation\Validator $validator): never
    {
        throw new \Illuminate\Http\Exceptions\HttpResponseException(new \Illuminate\Http\JsonResponse([
            'type' => '/problems/validation_failed',
            'title' => 'Unprocessable Content',
            'status' => 422,
            'code' => 'validation_failed',
            'errors' => $validator->errors(),
        ], 422, ['Content-Type' => 'application/problem+json']));
    }
}
