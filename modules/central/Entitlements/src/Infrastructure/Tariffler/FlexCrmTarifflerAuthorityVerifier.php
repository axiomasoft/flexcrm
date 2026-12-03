<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Infrastructure\Tariffler;

use FlexCrm\Modules\Entitlements\Application\AuthorityContext;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\PostgresConnection;
use RuntimeException;
use Tariffler\Core\Access\AuthorityHeads;
use Tariffler\Core\Contracts\AuthorityVerifier;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\AuthorityEvidence;
use Tariffler\Core\Data\AuthorityProof;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\AuthorityHeadKind;
use Tariffler\Core\Enums\EvidenceOutcome;
use Tariffler\Core\Storage\CommandJournal;

/**
 * Live Tariffler SPI `AuthorityVerifier` bound strictly to the `control_plane` PG 19 connection
 * (`E6.4 §3 Шаг 5`, `S07`, `S11`, `S21`).
 */
final readonly class FlexCrmTarifflerAuthorityVerifier implements AuthorityVerifier
{
    public const string CONNECTION_NAME = 'control_plane';

    public function __construct(
        private DatabaseManager $database,
        private AuthorityContext $context,
        private Repository $config,
    ) {}

    public function verify(AccessQuery $query, string $action, ?string $operationKey = null): AuthorityProof
    {
        $unavailable = new AuthorityProof($action, $query->actor, $query->beneficiary, $query->serviceContext, $operationKey, []);
        $grant = $this->context->current();
        $configuredSpaceId = $this->config->get('tariffler.space_id');
        if (
            $grant === null
            || !is_string($configuredSpaceId)
            || $grant->spaceId !== $configuredSpaceId
            || $query->space->key() !== (new Ref('tariffler', 'space', $grant->spaceId))->key()
            || $query->beneficiary->key() !== (new Ref('flexcrm', 'account', $grant->accountId))->key()
            || $query->actor->key() !== (new Ref('flexcrm', $grant->actorType, $grant->actorId))->key()
            || $grant->action !== $action
            || $grant->serviceContext !== $query->serviceContext
            || $grant->operationKey !== Ref::normalizeId($operationKey)
        ) {
            return $unavailable;
        }

        $db = $this->verifiedControlPlaneConnection();
        $now = CommandJournal::now($db);
        $maxStaleness = max(1, (int) $this->config->get('tariffler.authority.max_staleness_seconds', 60));
        $expiry = min($grant->expiresAt, $grant->checkedAt->modify(sprintf('+%d seconds', $maxStaleness)));
        if ($grant->checkedAt > $now || $expiry <= $now) {
            return $unavailable;
        }

        $authority = new Ref('flexcrm', 'authority', 'global_identity');
        $stream = $query->beneficiary;
        $subject = $query->actor;
        $streamHead = AuthorityHeads::query($db, $grant->spaceId, $authority, $stream, AuthorityHeadKind::Stream, '*')->first();
        $subjectHead = AuthorityHeads::query($db, $grant->spaceId, $authority, $stream, AuthorityHeadKind::Subject, $subject->key())->first();
        if (
            $streamHead === null
            || $subjectHead === null
            || $streamHead->proof_policy_version !== '1'
            || $subjectHead->proof_policy_version !== '1'
        ) {
            return $unavailable;
        }

        $blocked = (bool) $streamHead->blocked || (bool) $subjectHead->blocked;
        if (
            !$blocked
            && (
                (bool) $streamHead->stream_gap
                || (bool) $subjectHead->stream_gap
                || (int) $subjectHead->epoch !== $grant->authorityEpoch
                || min((int) $subjectHead->observed_through, (int) $streamHead->observed_through) < $grant->sourceSequence
            )
        ) {
            return $unavailable;
        }

        $evidence = new AuthorityEvidence(
            authority: $authority,
            stream: $stream,
            subject: $subject,
            epoch: $grant->authorityEpoch,
            observedThrough: $grant->sourceSequence,
            checkedAt: $grant->checkedAt,
            expiresAt: $expiry,
            action: $action,
            outcome: $blocked ? EvidenceOutcome::Deny : EvidenceOutcome::Allow,
            digest: $grant->digest,
        );

        return new AuthorityProof($action, $query->actor, $query->beneficiary, $query->serviceContext, $operationKey, [$evidence]);
    }

    private function verifiedControlPlaneConnection(): PostgresConnection
    {
        $configured = $this->config->get('tariffler.connection', self::CONNECTION_NAME);
        $connectionName = is_string($configured) && $configured !== '' ? $configured : self::CONNECTION_NAME;
        if ($connectionName !== self::CONNECTION_NAME) {
            throw new RuntimeException(sprintf(
                'Tariffler must use connection "%s", got "%s".',
                self::CONNECTION_NAME,
                $connectionName,
            ));
        }

        $db = $this->database->connection($connectionName);
        if (!$db instanceof PostgresConnection) {
            throw new RuntimeException('Tariffler authority verifier requires a PostgreSQL control_plane connection.');
        }

        return $db;
    }
}
