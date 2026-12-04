<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\VerticalHost\Application\Actions\RotateExternalWebhookSecretAction;
use FlexCrm\Modules\VerticalHost\Application\Actions\RotateExternalWebhookSecretInput;
use FlexCrm\Modules\VerticalHost\Domain\Contracts\InstalledAppRepository;
use FlexCrm\Modules\VerticalHost\Domain\Entities\AppLifecycleEvent;
use FlexCrm\Modules\VerticalHost\Domain\Entities\InstalledApp;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\AppCode;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\AppLifecycleState;
use FlexCrm\Modules\VerticalHost\Infrastructure\ExternalApps\StandardWebhooksSigner;
use FlexCrm\Modules\VerticalHost\Infrastructure\ExternalApps\StandardWebhooksVerifier;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7 as SdkUuidV7;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

$repoRoot = dirname(__DIR__, 5);
foreach ([
    '/packages/kernel/src/Identifiers/UuidV7.php',
    '/packages/kernel/src/Json/JsonObject.php',
    '/packages/kernel/src/Json/DuplicateJsonKeyException.php',
    '/packages/kernel/src/Json/StreamingJsonLexer.php',
    '/packages/kernel/src/Json/JcsCanonicalizer.php',
    '/packages/kernel/src/Problem/ProblemCategory.php',
    '/packages/kernel/src/Problem/FieldViolation.php',
    '/packages/kernel/src/Problem/DomainProblem.php',
    '/packages/sdk/src/ValueObjects/UuidV7.php',
    '/packages/sdk/src/Attributes/HttpMethod.php',
    '/packages/sdk/src/Attributes/IdempotencyPolicy.php',
    '/packages/sdk/src/Attributes/HitlPolicy.php',
    '/packages/sdk/src/Attributes/Operation.php',
    '/packages/sdk/src/Attributes/ExposeRest.php',
    '/packages/sdk/src/Attributes/ExposeWire.php',
    '/packages/sdk/src/Attributes/RequiresEntitlement.php',
    '/packages/sdk/src/Attributes/RequiresPermission.php',
    '/packages/sdk/src/Operations/OperationContext.php',
    '/modules/crm/VerticalHost/src/Domain/ValueObjects/AppCode.php',
    '/modules/crm/VerticalHost/src/Domain/ValueObjects/AppLifecycleState.php',
    '/modules/crm/VerticalHost/src/Domain/Entities/InstalledApp.php',
    '/modules/crm/VerticalHost/src/Domain/Entities/AppLifecycleEvent.php',
    '/modules/crm/VerticalHost/src/Domain/Contracts/InstalledAppRepository.php',
    '/modules/crm/VerticalHost/src/Infrastructure/ExternalApps/StandardWebhooksSigner.php',
    '/modules/crm/VerticalHost/src/Infrastructure/ExternalApps/StandardWebhooksVerifier.php',
    '/modules/crm/VerticalHost/src/Application/Actions/RotateExternalWebhookSecretInput.php',
    '/modules/crm/VerticalHost/src/Application/Actions/RotateExternalWebhookSecretOutput.php',
    '/modules/crm/VerticalHost/src/Application/Actions/RotateExternalWebhookSecretAction.php',
] as $rel) {
    if (is_file($repoRoot.$rel)) {
        require_once $repoRoot.$rel;
    }
}

final class StandardWebhooksDualWindowTest extends TestCase
{
    private const string ACCOUNT_ID = '01960000-0000-7000-8000-000000000042';
    private const string COMPANY_ID = '01960000-0000-7000-8000-000000000201';
    private const string ACTOR_ID = '01960000-0000-7000-8000-000000000777';
    private const string APP_ID = '01960000-0000-7000-8000-000000001111';
    private const string TRACEPARENT = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01';

    #[Test]
    public function verifiesSignaturesUnderBothCurrentAndPreviousSecretDuringRotation(): void
    {
        $now = new DateTimeImmutable('2026-12-04T10:00:00Z', new DateTimeZone('UTC'));
        $nowUnix = $now->getTimestamp();
        $masterKey = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES);
        $signer = new StandardWebhooksSigner();

        $oldRawSecret = random_bytes(32);
        $oldKid = 'whk_initial_v1';
        $oldEnc = $signer->encryptSecret($oldRawSecret, $masterKey, self::ACCOUNT_ID, self::APP_ID, $oldKid);

