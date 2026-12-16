<?php

declare(strict_types=1);

$raw = env('ENTITLEMENTS_ED25519_PUBLIC_KEYS', '{}');
$decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];
if (!is_array($decoded)) {
    $decoded = [];
}

$keysFile = env('CRM_TARIFFLER_KEYS_FILE', '/run/secrets/crm/tariffler-ed25519/keys.json');
if ($decoded === [] && is_string($keysFile) && is_file($keysFile)) {
    $fileData = json_decode((string) file_get_contents($keysFile), true);
    foreach ((array) ($fileData['keys'] ?? []) as $kid => $entry) {
        if (is_string($kid) && is_array($entry) && is_string($entry['public_key'] ?? null)) {
            $decoded[$kid] = $entry['public_key'];
        }
    }
}

return [
    'ed25519_public_keys' => $decoded,
];
