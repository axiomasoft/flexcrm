<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Presentation\Http\Controllers;

use FlexCrm\Modules\Sales\Application\Consent\Services\MarketingConsentService;
use FlexCrm\Modules\Sales\Application\Consent\SuppressionReason;
use FlexCrm\Modules\Sales\Application\Consent\Ports\UnsubscribeTokenResolver;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use Symfony\Component\HttpFoundation\Response;

final readonly class UnsubscribeController
{
    public function __construct(private UnsubscribeTokenResolver $tokens, private MarketingConsentService $consent) {}

    public function __invoke(UnsubscribeRequest $request, string $token): Response
    {
        $recipient = $this->tokens->resolve($token);
        if ($recipient === null) {
            throw SalesProblems::fromCode('authorization_denied', 403, 'The unsubscribe token is unavailable.');
        }

        $this->consent->suppressAndRevoke($recipient['recipient_id'], $recipient['list_id'], SuppressionReason::Unsubscribe);

        return new Response(status: 200, headers: ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']);
    }
}