        $secretRow = [
            'webhook_secret_enc' => $oldEnc,
            'webhook_prev_secret_enc' => null,
            'webhook_secret_kid' => $oldKid,
            'webhook_prev_secret_kid' => null,
        ];
        /** @var list<AppLifecycleEvent> $events */
        $events = [];
        $txEntered = false;

        $app = $this->makePartnerApp($now);
        $repo = $this->makeRepo($app, $events);

        $rotateAction = new RotateExternalWebhookSecretAction(
            installedApps: $repo,
            encryptionMasterKey: $masterKey,
            secretRotationStore: static function (string $accountId, string $installedAppId, string $newEnc, string $newKid) use (&$secretRow): array {
                $prevEnc = $secretRow['webhook_secret_enc'];
                $prevKid = $secretRow['webhook_secret_kid'];
                $secretRow['webhook_prev_secret_enc'] = $prevEnc;
                $secretRow['webhook_prev_secret_kid'] = $prevKid;
                $secretRow['webhook_secret_enc'] = $newEnc;
                $secretRow['webhook_secret_kid'] = $newKid;

                return ['previous_secret_enc' => $prevEnc, 'previous_kid' => $prevKid];
            },
            txRunner: static function (callable $fn) use (&$txEntered) {
                $txEntered = true;

                return $fn();
            },
            clock: static fn (): DateTimeImmutable => $now,
        );

        $rotated = $rotateAction->execute(
            new RotateExternalWebhookSecretInput(appSlug: 'partner_diadoc', rotationGraceSeconds: 300),
            $this->makeContext(),
        );

        self::assertTrue($txEntered);
        self::assertSame($oldKid, $rotated->previousSecretKid);
        self::assertNotSame($oldKid, $rotated->newSecretKid);
        self::assertCount(1, $events);
        self::assertSame('manual_webhook_secret_rotation', $events[0]->reasonCode);
        self::assertNotNull($secretRow['webhook_prev_secret_enc']);

        $newRawSecret = base64_decode($rotated->newSigningSecretBase64, true);
        self::assertIsString($newRawSecret);
        self::assertSame(32, strlen($newRawSecret));

        /** @var array<string, bool> $replayCache */
        $replayCache = [];
        $verifier = new StandardWebhooksVerifier(
            replayFenceClaimer: static function (string $key, int $ttl) use (&$replayCache): bool {
                if (isset($replayCache[$key]) || $ttl !== 360) {
                    return false;
                }
                $replayCache[$key] = true;

                return true;
            },
        );

        $windowExpiresUnix = $nowUnix + 300;
        $payload = ['event' => 'doc.signed', 'doc_id' => '01960000-0000-7000-8000-000000005555'];

        // 1. Signature under NEW current key passes within rotation window
        $signedWithNew = $signer->sign('msg_new_1', $nowUnix + 10, $payload, $newRawSecret);
        $resNew = $verifier->verifyWithEncryptedSecrets(
            headers: $signedWithNew['headers'],
            rawBody: $signedWithNew['canonical_body'],
            accountId: self::ACCOUNT_ID,
            installedAppId: self::APP_ID,
            masterKey: $masterKey,
            webhookSecretEnc: $secretRow['webhook_secret_enc'],
            webhookSecretKid: $secretRow['webhook_secret_kid'],
            webhookPrevSecretEnc: $secretRow['webhook_prev_secret_enc'],
            webhookPrevSecretKid: $secretRow['webhook_prev_secret_kid'],
            rotationWindowExpiresAtUnix: $windowExpiresUnix,
            nowUnix: $nowUnix + 15,
        );
        self::assertTrue($resNew['verified']);
        self::assertSame('current', $resNew['matched_key_slot']);
        self::assertSame($rotated->newSecretKid, $resNew['matched_kid']);

