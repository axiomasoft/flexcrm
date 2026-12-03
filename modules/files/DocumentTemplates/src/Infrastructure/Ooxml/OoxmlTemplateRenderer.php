<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Infrastructure\Ooxml;

use FlexCrm\Modules\DocumentTemplates\Domain\Problems\DocumentTemplatesProblems;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\LibreOffice\RendererSandbox;

final readonly class OoxmlTemplateRenderer
{
    public function __construct(
        private OoxmlSanitizer $sanitizer,
        private OoxmlPartCompiler $compiler,
        private RendererSandbox $sandbox,
    ) {}

    public function validate(string $bytes): void
    {
        $this->sanitizer->inspect($bytes);
    }

    public function render(string $bytes, string $snapshot): string
    {
        return $this->sanitizer->pack($this->merge($bytes, $snapshot));
    }

    /** @return array<string,string> */
    private function merge(string $bytes, string $snapshot): array
    {
        $parts = $this->sanitizer->inspect($bytes);
        $inputs = [];
        $size = 0;
        foreach ($parts as $name => $xml) {
            if (preg_match('~\Aword/.+\.xml\z~i', $name) !== 1) {
                continue;
            }
            $root = SafeOoxmlXml::parse($xml)->documentElement;
            if ($root === null || !str_contains($root->textContent, '{')) {
                continue;
            }
            if (($size += strlen($xml)) > 2_097_152) {
                throw DocumentTemplatesProblems::fromCode('template_security_violation');
            }
            $inputs[$name] = $this->compiler->compile($root);
        }
        if ($inputs === []) {
            return $parts;
        }
        $json = json_encode([
            'parts' => array_values($inputs), 'snapshot' => json_decode($snapshot, flags: JSON_THROW_ON_ERROR),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $merged = $this->sandbox->run(
            ['/usr/local/bin/node', '--jitless', '--max-old-space-size=96', '/renderer/merge/cli.mjs'],
            ['merge.json' => $json],
            33_554_432,
        );
        $output = json_decode($merged, true, flags: JSON_THROW_ON_ERROR);
        foreach (array_keys($inputs) as $index => $name) {
            $parts[$name] = $output[$index];
            SafeOoxmlXml::parse($parts[$name]);
        }

        return $parts;
    }
}
