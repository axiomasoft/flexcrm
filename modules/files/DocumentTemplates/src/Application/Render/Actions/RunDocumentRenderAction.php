<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Application\Render\Actions;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\DocumentTemplates\Domain\Problems\DocumentTemplatesProblems;
use FlexCrm\Modules\DocumentTemplates\Domain\Render\DocumentRenderer;
use FlexCrm\Modules\DocumentTemplates\Domain\Render\RenderArtifactStore;
use FlexCrm\Modules\DocumentTemplates\Domain\Render\RenderEntitlements;
use FlexCrm\Modules\DocumentTemplates\Domain\Render\RenderJobStore;
use FlexCrm\Modules\DocumentTemplates\Domain\Template\TemplateSourceReader;
use FlexCrm\Modules\DocumentVault\Domain\Upload\UploadRefusal;

final readonly class RunDocumentRenderAction
{
    public function __construct(
        private RenderJobStore $jobs,
        private RenderEntitlements $entitlements,
        private TemplateSourceReader $sources,
        private DocumentRenderer $renderer,
        private RenderArtifactStore $artifacts,
    ) {}

    public function execute(ScopeContext $scope, string $job): void
    {
        $started = hrtime(true);
        $claim = $this->jobs->claim($scope, $job);
        if ($claim === null) {
            return;
        }

        try {
            $limit = $this->entitlements->storageLimit($scope->accountId);
            $source = $this->sources->read($scope, $claim->template->node, $claim->template->revision);
            if (!hash_equals($claim->template->sha256, hash('sha256', $source))) {
                throw DocumentTemplatesProblems::fromCode('template_source_changed');
            }
            $artifact = $this->renderer->render($claim, $source);
            $this->artifacts->save($scope, $claim, $artifact, $limit, $started + 210_000_000_000);
        } catch (DomainProblem $failure) {
            $legacy = $failure->legacyV1Code() ?? $failure->errorCode;
            if ($failure->httpStatus() >= 500 || in_array($legacy, ['render_storage_busy', 'render_lease_expired'], true)) {
                throw $failure;
            }
            $this->jobs->fail($scope, $claim, $legacy);
        } catch (UploadRefusal $failure) {
            if ($failure->status >= 500) {
                throw $failure;
            }
            $this->jobs->fail($scope, $claim, $failure->problem);
        }
    }
}