        // 1b. If webhookPrevSecretKid is null while webhookPrevSecretEnc is present, current key MUST still verify cleanly
        $signedNullPrevKid = $signer->sign('msg_new_null_prev_kid', $nowUnix + 16, $payload, $newRawSecret);
        $resNullPrevKid = $verifier->verifyWithEncryptedSecrets(
            headers: $signedNullPrevKid['headers'],
            rawBody: $signedNullPrevKid['canonical_body'],
            accountId: self::ACCOUNT_ID,
            installedAppId: self::APP_ID,
            masterKey: $masterKey,
            webhookSecretEnc: $secretRow['webhook_secret_enc'],
            webhookSecretKid: $secretRow['webhook_secret_kid'],
            webhookPrevSecretEnc: $secretRow['webhook_prev_secret_enc'],
            webhookPrevSecretKid: null,
            rotationWindowExpiresAtUnix: $windowExpiresUnix,
            nowUnix: $nowUnix + 17,
        );
        self::assertTrue($resNullPrevKid['verified']);
        self::assertSame('current', $resNullPrevKid['matched_key_slot']);

        // 2. Signature under PREVIOUS key also passes within rotation window
        $signedWithOld = $signer->sign('msg_old_1', $nowUnix + 20, $payload, $oldRawSecret);
        $resOld = $verifier->verifyWithEncryptedSecrets(
            headers: $signedWithOld['headers'],
            rawBody: $signedWithOld['canonical_body'],
            accountId: self::ACCOUNT_ID,
            installedAppId: self::APP_ID,
            masterKey: $masterKey,
            webhookSecretEnc: $secretRow['webhook_secret_enc'],
            webhookSecretKid: $secretRow['webhook_secret_kid'],
            webhookPrevSecretEnc: $secretRow['webhook_prev_secret_enc'],
            webhookPrevSecretKid: $secretRow['webhook_prev_secret_kid'],
            rotationWindowExpiresAtUnix: $windowExpiresUnix,
            nowUnix: $nowUnix + 25,
        );
        self::assertTrue($resOld['verified']);
        self::assertSame('previous', $resOld['matched_key_slot']);
        self::assertSame($oldKid, $resOld['matched_kid']);

