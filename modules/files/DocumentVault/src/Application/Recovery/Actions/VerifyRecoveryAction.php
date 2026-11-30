<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Recovery\Actions;

use Closure;
use InvalidArgumentException;
use Throwable;

final class VerifyRecoveryAction
{
    /**
     * @param iterable<string, array{sha256: string, size: int}> $objects
     * @param Closure(string): resource|false $open
     * @return array{checked: int, discrepancies: list<string>}
     */
    public function verify(iterable $objects, Closure $open): array
    {
        $checked = 0;
        $discrepancies = [];
        foreach ($objects as $key => $expected) {
            if (!is_string($key) || !is_array($expected) || !is_string($expected['sha256'] ?? null)
                || preg_match('/\A[0-9a-f]{64}\z/', $expected['sha256']) !== 1
                || !is_int($expected['size'] ?? null) || $expected['size'] < 0) {
                throw new InvalidArgumentException('Malformed recovery manifest entry.');
            }
            $checked++;
            try {
                $stream = $open($key);
                if (!is_resource($stream)) {
                    $discrepancies[] = $key;
                    continue;
                }
                try {
                    $hash = hash_init('sha256');
                    $size = hash_update_stream($hash, $stream, $expected['size'] === PHP_INT_MAX ? -1 : $expected['size'] + 1);
                    if ($size !== $expected['size'] || !hash_equals($expected['sha256'], hash_final($hash))) {
                        $discrepancies[] = $key;
                    }
                } finally {
                    fclose($stream);
                }
            } catch (Throwable) {
                $discrepancies[] = $key;
            }
        }
        if ($checked === 0) {
            throw new InvalidArgumentException('Recovery verification requires a nonempty manifest.');
        }

        return ['checked' => $checked, 'discrepancies' => $discrepancies];
    }
}
