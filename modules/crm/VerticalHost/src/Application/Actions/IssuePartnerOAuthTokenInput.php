<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Application\Actions;

use SensitiveParameter;

final readonly class IssuePartnerOAuthTokenInput
{
    /**
     * @param list<string> $requestedScopes
     */
    public function __construct(
        public string $appSlug,
        public string $resource,
        public string $codeChallenge,
        public string $codeChallengeMethod,
        #[SensitiveParameter]
        public string $codeVerifier,
        public array $requestedScopes = [],
    ) {}
}
