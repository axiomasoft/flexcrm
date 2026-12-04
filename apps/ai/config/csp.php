<?php

declare(strict_types=1);

/**
 * Content-Security-Policy HTTP response header configuration for `apps/ai` (`ADR-N32`, `03 §4.1`).
 *
 * Strictly pins `img-src 'self'` to prevent Indirect Prompt Injection data exfiltration
 * via Markdown or HTML external image URLs (`![...](https://attacker.tld/...)`).
 */
return [
    'enabled' => true,
    'header_name' => 'Content-Security-Policy',
    'directives' => [
        'default-src' => ["'self'"],
        'img-src' => ["'self'"],
        'script-src' => ["'self'"],
        'style-src' => ["'self'"],
        'connect-src' => ["'self'"],
        'object-src' => ["'none'"],
        'base-uri' => ["'self'"],
        'frame-ancestors' => ["'none'"],
    ],
    'header_value' => "default-src 'self'; img-src 'self'; script-src 'self'; style-src 'self'; connect-src 'self'; object-src 'none'; base-uri 'self'; frame-ancestors 'none'",
    'block_external_markdown_images' => true,
];
