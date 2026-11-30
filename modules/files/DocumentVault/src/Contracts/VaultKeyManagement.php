<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Contracts;

use SensitiveParameter;

interface VaultKeyManagement
{
    public function activeKeyId(): string;

    /** @return array{key_id: string, wrapped_dek: string} */
    public function wrap(#[SensitiveParameter] string $dek): array;

    public function unwrap(int|string $keyId, #[SensitiveParameter] string $wrappedDek): string;
}
