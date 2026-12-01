<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Domain;

use FlexCrm\Modules\Audit\Contracts\AuditJsonCanonicalizer;
use UnexpectedValueException;

final readonly class AuditCanonicalRow
{
    public function __construct(private AuditJsonCanonicalizer $jcs) {}

    public function encode(array $fields): string
    {
        return $this->jcs->canonicalize(json_encode((object) $fields, JSON_THROW_ON_ERROR));
    }

    public function leaf(array $row): string
    {
        $row = self::project($row);
        unset($row['leaf_hash']);

        return hash('sha256', "\x00".$this->encode($row), true);
    }

    public static function project(array $row): array
    {
        if (array_key_exists('pii_diff_ciphertext', $row)) {
            $row['pii_diff_ciphertext_sha256'] = $row['pii_diff_ciphertext'] === null ? null
                : hash('sha256', sodium_hex2bin($row['pii_diff_ciphertext']));
            unset($row['pii_diff_ciphertext']);
        }

        return $row;
    }

    public function verifiedLeaf(array $row): string
    {
        $leaf = $this->leaf($row);
        if (!hash_equals(bin2hex($leaf), $row['leaf_hash'])) {
            throw new UnexpectedValueException('Audit leaf differs from the stored row commitment.');
        }

        return $leaf;
    }
}
