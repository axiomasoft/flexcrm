<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Infrastructure\Security;

use DOMDocument;
use DOMElement;
use DOMXPath;
use FlexCrm\Modules\AgentRuntime\Contracts\RuntimeFailure;

final class UntrustedContentSanitizer
{
    public function clean(#[\SensitiveParameter] string $html): string
    {
        if ($html === '') {
            return '';
        }
        if (strlen($html) > 262144 || !mb_check_encoding($html, 'UTF-8')) {
            throw new RuntimeFailure(400, 'invalid_untrusted_context');
        }
        $document = new DOMDocument();
        $loaded = $document->loadHTML('<meta charset="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        if (!$loaded) {
            throw new RuntimeFailure(400, 'invalid_untrusted_context');
        }
        $xpath = new DOMXPath($document);
        $removed = $xpath->query('//comment() | //script | //style | //noscript | //template | //iframe | //object | //svg'
            .' | //head | //*[@hidden or @inert or @aria-hidden="true"] | //input');
        foreach ($removed ?: [] as $node) {
            $node->parentNode?->removeChild($node);
        }
        foreach ($xpath->query('//*[@style]') ?: [] as $node) {
            if ($node instanceof DOMElement) {
                $style = preg_replace('/[\s\x00-\x1f]+/', '', strtolower($node->getAttribute('style'))) ?? '';
                if (preg_match('/(?:display:none|visibility:(?:hidden|collapse)|opacity:0(?:[;!]|$)|font-size:0(?:px|em|rem|[;!]|$))/', $style)) {
                    $node->parentNode?->removeChild($node);
                }
            }
        }

        return $this->stripInvisible($document->textContent);
    }

    public function stripInvisible(#[\SensitiveParameter] string $value): string
    {
        return preg_replace('/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{E0000}-\x{E007F}\x{FEFF}]/u', '', $value)
            ?? throw new RuntimeFailure(400, 'invalid_untrusted_context');
    }
}
