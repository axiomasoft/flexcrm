<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Domain;

use FlexCrm\Modules\SaasBilling\Contracts\BillingScopeReference;
use InvalidArgumentException;

final readonly class BillingScope implements BillingScopeReference
{
    public function __construct(
        public string $installationRef,
        public string $sellerRef,
        public string $environment,
        public ?string $intentOwnerNamespace = null,
    ) {
        if (!in_array($environment, ['test', 'live'], true)) {
            throw new InvalidArgumentException('Invalid billing environment.');
        }
        $refs = [$installationRef, $sellerRef];
        if ($intentOwnerNamespace !== null) {
            $refs[] = $intentOwnerNamespace;
        }
        foreach ($refs as $ref) {
            if (trim($ref) === '' || strlen($ref) > 200 || str_contains($ref, "\0")) {
                throw new InvalidArgumentException('Invalid billing scope reference.');
            }
        }
    }
}
