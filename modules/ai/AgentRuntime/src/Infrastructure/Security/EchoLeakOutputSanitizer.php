<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Infrastructure\Security;

use FlexCrm\Modules\AgentRuntime\Application\Ports\DisclosureSanitizer;

final readonly class EchoLeakOutputSanitizer implements DisclosureSanitizer
{
    public function __construct(private UntrustedContentSanitizer $text) {}

    public function sanitize(#[\SensitiveParameter] string $value): string
    {
        $value = $this->text->stripInvisible(html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $value = preg_replace('~<\s*/?\s*[a-z][a-z0-9-]*\b[^>]*(?:>|\z)~isu', '', $value) ?? '';
        $value = preg_replace('~^\h{0,3}\[[^\r\n\]]+\]:[^\r\n]*~mu', '', $value) ?? '';
        // An image can nest links, reference labels or an inline destination. Remove from the opener through its line.
        $value = preg_replace('~!\s*\[[^\r\n]*~u', '', $value) ?? '';
        $value = preg_replace('~(?:https?:)?//[^\s<>\x22\x27]*?(?:\?|%3f)[^\s<>\x22\x27]*~iu', '', $value) ?? '';

        return $value;
    }

    public function structured(#[\SensitiveParameter] mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map($this->structured(...), $value);
        }
        if ($value instanceof \stdClass) {
            return (object) array_map($this->structured(...), get_object_vars($value));
        }

        return is_string($value) ? $this->sanitize($value) : $value;
    }
}
