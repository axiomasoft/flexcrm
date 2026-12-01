<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Tests;

use FlexCrm\Modules\DocumentTemplates\Application\Render\Actions\RunDocumentRenderAction;
use FlexCrm\Modules\DocumentTemplates\Domain\Render\DocumentRenderer;
use FlexCrm\Modules\DocumentTemplates\Domain\Render\RenderArtifactStore;
use FlexCrm\Modules\DocumentTemplates\Domain\Render\RenderClaim;
use FlexCrm\Modules\DocumentTemplates\Domain\Render\RenderEntitlements;
use FlexCrm\Modules\DocumentTemplates\Domain\Render\RenderJobStore;
use FlexCrm\Modules\DocumentTemplates\Domain\Template\TemplateEngine;
use FlexCrm\Modules\DocumentTemplates\Domain\Template\TemplateSourceReader;
use FlexCrm\Modules\DocumentTemplates\Domain\Template\TemplateVersion;
use FlexCrm\Modules\DocumentVault\Tests\FilesTestScope;
use PHPUnit\Framework\TestCase;

final class RunDocumentRenderActionTest extends TestCase
{
    public function testSettledJobDoesNotCallAnyExternalService(): void
    {
        $jobs = $this->createMock(RenderJobStore::class);
        $jobs->expects(self::once())->method('claim')->willReturn(null);
        $sources = $this->createMock(TemplateSourceReader::class);
        $sources->expects(self::never())->method('read');
        $entitlements = $this->createMock(RenderEntitlements::class);
        $entitlements->expects(self::never())->method('storageLimit');
        $renderer = $this->createMock(DocumentRenderer::class);
        $renderer->expects(self::never())->method('render');
        $artifacts = $this->createMock(RenderArtifactStore::class);
        $artifacts->expects(self::never())->method('save');

        new RunDocumentRenderAction($jobs, $entitlements, $sources, $renderer, $artifacts)
            ->execute(FilesTestScope::forCompany(), FilesTestScope::COMPANY);
    }

    public function testRevisionDigestMismatchFailsBeforeRenderingOrStaging(): void
    {
        $id = FilesTestScope::COMPANY;
        $version = new TemplateVersion($id, $id, 'contract', TemplateEngine::DeclarativeOoxml, $id, $id, hash('sha256', 'expected'));
        $claim = new RenderClaim($id, $id, $version, $id, $id, 'docx', '{}', null);
        $scope = FilesTestScope::forCompany();
        $jobs = $this->createMock(RenderJobStore::class);
        $jobs->expects(self::once())->method('claim')->with($scope, $id)->willReturn($claim);
        $jobs->expects(self::once())->method('fail')->with($scope, $claim, 'template_source_changed');
        $sources = $this->createStub(TemplateSourceReader::class);
        $sources->method('read')->willReturn('unexpected');
        $entitlements = $this->createStub(RenderEntitlements::class);
        $entitlements->method('storageLimit')->willReturn('1000');
        $renderer = $this->createMock(DocumentRenderer::class);
        $renderer->expects(self::never())->method('render');
        $artifacts = $this->createMock(RenderArtifactStore::class);
        $artifacts->expects(self::never())->method('save');

        new RunDocumentRenderAction($jobs, $entitlements, $sources, $renderer, $artifacts)->execute($scope, $id);
    }
}
