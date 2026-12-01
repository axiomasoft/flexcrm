<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Presentation\Http\Controllers;

use FlexChassis\Wire\WireError;
use FlexCrm\Modules\VerticalHost\Application\DisableVerticalHandler;
use FlexCrm\Modules\VerticalHost\Application\EnableVerticalHandler;
use FlexCrm\Modules\VerticalHost\Application\ExportVerticalDataHandler;
use FlexCrm\Modules\VerticalHost\Application\PurgeVerticalHandler;
use FlexCrm\Modules\VerticalHost\Application\UpgradeVerticalHandler;
use FlexCrm\Modules\VerticalHost\Contracts\VerticalDescriptor;
use FlexCrm\Modules\VerticalHost\Infrastructure\VerticalRegistry;
use FlexCrm\Modules\VerticalHost\Presentation\Http\Requests\VerticalRequest;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class VerticalLifecycleController
{
    public function __construct(
        private VerticalRegistry $registry,
        private VerticalRequest $admission,
        private Container $container,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->admission->proof($request);

        return new JsonResponse(['data' => array_values(array_map(
            static fn (VerticalDescriptor $descriptor): array => [
                'slug' => $descriptor->slug, 'name' => $descriptor->name, 'version' => $descriptor->version,
                'slot' => $descriptor->slot, 'rest_prefix' => $descriptor->restPrefix,
            ],
            $this->registry->all(),
        ))]);
    }

    public function enable(Request $request, string $slug): Response
    {
        $proof = $this->admission->owner($request);
        $vertical = $this->vertical($slug);
        ($this->container->make(EnableVerticalHandler::class))($vertical, $proof);

        return new Response(status: 204);
    }

    public function disable(Request $request, string $slug): Response
    {
        $this->admission->owner($request);
        $vertical = $this->vertical($slug);
        ($this->container->make(DisableVerticalHandler::class))($vertical);

        return new Response(status: 204);
    }

    public function upgrade(Request $request, string $slug): Response
    {
        $proof = $this->admission->owner($request);
        $vertical = $this->vertical($slug);
        ($this->container->make(UpgradeVerticalHandler::class))($vertical, $proof);

        return new Response(status: 204);
    }

    public function purge(Request $request, string $slug): Response
    {
        $proof = $this->admission->owner($request);
        $vertical = $this->vertical($slug);
        $operationId = $this->admission->operationId($request);
        ($this->container->make(PurgeVerticalHandler::class))($vertical, $this->admission->filesContext($proof), $operationId);

        return new Response(status: 204);
    }

    public function export(Request $request, string $slot, ExportVerticalDataHandler $handler): JsonResponse
    {
        $proof = $this->admission->owner($request);
        $id = $handler($this->vertical(substr($slot, 4)), $proof);

        return new JsonResponse(['export_id' => $id], 202);
    }

    private function vertical(string $slug): VerticalDescriptor
    {
        return $this->registry->get($slug) ?? throw new WireError('vertical_not_found', 404, 'Unknown vertical.');
    }
}
