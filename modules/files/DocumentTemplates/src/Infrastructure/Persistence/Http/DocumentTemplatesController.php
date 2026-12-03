<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Infrastructure\Persistence\Http;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Runtime\Http\ProblemProjector;
use FlexChassis\Runtime\Http\ProblemProjectorConfig;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\DocumentTemplates\Application\Template\Actions\SaveDocumentTemplateAction;
use FlexCrm\Modules\DocumentTemplates\Contracts\DocumentTemplateCatalog;
use FlexCrm\Modules\DocumentTemplates\Contracts\RenderRequestDto;
use FlexCrm\Modules\DocumentTemplates\Domain\Problems\DocumentTemplatesProblems;
use FlexCrm\Modules\DocumentTemplates\Domain\Render\RenderEntitlements;
use FlexCrm\Modules\DocumentTemplates\Domain\Template\TemplateCatalog;
use FlexCrm\Modules\DocumentTemplates\Domain\Template\TemplateDefinition;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Vaulter\RenderActor;
use FlexCrm\Modules\DocumentVault\Infrastructure\Http\RequireFilesScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use JsonException;
use stdClass;
use Symfony\Component\HttpFoundation\Response;

final readonly class DocumentTemplatesController
{
    public function __construct(
        private DocumentTemplateCatalog $renders,
        private TemplateCatalog $templates,
        private SaveDocumentTemplateAction $save,
        private RenderEntitlements $entitlements,
        private JcsCanonicalizer $jcs,
    ) {}

    public function index(Request $request): Response
    {
        return $this->respond(function () use ($request): array {
            $scope = $this->scope($request);
            $after = $request->query('after');

            return ['data' => $this->templates->list($scope, $after === null ? null : RenderRequestDto::uuid($after))];
        });
    }

    public function show(Request $request, string $id): Response
    {
        return $this->respond(fn (): array => $this->templates->find($this->scope($request), $id));
    }

    public function store(Request $request): Response
    {
        return $this->respond(fn (): array => $this->save->execute($this->scope($request), null,
            TemplateDefinition::fromObject($this->body($request))), 201);
    }

    public function update(Request $request, string $id): Response
    {
        return $this->respond(fn (): array => $this->save->execute($this->scope($request), $id,
            TemplateDefinition::fromObject($this->body($request))));
    }

    public function destroy(Request $request, string $id): Response
    {
        return $this->respond(function () use ($request, $id): array {
            $this->templates->deactivate($this->scope($request), $id);

            return [];
        }, 204);
    }

    public function render(Request $request, string $id): Response
    {
        return $this->respond(function () use ($request, $id): array {
            [$scope] = RequireFilesScope::resolve($request);
            $body = $this->body($request);
            $key = $request->header('Idempotency-Key');
            if ($key !== null) {
                if (isset($body->idempotency_key) && $body->idempotency_key !== $key) {
                    throw DocumentTemplatesProblems::fromCode('invalid_render_request');
                }
                $body->idempotency_key = $key;
            }

            return $this->renders->render($scope, RenderRequestDto::fromObject($body, $this->jcs, $id))->fields();
        }, 202);
    }

    public function status(Request $request, string $job): Response
    {
        return $this->respond(function () use ($request, $job): array {
            [$scope] = RequireFilesScope::resolve($request);

            return $this->renders->status($scope, $job)->fields();
        });
    }

    private function scope(Request $request): ScopeContext
    {
        [$scope] = RequireFilesScope::resolve($request);
        RenderActor::forScope($scope);
        $this->entitlements->storageLimit($scope->accountId);

        return $scope;
    }

    private function body(Request $request): stdClass
    {
        $raw = $request->getContent();
        if (strlen($raw) > 1_100_000) {
            throw DocumentTemplatesProblems::fromCode('render_input_size_exceeded', 413);
        }
        $decoded = json_decode($this->jcs->canonicalize($raw, zeroFloat: true), flags: JSON_THROW_ON_ERROR);

        return $decoded instanceof stdClass ? $decoded : throw DocumentTemplatesProblems::fromCode('invalid_render_request');
    }

    /** @param callable(): array<string,mixed> $action */
    private function respond(callable $action, int $status = 200): Response
    {
        $headers = ['Cache-Control' => 'no-store'];
        try {
            $data = $action();

            return $status === 204 ? new Response('', 204, $headers) : new JsonResponse($data, $status, $headers);
        } catch (DomainProblem $failure) {
            return (new ProblemProjector(new ProblemProjectorConfig(errorUrnPrefix: 'urn:flexcrm:error:')))
                ->toRestResponse($failure, bin2hex(random_bytes(16)));
        } catch (InvalidArgumentException|JsonException) {
            return (new ProblemProjector(new ProblemProjectorConfig(errorUrnPrefix: 'urn:flexcrm:error:')))
                ->toRestResponse(DocumentTemplatesProblems::fromCode('invalid_render_request'), bin2hex(random_bytes(16)));
        }
    }
}
