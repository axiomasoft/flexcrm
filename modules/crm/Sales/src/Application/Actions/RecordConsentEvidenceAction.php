<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Actions;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\Modules\Sales\Application\Consent\Services\MarketingConsentService;
use FlexCrm\Modules\Sales\Application\Consent\SuppressionReason;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories\EvaluateSegmentRepository;
use Illuminate\Support\Str;

final readonly class RecordConsentEvidenceAction
{
    private const CHANNELS = ['email', 'sms', 'messenger', 'voice'];
    private const PURPOSE_PATTERN = '/\A[a-z][a-z0-9_.-]{1,63}\z/';

    public function __construct(
        private MarketingConsentService $consents,
        private EvaluateSegmentRepository $segments,
    ) {}

    /**
     * Record verified consent evidence and update base consent/suppression atomically.
     *
     * @return array<string, mixed>
     */
    public function execute(
        string $recipientId,
        string $listId,
        string $channel,
        string $purpose,
        string $action,
        string $policyVersion,
        string $evidenceRef,
        ?string $destinationAddress = null,
        int $destinationKeyVersion = 1,
        ?string $suppressionReason = null,
        ?string $operationId = null,
        ?string $effectiveAt = null,
    ): array {
        if (!Str::isUuid($recipientId) || !Str::isUuid($listId) || !Str::isUuid($evidenceRef)) {
            throw SalesProblems::invalidInput('Valid recipientId, listId, and evidenceRef UUIDs are required.');
        }
        if (!in_array($channel, self::CHANNELS, true)) {
            throw SalesProblems::invalidInput('channel must be email, sms, messenger, or voice.');
        }
        if (!preg_match(self::PURPOSE_PATTERN, $purpose)) {
            throw SalesProblems::invalidInput('purpose must match ^[a-z][a-z0-9_.-]{1,63}$.');
        }
        if (!in_array($action, ['grant', 'revoke'], true)) {
            throw SalesProblems::invalidInput('action must be grant or revoke.');
        }
        $policy = trim($policyVersion);
        if ($policy === '' || strlen($policy) > 96) {
            throw SalesProblems::invalidInput('policyVersion must be between 1 and 96 characters.');
        }

        $destKeyHex = null;
        if ($destinationAddress !== null && trim($destinationAddress) !== '') {
            $destKeyHex = hash('sha256', strtolower(trim($destinationAddress)));
        } else {
            $destKeyHex = $this->segments->resolveContactDestinationKeyHex($recipientId, $channel);
        }
        if ($destKeyHex === null) {
            throw SalesProblems::invalidInput('Unable to resolve a verified destination address for the recipient.');
        }

        $reason = null;
        if ($suppressionReason !== null && $suppressionReason !== '') {
            $reason = SuppressionReason::tryFrom($suppressionReason)
                ?? throw SalesProblems::invalidInput('Invalid suppressionReason.');
        }

        $opId = ($operationId !== null && Str::isUuid($operationId)) ? strtolower($operationId) : UuidV7::generate();

        return $this->consents->recordEvidence(
            recipientId: strtolower($recipientId),
            listId: strtolower($listId),
            channel: $channel,
            purpose: $purpose,
            action: $action,
            policyVersion: $policy,
            evidenceRef: strtolower($evidenceRef),
            destinationKeyHex: $destKeyHex,
            destinationKeyVersion: max(1, $destinationKeyVersion),
            operationId: $opId,
            suppressionReason: $reason,
            effectiveAt: $effectiveAt,
        );
    }
}
