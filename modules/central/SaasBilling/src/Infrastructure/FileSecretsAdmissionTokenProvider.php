<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Infrastructure;

use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\SaasBilling\Contracts\FinancialAdmissionPort;
use FlexCrm\Modules\SaasBilling\Domain\BillingAdmissionDeniedException;
use JsonException;
use RuntimeException;
use stdClass;

final readonly class FileSecretsAdmissionTokenProvider implements FinancialAdmissionPort
{
    public function __construct(
        private BillingConnections $connections,
        private string $directory = '/run/secrets/central',
    ) {}

    public function readClaims(): array
    {
        $this->connections->assertRoot();
        try {
            $raw = (new FileSecrets($this->directory))->read('financial-admission.json');
            (new JcsCanonicalizer())->canonicalize($raw, zeroFloat: true);
            $claims = json_decode($raw, false, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException|RuntimeException) {
            // Parser errors can contain input data from the mounted secret.
            throw new BillingAdmissionDeniedException('Financial admission mount is missing or invalid.');
        }

        if (!$claims instanceof stdClass) {
            throw new BillingAdmissionDeniedException('Financial admission claims must be an object.');
        }

        return get_object_vars($claims);
    }
}
