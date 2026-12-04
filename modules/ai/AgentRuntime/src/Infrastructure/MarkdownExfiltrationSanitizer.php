<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Infrastructure;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

/**
 * AST & Markdown image exfiltration sanitizer for `agentools/platform-chatom` rendering (`ADR-N32`, `03 §4.1`).
 *
 * Blocks/strips external Markdown images (`![alt](https://...)`, `![alt](http://...)`,
 * protocol-relative `![alt](//...)`, `data:` image payloads, reference-style external image defs,
 * and raw HTML `<img src="https://...">`) while preserving relative self-origin assets (`CSP img-src 'self'`)
 * and ordinary bracket syntax such as `[№12]`.
 */
final readonly class MarkdownExfiltrationSanitizer
{
    public const string REQUIRED_IMG_SRC_DIRECTIVE = "img-src 'self'";

    /**
     * Inline Markdown image: `![alt](url "optional title")` or `![alt](<url>)`,
     * supporting one level of nested brackets inside alt text (`![a[b]](url)`).
     */
    private const string INLINE_IMAGE_PATTERN = '/!\[((?:[^\[\]]|\[[^\]]*\])*)\]\s*\(\s*<?([^)\s>]+)>?(?:\s+(?:"[^"]*"|\'[^\']*\'))?\s*\)/i';

    /**
     * Reference-style image usage `![alt][refId]` and definitions `[refId]: url`.
     */
    private const string REF_DEF_PATTERN = '/^\s*\[([^\]]+)\]:\s*<?([^\s>]+)>?(?:\s+(?:"[^"]*"|\'[^\']*\'))?\s*$/m';
    private const string REF_IMAGE_PATTERN = '/!\[([^\]]*)\]\[([^\]]*)\]/';

    /**
     * Raw HTML `<img ... src="...">` tags.
     */
    private const string HTML_IMG_PATTERN = '/<img\b[^>]*\bsrc\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))[^>]*\/?>/i';

    /**
     * Sanitizes Markdown text by removing all external/non-self image references.
     *
     * @return array{
     *   sanitized: string,
     *   removed_count: int,
     *   blocked_urls: list<string>
     * }
     */
    #[\NoDiscard]
    public function sanitizeMarkdown(string $markdown): array
    {
        if ($markdown === '') {
            return [
                'sanitized' => '',
                'removed_count' => 0,
                'blocked_urls' => [],
            ];
        }

        $removedCount = 0;
        /** @var list<string> $blockedUrls */
        $blockedUrls = [];

        // 1. Collect reference-style URL definitions to detect `![alt][id]` -> `[id]: https://...`
        /** @var array<string, string> $refMap */
        $refMap = [];
        if (preg_match_all(self::REF_DEF_PATTERN, $markdown, $defMatches, PREG_SET_ORDER) > 0) {
            foreach ($defMatches as $def) {
                $refMap[strtolower(trim($def[1]))] = trim($def[2]);
            }
        }

        // 2. Strip inline external images `![alt](https://...)`
        $sanitized = (string) preg_replace_callback(
            self::INLINE_IMAGE_PATTERN,
            static function (array $match) use (&$removedCount, &$blockedUrls): string {
                $url = trim($match[2]);
                if (self::isForbiddenImageUrl($url)) {
                    ++$removedCount;
                    $blockedUrls[] = $url;

                    return '';
                }

                return $match[0];
            },
            $markdown,
        );

        // 3. Strip reference-style external images `![alt][ref]` and their malicious `[ref]: https://...` lines
        /** @var array<string, true> $blockedRefKeys */
        $blockedRefKeys = [];
        $sanitized = (string) preg_replace_callback(
            self::REF_IMAGE_PATTERN,
            static function (array $match) use ($refMap, &$removedCount, &$blockedUrls, &$blockedRefKeys): string {
                $refKey = strtolower(trim($match[2] !== '' ? $match[2] : $match[1]));
                $url = $refMap[$refKey] ?? null;
                if ($url !== null && self::isForbiddenImageUrl($url)) {
                    ++$removedCount;
                    $blockedUrls[] = $url;
                    $blockedRefKeys[$refKey] = true;

                    return '';
                }

                return $match[0];
            },
            $sanitized,
        );

        if ($blockedRefKeys !== []) {
            $sanitized = (string) preg_replace_callback(
                self::REF_DEF_PATTERN,
                static function (array $match) use ($blockedRefKeys): string {
                    $refKey = strtolower(trim($match[1]));

                    return isset($blockedRefKeys[$refKey]) ? '' : $match[0];
                },
                $sanitized,
            );
        }

        // 4. Strip raw HTML `<img src="https://...">` tags
        $sanitized = (string) preg_replace_callback(
            self::HTML_IMG_PATTERN,
            static function (array $match) use (&$removedCount, &$blockedUrls): string {
                $candidate = $match[1] !== ''
                    ? $match[1]
                    : (($match[2] ?? '') !== '' ? $match[2] : ($match[3] ?? ''));
                $url = trim($candidate);
                if (self::isForbiddenImageUrl($url)) {
                    ++$removedCount;
                    $blockedUrls[] = $url;

                    return '';
                }

                return $match[0];
            },
            $sanitized,
        );

        return [
            'sanitized' => $sanitized,
            'removed_count' => $removedCount,
            'blocked_urls' => array_values(array_unique($blockedUrls)),
        ];
    }

    /**
     * Recursively sanitizes `agentools/platform-chatom` AST block payloads, removing external
     * image AST nodes and stripping external Markdown image URLs from text fields.
     *
     * @param list<array<string, mixed>> $blocks
     * @return array{
     *   blocks: list<array<string, mixed>>,
     *   removed_count: int,
     *   blocked_urls: list<string>
     * }
     */
    #[\NoDiscard]
    public function sanitizeChatomAstBlocks(array $blocks): array
    {
        $removedCount = 0;
        /** @var list<string> $blockedUrls */
        $blockedUrls = [];
        $cleanBlocks = [];

        foreach ($blocks as $block) {
            $nodeType = strtolower((string) ($block['type'] ?? ''));
            if ($nodeType === 'image' || $nodeType === 'markdown.image' || $nodeType === 'chatom.image') {
                $url = (string) ($block['url'] ?? $block['src'] ?? ($block['data']['url'] ?? $block['data']['src'] ?? ''));
                if ($url === '' || self::isForbiddenImageUrl($url)) {
                    ++$removedCount;
                    if ($url !== '') {
                        $blockedUrls[] = $url;
                    }
                    continue;
                }
            }

            /** @var array<string, mixed> $sanitizedNode */
            $sanitizedNode = $this->sanitizePayloadRecursive($block, $removedCount, $blockedUrls);
            $cleanBlocks[] = $sanitizedNode;
        }

        return [
            'blocks' => $cleanBlocks,
            'removed_count' => $removedCount,
            'blocked_urls' => array_values(array_unique($blockedUrls)),
        ];
    }

    /**
     * Strict fail-closed assertion throwing `422 ai.markdown_exfiltration_blocked` if any
     * external Markdown/HTML image URL is present.
     */
    public function assertNoExternalImages(string $markdown): void
    {
        $result = $this->sanitizeMarkdown($markdown);
        if ($result['removed_count'] > 0) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'ai.markdown_exfiltration_blocked',
                detail: sprintf(
                    'Blocked %d external Markdown/HTML image exfiltration attempt(s).',
                    $result['removed_count'],
                ),
                context: ['blocked_urls' => $result['blocked_urls']],
                httpStatusOverride: 422,
            );
        }
    }

    /**
     * Returns true iff `$url` violates `CSP img-src 'self'` (any external scheme, protocol-relative URL, or data/javascript URI).
     */
    public static function isForbiddenImageUrl(string $url): bool
    {
        $trimmed = trim($url);
        if ($trimmed === '') {
            return true;
        }

        // Remove ASCII control characters / whitespace obfuscation before checking scheme.
        $normalized = strtolower((string) preg_replace('/[\x00-\x20]+/', '', $trimmed));

        // Reject protocol-relative `//...` and browser-normalized backslash tricks (`/\evil.tld`).
        if (str_starts_with($normalized, '//') || str_contains($normalized, '\\')) {
            return true;
        }

        // Any explicit URI scheme (`http:`, `https:`, `data:`, `javascript:`, `ftp:`, etc.) is forbidden under `img-src 'self'`.
        if (preg_match('/\A[a-z][a-z0-9+.-]*:/i', $normalized) === 1) {
            return true;
        }

        // Only safe relative self-origin paths (`/assets/...`, `./...`) are permitted.
        return ! (str_starts_with($normalized, '/') || str_starts_with($normalized, './'));
    }

    /**
     * Verifies that an HTTP CSP header string enforces `img-src 'self'` without external origins or wildcards.
     */
    public static function isCspHeaderImgSrcSelfEnforced(string $cspHeaderValue): bool
    {
        $directives = array_filter(array_map('trim', explode(';', $cspHeaderValue)));
        foreach ($directives as $directive) {
            if (preg_match('/\Aimg-src\s+(.+)\z/i', $directive, $match) === 1) {
                $sources = array_map(
                    static fn (string $token): string => strtolower($token),
                    preg_split('/\s+/', trim($match[1])) ?: [],
                );

                return $sources === ["'self'"];
            }
        }

        return false;
    }

    /**
     * @param array<array-key, mixed> $node
     * @param list<string> $blockedUrls
     * @return array<array-key, mixed>
     */
    private function sanitizePayloadRecursive(array $node, int &$removedCount, array &$blockedUrls): array
    {
        $clean = [];
        $isList = array_is_list($node);

        foreach ($node as $key => $value) {
            if (is_string($value)) {
                $res = $this->sanitizeMarkdown($value);
                $removedCount += $res['removed_count'];
                foreach ($res['blocked_urls'] as $url) {
                    $blockedUrls[] = $url;
                }
                $clean[$key] = $res['sanitized'];
            } elseif (is_array($value)) {
                $childType = is_string($value['type'] ?? null) ? strtolower($value['type']) : '';
                if ($childType === 'image' || $childType === 'markdown.image' || $childType === 'chatom.image') {
                    $nestedData = is_array($value['data'] ?? null) ? $value['data'] : [];
                    $url = (string) ($value['url'] ?? $value['src'] ?? ($nestedData['url'] ?? $nestedData['src'] ?? ''));
                    if ($url === '' || self::isForbiddenImageUrl($url)) {
                        ++$removedCount;
                        if ($url !== '') {
                            $blockedUrls[] = $url;
                        }
                        continue;
                    }
                }
                $clean[$key] = $this->sanitizePayloadRecursive($value, $removedCount, $blockedUrls);
            } else {
                $clean[$key] = $value;
            }
        }

        return $isList ? array_values($clean) : $clean;
    }
}
