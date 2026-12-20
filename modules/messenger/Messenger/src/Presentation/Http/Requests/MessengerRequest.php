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
            'comms.attachments.store' => $this->isJson() ? [
                'operation_id' => ['required', 'uuid:7'],
                'message_id' => ['required', 'uuid'],
                'node_id' => ['required', 'uuid'],
                'mode' => ['required', 'in:live,pin'],
                'revision_id' => ['required_if:mode,pin', 'prohibited_unless:mode,pin', 'uuid'],
            ] : [
                'node_id' => ['missing'], 'mode' => ['missing'], 'revision_id' => ['missing'],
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

    public static function reference(\Illuminate\Http\Request $request, bool $entity): array
    {
        $invalid = new DomainProblem(ProblemCategory::Validation, 'messenger.invalid_attachment_payload', 'Invalid attachment.');
        if (!$request->isJson() || $request->query->count() || $request->allFiles() !== []) {
            throw $invalid;
        }
        try {
            (new \FlexChassis\Kernel\Json\JcsCanonicalizer())->canonicalize($request->getContent());
        } catch (\Throwable) {
            throw $invalid;
        }
        $body = $request->json()->all();
        $fields = $entity ? ['operationId', 'nodeId', 'mode', 'revisionId'] : ['operation_id', 'node_id', 'mode', 'revision_id', 'message_id'];
        if (array_diff(array_keys($body), $fields) || !in_array($body['mode'] ?? null, ['pin', 'live'], true)
            || array_key_exists($fields[3], $body) !== ($body['mode'] === 'pin')) {
            throw $invalid;
        }
        $id = $body[$fields[0]] ?? '';
        $node = $body[$fields[1]] ?? '';
        $revision = $body[$fields[3]] ?? null;
        if (!\Illuminate\Support\Str::isUuid($id, 7) || !\Illuminate\Support\Str::isUuid($node)
            || ($body['mode'] === 'pin' && !\Illuminate\Support\Str::isUuid($revision))
            || $request->headers->all('Idempotency-Key') !== [$id]) {
            throw $invalid;
        }

        return ['operationId' => strtolower($id), 'nodeId' => strtolower($node), 'mode' => $body['mode'],
            'revisionId' => $revision === null ? null : strtolower($revision)];
    }
}
