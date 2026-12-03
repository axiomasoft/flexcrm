<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Presentation\Http\Support;

use FlexCrm\Modules\Organization\Domain\Problems\OrganizationProblems;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;

final readonly class EtagPreconditionGuard
{
    public function __construct(private JcsCanonicalizer $jcs = new JcsCanonicalizer()) {}

    public function tag(int $version, array $projection): string
    {
        $json = json_encode((object) $projection, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);

        return '"v'.$version.'-'.substr(hash('sha256', $this->jcs->canonicalize($json, true)), 0, 8).'"';
    }

    public function assertMatch(?string $ifMatch, string $tag): void
    {
        if ($ifMatch === null) {
            throw OrganizationProblems::fromCode('precondition_required', 428);
        }

        if (!hash_equals($tag, $ifMatch)) {
            throw OrganizationProblems::fromCode('precondition_failed', 412);
        }
    }
}
