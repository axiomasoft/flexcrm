<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Domain\Accounting;

use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use InvalidArgumentException;

final readonly class SourceFactRefGenerator
{
    public function __construct(private JcsCanonicalizer $jcs) {}

    public function generate(
        string $installationRef,
        string $sellerRef,
        string $environment,
        string $kind,
        string $sourceEntityId,
        int $postingSeq,
    ): string {
        if ($sourceEntityId === '' || $postingSeq < 1 || $postingSeq > 9007199254740991
            || preg_match('/\A[a-z0-9._-]+\z/', $kind) !== 1) {
            throw new InvalidArgumentException('Invalid accounting fact identity.');
        }

        $identity = $this->jcs->canonicalize(json_encode([
            'version' => 1,
            'installation_ref' => $installationRef,
            'seller_ref' => $sellerRef,
            'environment' => $environment,
            'fact_kind' => $kind,
            'source_entity_id' => $sourceEntityId,
            'posting_seq' => $postingSeq,
        ], JSON_THROW_ON_ERROR), zeroFloat: true);

        return 'fact:'.$kind.':'.substr(hash('sha256', $identity), 0, 32);
    }
}
