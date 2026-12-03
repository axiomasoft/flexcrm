<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Domain\Sanitizer;

use FlexCrm\Modules\DocumentTemplates\Domain\Problems\DocumentTemplatesProblems;

final class TypstTemplateValidator
{
    public function assertSafe(string $source): void
    {
        // System sheets use only bundled source, ordinary calls and data expressions.
        // Custom function declarations and dynamic code loading are outside that language.
        if (strlen($source) > 65_536 || preg_match('/\b(?:plugin|eval|import|include)\b/iu', $source) !== 0
            || preg_match('/\blet\b(?![ \t]+[a-zA-Z_][\w-]*[ \t]*=[ \t]*json\("snapshot\.json"\)(?:\.at\("signer"\))?[ \t]*$)/mu', $source) !== 0) {
            throw DocumentTemplatesProblems::fromCode('template_security_violation');
        }
        $depth = 0;
        foreach (str_split($source) as $character) {
            if (str_contains('([{', $character) && ++$depth > 32) {
                throw DocumentTemplatesProblems::fromCode('template_security_violation');
            }
            if (str_contains(')]}', $character)) {
                $depth = max(0, $depth - 1);
            }
        }
    }
}
