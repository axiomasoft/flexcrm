<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Infrastructure\Vaulter;

use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\Spreadsheets\Domain\Shared\CanonicalJson as CanonicalJsonApi;
use stdClass;
use Vaulter\Sheets\Runtime\CanonicalJson;

final readonly class JcsCanonicalJsonAdapter implements CanonicalJsonApi
{
    public function __construct(private JcsCanonicalizer $jcs) {}

    public function canonicalize(string $raw): string
    {
        return $this->jcs->canonicalize($raw);
    }

    public function sha256(stdClass $document): string
    {
        return CanonicalJson::sha256($document);
    }
}
