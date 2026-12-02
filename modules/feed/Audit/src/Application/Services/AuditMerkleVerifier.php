<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Application\Services;

use FlexCrm\Modules\Audit\Contracts\AuditSigner;
use FlexCrm\Modules\Audit\Domain\AuditCanonicalRow;
use FlexCrm\Modules\Audit\Domain\AuditMerkleTree;
use FlexCrm\Modules\Audit\Domain\AuditPartition;
use FlexCrm\Modules\Audit\Domain\AuditSignedHead;
use DateTimeImmutable;
use UnexpectedValueException;

final readonly class AuditMerkleVerifier
{
    public function __construct(private AuditCanonicalRow $canonical, private AuditSigner $signer) {}

    public function verify(array $row, array $proof): void
    {
        $root = AuditSignedHead::digest($proof['merkle_root']);
        $previous = AuditSignedHead::digest($proof['prev_chain_hash']);
        if (AuditPartition::forDate(new DateTimeImmutable($row['created_at']))->name !== $proof['partition_name']
            || !hash_equals($proof['chain_hash'], hash('sha256', $previous.$root))
            || !AuditMerkleTree::verify($this->canonical->verifiedLeaf($row), $proof['leaf_index'],
                $proof['leaf_count'], array_map(AuditSignedHead::digest(...), $proof['inclusion_path']), $root)
            || !$this->signer->verify($proof['signing_key_id'], AuditSignedHead::payload($this->canonical, $proof), $proof['ed25519_signature'])) {
            throw new UnexpectedValueException('Audit inclusion proof failed verification.');
        }
    }
}
