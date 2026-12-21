<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Queries;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Feed\Application\Ports\{FeedEntitlements, FeedTransaction};
use FlexCrm\Modules\Feed\Contracts\FeedUuid;
use FlexCrm\Modules\Feed\Domain\FeedAccess;
use FlexCrm\Modules\Feed\Infrastructure\Repositories\PgPostPublishIntentRepository;

/**
 * Reads publication intent status for the requesting actor and origin company.
 * Never discloses payload_ciphertext or key version.
 */
final readonly class ReadPostPublishStatusQuery
{
    public function __construct(
        private FeedTransaction $transaction,
        private PgPostPublishIntentRepository $intents,
        private FeedEntitlements $entitlements,
    ) {}

    /**
     * @return array{operation_id:string,post_id:string,state:string,error_code:?string}
     */
    public function handle(FeedAccess $access, string $operationId): array
    {
        $this->entitlements->requireFeature($access, 'soc.feed.enabled');
        if (!FeedUuid::isValid($operationId)) {
            throw new DomainProblem(ProblemCategory::Validation, 'feed.invalid_operation_id', 'Invalid operation_id UUID.');
        }

        $status = $this->transaction->run(
            $access->scope,
            function () use ($access, $operationId): ?array {
                $this->intents->bindPublicationContext(
                    $access->scope->binding->incarnation,
                    $access->scope->binding->recoveryGeneration,
                );

                return $this->intents->readStatus($operationId);
            },
        );

        if ($status === null) {
            throw new DomainProblem(ProblemCategory::NotFound, 'feed.publication_intent_not_found', 'Publication intent not found.');
        }

        return $status;
    }
}
