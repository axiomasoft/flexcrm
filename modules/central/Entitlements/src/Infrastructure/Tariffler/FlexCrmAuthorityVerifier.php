<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Infrastructure\Tariffler;

use FlexCrm\Modules\Entitlements\Application\AuthorityContext;
use FlexCrm\Modules\Entitlements\Infrastructure\Database\CentralDatabase;
use Illuminate\Contracts\Config\Repository;
use Tariffler\Core\Access\AuthorityHeads;
use Tariffler\Core\Contracts\AuthorityVerifier;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\AuthorityEvidence;
use Tariffler\Core\Data\AuthorityProof;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\AuthorityHeadKind;
use Tariffler\Core\Enums\EvidenceOutcome;
use Tariffler\Core\Storage\CommandJournal;

final readonly class FlexCrmAuthorityVerifier implements AuthorityVerifier
{
    public function __construct(
        private CentralDatabase $database,
        private AuthorityContext $context,
        private Repository $config,
    ) {}

    public function verify(AccessQuery $query, string $action, ?string $operationKey = null): AuthorityProof
    {
        $unavailable = new AuthorityProof($action, $query->actor, $query->beneficiary, $query->serviceContext, $operationKey, []);
        $grant = $this->context->current();
        if ($grant === null || $grant->spaceId !== $this->config->get('tariffler.space_id')
            || $query->space->key() !== (new Ref('tariffler', 'space', $grant->spaceId))->key()
            || $query->beneficiary->key() !== (new Ref('flexcrm', 'account', $grant->accountId))->key()
            || $query->actor->key() !== (new Ref('flexcrm', $grant->actorType, $grant->actorId))->key()
            || $grant->action !== $action || $grant->serviceContext !== $query->serviceContext
            || $grant->operationKey !== Ref::normalizeId($operationKey)) {
            return $unavailable;
        }

        $db = $this->database->verified();
        $now = CommandJournal::now($db);
        $expiry = min($grant->expiresAt, $grant->checkedAt->modify('+60 seconds'));
        if ($grant->checkedAt > $now || $expiry <= $now) {
            return $unavailable;
        }

        $authority = new Ref('flexcrm', 'authority', 'global_identity');
        $stream = $query->beneficiary;
        $subject = $query->actor;
        $streamHead = AuthorityHeads::query($db, $grant->spaceId, $authority, $stream, AuthorityHeadKind::Stream, '*')->first();
        $subjectHead = AuthorityHeads::query($db, $grant->spaceId, $authority, $stream, AuthorityHeadKind::Subject, $subject->key())->first();
        if ($streamHead === null || $subjectHead === null
            || $streamHead->proof_policy_version !== '1' || $subjectHead->proof_policy_version !== '1') {
            return $unavailable;
        }

        $blocked = $streamHead->blocked || $subjectHead->blocked;
        if (!$blocked && ($streamHead->stream_gap || $subjectHead->stream_gap
            || (int) $subjectHead->epoch !== $grant->authorityEpoch
            || min((int) $subjectHead->observed_through, (int) $streamHead->observed_through) < $grant->sourceSequence)) {
            return $unavailable;
        }

        $evidence = new AuthorityEvidence(
            $authority, $stream, $subject, $grant->authorityEpoch, $grant->sourceSequence,
            $grant->checkedAt, $expiry, $action, $blocked ? EvidenceOutcome::Deny : EvidenceOutcome::Allow, $grant->digest,
        );

        return new AuthorityProof($action, $query->actor, $query->beneficiary, $query->serviceContext, $operationKey, [$evidence]);
    }
}
