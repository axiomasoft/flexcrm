<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Actions;

use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexCrm\Modules\Sales\Application\Dtos\EvaluateSegmentInput;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories\EvaluateSegmentRepository;
use Illuminate\Support\Str;

final readonly class EvaluateSegmentAction
{
    private const CHANNELS = ['email', 'sms', 'messenger', 'voice'];
    private const PURPOSE_PATTERN = '/\A[a-z][a-z0-9_.-]{1,63}\z/';

    public function __construct(
        private EvaluateSegmentRepository $repository,
        private JcsCanonicalizer $canonicalizer,
    ) {}

    /**
     * Evaluate a segment version for a channel, purpose, and list without dispatching any message.
     *
     * @return array<string, mixed>
     */
    public function execute(EvaluateSegmentInput $input): array
    {
        if (!Str::isUuid($input->segmentId) || !Str::isUuid($input->listId) || $input->version < 1) {
            throw SalesProblems::invalidInput('Valid segmentId, listId, and version >= 1 are required.');
        }
        if (!in_array($input->channel, self::CHANNELS, true)) {
            throw SalesProblems::invalidInput('channel must be email, sms, messenger, or voice.');
        }
        if (!preg_match(self::PURPOSE_PATTERN, $input->purpose)) {
            throw SalesProblems::invalidInput('purpose must match ^[a-z][a-z0-9_.-]{1,63}$.');
        }

        $fetched = $this->repository->fetchEvaluationCandidates(
            $input->segmentId,
            $input->version,
            $input->channel,
            $input->purpose,
            $input->listId,
        );

        $seenDestinations = [];
        $eligible = [];
        $duplicates = [];
        $excluded = [];

        foreach ($fetched['candidates'] as $candidate) {
            $recipientId = (string) $candidate['recipientId'];
            $destKeyHex = $candidate['destinationKeyHex'];

            if (!is_string($destKeyHex) || $destKeyHex === '') {
                $excluded[] = [
                    'recipientId' => $recipientId,
                    'reason' => 'missing_channel',
                    'detail' => "Contact has no destination for channel '{$input->channel}'.",
                ];
                continue;
            }

            if (isset($seenDestinations[$destKeyHex])) {
                $duplicates[] = [
                    'recipientId' => $recipientId,
                    'reason' => 'duplicate_destination',
                    'duplicateOf' => $seenDestinations[$destKeyHex],
                ];
                continue;
            }
            $seenDestinations[$destKeyHex] = $recipientId;

            if ($candidate['suppressionReason'] !== null) {
                $excluded[] = [
                    'recipientId' => $recipientId,
                    'reason' => 'suppressed',
                    'detail' => (string) $candidate['suppressionReason'],
                ];
                continue;
            }

            if ($candidate['hasActiveConsent'] !== true || $candidate['latestEvidenceAction'] !== 'grant') {
                $excluded[] = [
                    'recipientId' => $recipientId,
                    'reason' => 'no_consent_basis',
                    'detail' => 'Active consent and matching channel/purpose evidence are required.',
                ];
                continue;
            }

            $eligible[] = [
                'recipientId' => $recipientId,
                'destinationHash' => substr($destKeyHex, 0, 16),
            ];
        }

        $digestPayload = [
            'segmentId' => strtolower($input->segmentId),
            'version' => $input->version,
            'channel' => $input->channel,
            'purpose' => $input->purpose,
            'listId' => strtolower($input->listId),
            'eligibleIds' => array_map(static fn (array $e): string => $e['recipientId'], $eligible),
        ];
        $previewDigest = hash('sha256', $this->canonicalizer->canonicalizeValue($digestPayload));

        $limit = max(1, min(200, $input->limit));
        $eligiblePage = array_slice($eligible, 0, $limit);

        return [
            'segmentId' => strtolower($input->segmentId),
            'version' => $input->version,
            'channel' => $input->channel,
            'purpose' => $input->purpose,
            'listId' => strtolower($input->listId),
            'summary' => [
                'totalCandidates' => count($fetched['candidates']),
                'eligibleCount' => count($eligible),
                'duplicateCount' => count($duplicates),
                'excludedCount' => count($excluded),
            ],
            'eligible' => $eligiblePage,
            'duplicates' => $duplicates,
            'excluded' => $excluded,
            'previewDigest' => $previewDigest,
            'nextCursor' => null,
        ];
    }
}
