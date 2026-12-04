<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Application\Actions;

use SensitiveParameter;

final readonly class IssuePartnerOAuthTokenOutput
{
    /**
     * @param list<string> $grantedScopes
     */
    public function __construct(
        #[SensitiveParameter]
        public string $accessToken,
        public string $tokenType,
        public int $expiresIn,
        public string $resource,
        public string $servicePrincipalId,
        public array $grantedScopes,
        public string $taintMark,
        public string $effectiveHitlPolicy,
    ) {}
}
