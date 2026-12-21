<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sites\Presentation\Http;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Sites\Application\Queries\ResolvePublicSiteQuery;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Renders verified public site HTML for `/` and nested paths.
 *
 * Only schema-validated safe blocks from the active release are rendered.
 * Never executes browser-supplied templates and never leaks private Files URLs.
 */
final readonly class RenderPublicSitePageController
{
    public function __construct(private ResolvePublicSiteQuery $query) {}

    /**
     * @param array<string, array{
     *   tenantBinding: string,
     *   companyId: string,
     *   siteId: string,
     *   domainClaimId: string
     * }> $trustedDomains
     * @param array<string, array{publicUrl: string}> $mediaUrlByKey
     */
    public function __invoke(
        Request $request,
        array $trustedDomains,
        array $mediaUrlByKey = [],
        ?ConnectionInterface $db = null,
    ): Response {
        try {
            $verifiedHost = VerifiedPublicSiteHost::resolveFromRequest($request, $trustedDomains);
            $path = '/'.ltrim($request->getPathInfo(), '/');
            $model = $this->query->execute($verifiedHost, $path, $mediaUrlByKey, $db);
        } catch (DomainProblem $error) {
            return new Response(
                '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Not Found</title></head><body><h1>Not Found</h1></body></html>',
                $error->httpStatus(),
                [
                    'Content-Type' => 'text/html; charset=UTF-8',
                    'Cache-Control' => 'no-store',
                    'X-Content-Type-Options' => 'nosniff',
                ],
            );
        }

        $html = self::renderSafeHtml($model);

        return new Response($html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'public, max-age=300',
            'X-Sites-Release-Id' => $model['releaseId'],
            'X-Sites-Cache-Key' => $model['cacheKey'],
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
        ]);
    }

    /**
     * Deterministic, escaped HTML renderer for schema-validated blocks.
     *
     * @param array{
     *   hostname: string,
     *   releaseId: string,
     *   releaseNo: int,
     *   path: string,
     *   title: string,
     *   blocks: list<array<string, mixed>>
     * } $model
     */
    public static function renderSafeHtml(array $model): string
    {
        $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $title = $e($model['title']);
        $releaseId = $e($model['releaseId']);
        $path = $e($model['path']);

        $sections = [];
        foreach ($model['blocks'] as $block) {
            $type = (string) ($block['type'] ?? '');
            $id = $e((string) ($block['id'] ?? ''));
            $props = is_array($block['props'] ?? null) ? $block['props'] : [];

            $sections[] = match ($type) {
                'hero' => sprintf(
                    '<section data-block="hero" data-block-id="%s"><h1>%s</h1>%s</section>',
                    $id,
                    $e((string) ($props['heading'] ?? $props['text'] ?? '')),
                    isset($props['src']) && is_string($props['src'])
                        ? sprintf('<img src="%s" alt="%s" loading="lazy">', $e($props['src']), $e((string) ($props['alt'] ?? '')))
                        : '',
                ),
                'image' => sprintf(
                    '<figure data-block="image" data-block-id="%s">%s</figure>',
                    $id,
                    isset($props['src']) && is_string($props['src'])
                        ? sprintf('<img src="%s" alt="%s" loading="lazy">', $e($props['src']), $e((string) ($props['alt'] ?? '')))
                        : '',
                ),
                'text' => sprintf(
                    '<section data-block="text" data-block-id="%s"><p>%s</p></section>',
                    $id,
                    $e((string) ($props['text'] ?? '')),
                ),
                'cta' => sprintf(
                    '<section data-block="cta" data-block-id="%s"><a href="%s">%s</a></section>',
                    $id,
                    $e(self::sanitizeHref((string) ($props['href'] ?? $props['url'] ?? '/'))),
                    $e((string) ($props['label'] ?? $props['text'] ?? 'Continue')),
                ),
                default => sprintf(
                    '<section data-block="%s" data-block-id="%s">%s</section>',
                    $e($type),
                    $id,
                    $e((string) ($props['text'] ?? '')),
                ),
            };
        }

        return sprintf(
            '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>%s</title></head><body data-site-release="%s" data-site-path="%s"><main>%s</main></body></html>',
            $title,
            $releaseId,
            $path,
            implode('', $sections),
        );
    }

    private static function sanitizeHref(string $href): string
    {
        $trimmed = trim($href);
        if ($trimmed === '' || str_starts_with(strtolower($trimmed), 'javascript:') || str_starts_with(strtolower($trimmed), 'data:')) {
            return '/';
        }

        return $trimmed;
    }
}
