<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Infrastructure\Vaulter;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Runtime\ConnectionHygiene;
use FlexCrm\Modules\DocumentTemplates\Domain\Render\RenderedArtifact;
use FlexCrm\Modules\DocumentTemplates\Domain\Problems\DocumentTemplatesProblems;
use FlexCrm\Modules\DocumentTemplates\Domain\Template\TemplateSourceReader;
use FlexCrm\Modules\DocumentVault\Contracts\BlobReader;
use FlexCrm\Modules\DocumentVault\Contracts\DownloadRepository;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\FilesScope;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final readonly class VaultTemplateSourceReader implements TemplateSourceReader
{
    public function __construct(
        private ConnectionHygiene $hygiene,
        private DownloadRepository $downloads,
        private BlobReader $blobs,
    ) {}

    public function read(ScopeContext $scope, string $node, string $revision): string
    {
        $this->hygiene->assertIdle();
        try {
            ['blob' => $blob] = $this->downloads->authorize(new FilesScope($scope), RenderActor::forScope($scope), $node, $revision);
        } catch (NotFoundHttpException) {
            throw DocumentTemplatesProblems::fromCode('template_source_unavailable', 404);
        }
        if ($blob->size < 1 || $blob->size > RenderedArtifact::MAX_BYTES) {
            throw DocumentTemplatesProblems::fromCode('template_source_size_exceeded');
        }
        $stream = $this->blobs->open($blob);
        try {
            $bytes = stream_get_contents($stream, $blob->size + 1);
            if ($bytes === false || strlen($bytes) !== $blob->size || !hash_equals($blob->sha256, hash('sha256', $bytes))) {
                throw DocumentTemplatesProblems::fromCode('template_source_changed');
            }

            return $bytes;
        } finally {
            fclose($stream);
        }
    }
}
