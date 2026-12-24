<?php

declare(strict_types=1);

use FlexChassis\Kernel\Json\JcsCanonicalizer;

$surfaceReadKeys = json_decode(
    (new JcsCanonicalizer())->canonicalize(env('FEED_SURFACE_READ_PUBLIC_KEYS', '{}'), zeroFloat: true),
    true,
    4,
    JSON_THROW_ON_ERROR,
);

return [
    'surface_read_keys' => is_array($surfaceReadKeys) ? $surfaceReadKeys : [],
];
