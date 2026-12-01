<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Domain\Template;

enum TemplateEngine: string
{
    case TypstSystem = 'typst_system';
    case DeclarativeOoxml = 'ooxml_declarative';
    case TiptapTypst = 'tiptap_typst';
}
