<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Infrastructure\Typst;

use FlexCrm\Modules\DocumentTemplates\Domain\Problems\DocumentTemplatesProblems;
use FlexCrm\Modules\DocumentTemplates\Domain\Render\RenderedArtifact;
use FlexCrm\Modules\DocumentTemplates\Domain\Sanitizer\TypstTemplateValidator;
use FlexCrm\Modules\DocumentTemplates\Domain\Template\TemplateEngine;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\LibreOffice\RendererSandbox;

final readonly class TypstTemplateRenderer
{
    private const array FORMS = ['upd-5.03', 'ks-2', 'ks-3', 't-13', 'invoice', 'ep-stamp'];

    private const array CONSTRUCTION_FORMS = ['ks2_okud_0322005_v1', 'ks3_okud_0322006_v1'];

    public function __construct(
        private TypstTemplateValidator $validator,
        private TiptapTypstDocument $tiptap,
        private RendererSandbox $sandbox,
    ) {}

    public function validate(TemplateEngine $engine, string $code, string $source): void
    {
        $this->inputs($engine, $code, $source);
    }

    public function render(TemplateEngine $engine, string $code, string $source, string $snapshot): string
    {
        return $this->sandbox->run([
            '/usr/local/bin/typst', 'compile', '--pdf-standard', 'a-2b', '--ignore-system-fonts',
            '--font-path', '/usr/share/fonts/flexcrm', '--root', '/work/job',
            '/work/job/source.typ', '-',
        ], $this->inputs($engine, $code, $source) + ['snapshot.json' => $snapshot], RenderedArtifact::MAX_BYTES);
    }

    /** @return array<string,string> */
    private function inputs(TemplateEngine $engine, string $code, string $source): array
    {
        if ($engine === TemplateEngine::TiptapTypst) {
            return $this->tiptap->compile($source);
        }
        $this->validator->assertSafe($source);
        $directory = match (true) {
            in_array($code, self::CONSTRUCTION_FORMS, true) => dirname(__DIR__, 3).'/resources/typst/construction',
            in_array($code, self::FORMS, true) => __DIR__.'/typst-templates',
            default => throw DocumentTemplatesProblems::fromCode('template_security_violation'),
        };
        if (file_get_contents($directory.'/'.$code.'.typ') !== $source) {
            throw DocumentTemplatesProblems::fromCode('template_security_violation');
        }

        return ['source.typ' => $source];
    }
}
