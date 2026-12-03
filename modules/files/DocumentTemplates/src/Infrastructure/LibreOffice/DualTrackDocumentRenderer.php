<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Infrastructure\LibreOffice;

use FlexCrm\Modules\DocumentTemplates\Domain\Render\DocumentRenderer;
use FlexCrm\Modules\DocumentTemplates\Domain\Render\RenderClaim;
use FlexCrm\Modules\DocumentTemplates\Domain\Render\RenderedArtifact;
use FlexCrm\Modules\DocumentTemplates\Domain\Problems\DocumentTemplatesProblems;
use FlexCrm\Modules\DocumentTemplates\Domain\Template\TemplateEngine;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Ooxml\OoxmlTemplateRenderer;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Typst\TypstTemplateRenderer;

final readonly class DualTrackDocumentRenderer implements DocumentRenderer
{
    public function __construct(
        private TypstTemplateRenderer $typst,
        private OoxmlTemplateRenderer $ooxml,
        private LibreOfficePdfExporter $pdf,
    ) {}

    public function validate(TemplateEngine $engine, string $code, string $source): void
    {
        if ($engine === TemplateEngine::DeclarativeOoxml) {
            $this->ooxml->validate($source);
        } else {
            $this->typst->validate($engine, $code, $source);
        }
    }

    public function render(RenderClaim $claim, string $source): RenderedArtifact
    {
        $engine = $claim->template->engine;
        if ($engine === TemplateEngine::DeclarativeOoxml) {
            $docx = $this->ooxml->render($source, $claim->snapshot);
            if ($claim->format === 'docx') {
                return new RenderedArtifact($docx, 'docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document');
            }
            $pdf = $this->pdf->export($docx);
        } else {
            if ($claim->format === 'docx') {
                throw DocumentTemplatesProblems::fromCode('unsupported_render_format');
            }
            $pdf = $this->typst->render($engine, $claim->template->code, $source, $claim->snapshot);
        }
        if (!str_starts_with($pdf, '%PDF-1.7')
            || preg_match('~(?:<pdfaid:part>\s*2\s*</pdfaid:part>|pdfaid:part=["\']2["\'])~', $pdf) !== 1
            || preg_match('~(?:<pdfaid:conformance>\s*[Bb]\s*</pdfaid:conformance>|pdfaid:conformance=["\'][Bb]["\'])~', $pdf) !== 1) {
            throw DocumentTemplatesProblems::fromCode('renderer_invalid_pdf', 503);
        }

        return new RenderedArtifact($pdf, 'pdf', 'application/pdf');
    }
}
