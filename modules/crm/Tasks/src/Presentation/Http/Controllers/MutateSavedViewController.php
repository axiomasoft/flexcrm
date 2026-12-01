<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Presentation\Http\Controllers;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Tasks\Infrastructure\Panels\FlexCrmSavedViewAdapter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Packman\Context\Data\ScopeRef;
use Packman\Data\Laravel\JsonDocuments;
use Packman\Panels\SavedViews\Data\SaveViewInput;
use Packman\Panels\SavedViews\Data\ViewContext;
use Packman\Panels\SavedViews\Data\ViewScope;
use Symfony\Component\HttpFoundation\Response;

final readonly class MutateSavedViewController
{
    public function __construct(
        private ScopedDatabasePort $database,
        private FlexCrmSavedViewAdapter $views,
        private JcsCanonicalizer $canonicalizer,
    ) {}

    public function save(Request $request, ?string $id = null): Response
    {
        $command = $this->command($request, $id);
        $input = json_decode($request->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $rules = [
            'entity_handle' => ['required', 'string', 'regex:/\A(?:tsk\.task|sp\.(?!entity\z)[a-z][a-z0-9_]{0,62})\z/'],
            'kind' => ['required', 'string', 'max:64'],
            'name' => ['required', 'array', 'min:1', 'max:32'],
            'config' => ['required', 'array'],
            'shared' => ['sometimes', 'boolean'],
        ];
        if ($id !== null) {
            $rules['expected_revision'] = ['required', 'integer', 'between:1,2147483647'];
        }
        if (!is_array($input) || array_diff_key($input, $rules) !== []
            || Validator::make($input, $rules + ['name.*' => ['required', 'string', 'max:255']])->fails()) {
            throw self::invalid();
        }
        [$context, $workspace] = $this->context();
        $shared = (bool) ($input['shared'] ?? false);
        $scope = new ViewScope($input['entity_handle'], $workspace, $shared ? null : 'user', $shared ? null : $context->actorId);
        $reference = $this->views->save($context, new SaveViewInput(
            $id, (string) ($input['expected_revision'] ?? '0'), $scope, $input['kind'], $input['name'],
            JsonDocuments::capture($input['config']),
        ), $command);

        return (new SavedViewResource($reference))->response()->setStatusCode($id === null ? 201 : 200);
    }

    public function delete(Request $request, string $id): Response
    {
        $this->command($request, $id);
        if (!in_array($request->getContent(), ['', '{}'], true)) {
            throw self::invalid();
        }
        [$context] = $this->context();
        $this->views->delete($context, $id);

        return new Response(status: 204);
    }

    /** @return array{ViewContext, string} */
    private function context(): array
    {
        $scope = $this->database->run($this->database->scope(...));
        if ($scope->actorId === null || $scope->scopeId === null || $scope->scopeMode->isSystem()) {
            throw new WireError('authorization_denied', 403, 'Saved views require an admitted workspace and user.');
        }

        return [new ViewContext(new ScopeRef($scope->accountId), 'user', $scope->actorId), $scope->scopeId];
    }

    /** @return array{key: string, hash: string} */
    private function command(Request $request, ?string $id): array
    {
        $key = $request->headers->all('Idempotency-Key');
        $body = $request->getContent();
        if (count($key) !== 1 || !preg_match('/\A[!-~]{1,128}\z/', $key[0]) || strlen($body) > 65536) {
            throw self::invalid();
        }
        try {
            $canonical = $this->canonicalizer->canonicalize($body === '' ? '{}' : $body, zeroFloat: true);
        } catch (\InvalidArgumentException|\JsonException) {
            throw self::invalid();
        }

        return ['key' => $key[0], 'hash' => hash('sha256', $request->method().':'.$id.':'.$canonical)];
    }

    private static function invalid(): WireError
    {
        return new WireError('validation_failed', 422, 'Invalid saved view request.');
    }
}
