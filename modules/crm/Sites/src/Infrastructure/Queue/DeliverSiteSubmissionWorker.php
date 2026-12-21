<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sites\Infrastructure\Queue;

use FlexCrm\Modules\Sales\Application\Dtos\ReceiveSiteRequestInput;
use FlexCrm\Modules\Sales\Contracts\ReceiveSiteRequest;
use FlexCrm\Modules\Sites\Infrastructure\Repositories\AcceptFormSubmissionRepository;
use Illuminate\Database\ConnectionInterface;
use Throwable;

/**
 * Asynchronous worker for `sites.form.intake` durable intents (S04/S05/S06).
 *
 * Delivers projected site form submissions to Sales via the in-cell ReceiveSiteRequest port
 * using the pre-allocated permanent Sales request UUID. Retains uncertain outcomes on transient errors.
 */
final readonly class DeliverSiteSubmissionWorker
{
    public const string OPERATION_TYPE = 'sites.form.intake';

    public function __construct(
        private ReceiveSiteRequest $salesPort,
        private AcceptFormSubmissionRepository $submissions,
    ) {}

    /**
     * @param array{
     *   companyId: string,
     *   siteId: string,
     *   submissionId: string,
     *   operationId: string,
     *   salesRequestId: string,
     *   sourceRef: string,
     *   title: string,
     *   projectedFields: array<string, string>,
     *   consent: array<string, mixed>,
     *   duplicatePolicy?: string,
     *   assigneeQueueRef?: ?string,
     *   pipelineId?: ?string,
     *   actorId?: ?string
     * } $intent
     * @return array{
     *   submissionId: string,
     *   requestId: ?string,
     *   state: string,
     *   replayed: bool
     * }
     */
    public function handle(array $intent, ?ConnectionInterface $db = null): array
    {
        $salesInput = new ReceiveSiteRequestInput(
            companyId: $intent['companyId'],
            requestId: $intent['salesRequestId'],
            operationId: $intent['operationId'],
            sourceRef: $intent['sourceRef'],
            title: $intent['title'],
            projectedFields: $intent['projectedFields'],
            consent: $intent['consent'],
            duplicatePolicy: $intent['duplicatePolicy'] ?? 'create_new',
            assigneeQueueRef: $intent['assigneeQueueRef'] ?? null,
            pipelineId: $intent['pipelineId'] ?? null,
            actorId: $intent['actorId'] ?? null,
        );

        try {
            $salesResult = $this->salesPort->receive($salesInput, $db);
        } catch (Throwable $e) {
            // S06: retain uncertain outcome for later reconciliation by the same salesRequestId & sourceRef
            $this->submissions->markUncertain($intent['companyId'], $intent['submissionId'], $db);

            return [
                'submissionId' => $intent['submissionId'],
                'requestId' => null,
                'state' => 'uncertain',
                'replayed' => false,
            ];
        }

        $this->submissions->markLinked($intent['companyId'], $intent['submissionId'], $salesResult['requestId'], $db);

        return [
            'submissionId' => $intent['submissionId'],
            'requestId' => $salesResult['requestId'],
            'state' => 'linked',
            'replayed' => $salesResult['replayed'],
        ];
    }
}