        // 3. After rotation window closes, old key MUST be rejected with 401
        $afterWindowUnix = $windowExpiresUnix + 5;
        $signedOldExpired = $signer->sign('msg_old_after', $afterWindowUnix, $payload, $oldRawSecret);
        try {
            $_ = $verifier->verifyWithEncryptedSecrets(
                headers: $signedOldExpired['headers'],
                rawBody: $signedOldExpired['canonical_body'],
                accountId: self::ACCOUNT_ID,
                installedAppId: self::APP_ID,
                masterKey: $masterKey,
                webhookSecretEnc: $secretRow['webhook_secret_enc'],
                webhookSecretKid: $secretRow['webhook_secret_kid'],
                webhookPrevSecretEnc: $secretRow['webhook_prev_secret_enc'],
                webhookPrevSecretKid: $secretRow['webhook_prev_secret_kid'],
                rotationWindowExpiresAtUnix: $windowExpiresUnix,
                nowUnix: $afterWindowUnix,
            );
            self::fail('Expected previous key to be rejected once rotation window closed.');
        } catch (DomainProblem $e) {
            self::assertSame(401, $e->httpStatus());
            self::assertSame('webhook.invalid_signature', $e->errorCode);
        }
    }

    #[Test]
    public function rejectsStaleTimestampTamperedBodyAndReplayedWebhookId(): void
    {
        $nowUnix = 1_796_131_200;
        $secret = random_bytes(32);
        $signer = new StandardWebhooksSigner();

        /** @var array<string, bool> $replayCache */
        $replayCache = [];
        $verifier = new StandardWebhooksVerifier(
            replayFenceClaimer: static function (string $key, int $ttl) use (&$replayCache): bool {
                if (isset($replayCache[$key]) || $ttl !== 360) {
                    return false;
                }
                $replayCache[$key] = true;

                return true;
            },
        );

        $payload = ['event' => 'doc.updated', 'amount_minor' => 50000];

        // 1. Stale timestamp (> 300s drift) -> 401 webhook.timestamp_out_of_window
        $staleSigned = $signer->sign('msg_stale_1', $nowUnix - 301, $payload, $secret);
        try {
            $_ = $verifier->verify(
                headers: $staleSigned['headers'],
                rawBody: $staleSigned['canonical_body'],
                installedAppId: self::APP_ID,
                currentRawSecret: $secret,
                currentKid: 'whk_v1',
                nowUnix: $nowUnix,
            );
            self::fail('Expected stale webhook timestamp to be rejected.');
        } catch (DomainProblem $e) {
            self::assertSame(401, $e->httpStatus());
            self::assertSame('webhook.timestamp_out_of_window', $e->errorCode);
        }

        // 2. Tampered body / invalid signature -> 401 webhook.invalid_signature
        $validSigned = $signer->sign('msg_valid_1', $nowUnix, $payload, $secret);
        try {
            $_ = $verifier->verify(
                headers: $validSigned['headers'],
                rawBody: '{"amount_minor":999999,"event":"doc.updated"}',
                installedAppId: self::APP_ID,
                currentRawSecret: $secret,
                currentKid: 'whk_v1',
                nowUnix: $nowUnix,
            );
            self::fail('Expected tampered webhook body to be rejected.');
        } catch (DomainProblem $e) {
            self::assertSame(401, $e->httpStatus());
            self::assertSame('webhook.invalid_signature', $e->errorCode);
        }

        // 3. First delivery succeeds; replayed webhook-id -> 409 webhook.replay_detected
        $first = $verifier->verify(
            headers: $validSigned['headers'],
            rawBody: $validSigned['canonical_body'],
            installedAppId: self::APP_ID,
            currentRawSecret: $secret,
            currentKid: 'whk_v1',
            nowUnix: $nowUnix + 5,
        );
        self::assertTrue($first['verified']);

        try {
            $_ = $verifier->verify(
                headers: $validSigned['headers'],
                rawBody: $validSigned['canonical_body'],
                installedAppId: self::APP_ID,
                currentRawSecret: $secret,
                currentKid: 'whk_v1',
                nowUnix: $nowUnix + 10,
            );
            self::fail('Expected duplicate webhook-id replay to fail with 409.');
        } catch (DomainProblem $e) {
            self::assertSame(409, $e->httpStatus());
            self::assertSame('webhook.replay_detected', $e->errorCode);
        }
    }

    private function makePartnerApp(DateTimeImmutable $now): InstalledApp
    {
        return new InstalledApp(
            id: self::APP_ID,
            accountId: self::ACCOUNT_ID,
            appCode: AppCode::fromString('vendor_diadoc.partner_diadoc'),
            slug: 'partner_diadoc',
            deliveryTier: 'external_app',
            trustTier: 'verified_partner',
            tariffSlot: 'app:partner_diadoc',
            companionExternalSlot: null,
            lifecycleState: AppLifecycleState::Active,
            installedVersion: '1.0.0',
            seedChecksumSha256: str_repeat('a', 64),
            manifestSnapshot: [],
            installedBy: self::ACTOR_ID,
            installedAt: $now,
            updatedAt: $now,
        );
    }

    /**
     * @param list<AppLifecycleEvent> $events
     */
    private function makeRepo(InstalledApp $app, array &$events): InstalledAppRepository
    {
        return new class($app, $events) implements InstalledAppRepository
        {
            /** @param list<AppLifecycleEvent> $events */
            public function __construct(
                private readonly InstalledApp $app,
                private array &$events,
            ) {}

            public function findBySlug(string $accountId, string $slug): ?InstalledApp
            {
                return $this->app->accountId === $accountId && $this->app->slug === $slug ? $this->app : null;
            }

            public function findByAppCode(string $accountId, string $appCode): ?InstalledApp
            {
                return null;
            }

            public function listForAccount(string $accountId): array
            {
                return [$this->app];
            }

            public function save(InstalledApp $app): void {}

            public function appendLifecycleEvent(AppLifecycleEvent $event): void
            {
                $this->events[] = $event;
            }
        };
    }

    private function makeContext(): OperationContext
    {
        return new OperationContext(
            accountId: SdkUuidV7::fromString(self::ACCOUNT_ID),
            activeCompanyId: SdkUuidV7::fromString(self::COMPANY_ID),
            companyMode: 'single',
            visibleCompanyIds: [self::COMPANY_ID],
            actorUserId: SdkUuidV7::fromString(self::ACTOR_ID),
            activeRoleId: null,
            orgScopeLtree: 'root',
            licensedAppSlots: ['plan:base'],
            policyEpoch: 1,
            operationId: SdkUuidV7::fromString(UuidV7::generate()),
            idempotencyKey: 'rotate-whk-'.UuidV7::generate(),
            traceparent: self::TRACEPARENT,
            deadlineMonotonicNs: hrtime(true) + 5_000_000_000,
            channel: 'rest',
        );
    }
}
