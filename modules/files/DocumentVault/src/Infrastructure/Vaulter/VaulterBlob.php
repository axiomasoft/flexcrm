<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter;

use FlexCrm\Modules\DocumentVault\Contracts\VaultBlob;
use Vaulter\Media\Models\Cas\Blob;

final class VaulterBlob
{
    public static function describe(Blob $row): VaultBlob
    {
        return new VaultBlob(
            (string) $row->id, (string) $row->tenant_id, $row->scope_key, $row->storage_key, $row->sha256,
            $row->size_bytes, $row->disk, $row->storage_version, $row->etag,
            $row->encryption_key_id === null ? null : (string) $row->encryption_key_id, $row->wrapped_dek,
        );
    }

    public static function forRead(VaultBlob $blob): Blob
    {
        return (new Blob())->forceFill([
            'id' => $blob->id, 'tenant_id' => $blob->company, 'scope_key' => $blob->scopeKey,
            'storage_key' => $blob->storageKey, 'sha256' => $blob->sha256, 'size_bytes' => $blob->size,
            'disk' => $blob->disk, 'storage_version' => $blob->version, 'etag' => $blob->etag,
            'encryption_key_id' => $blob->keyId, 'wrapped_dek' => $blob->wrappedKey,
        ]);
    }
}
