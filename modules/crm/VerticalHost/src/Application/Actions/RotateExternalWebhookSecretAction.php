<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Application\Actions;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\VerticalHost\Domain\Contracts\InstalledAppRepository;
use FlexCrm\Modules\VerticalHost\Domain\Entities\AppLifecycleEvent;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;
use SensitiveParameter;

#[Operation(
    id: 'vertical_host.external_apps.rotate_webhook_secret',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::NONE,
    transactional: true,
    defaultTimeoutMs: 3000,
    summary: 'Rotate external app Standard Webhooks 1.0 secret (dual-window XChaCha20-Poly1305 PAE) in Tx1 and log to mod.lifecycle_events.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/vertical-host/apps/{slug}/webhook-secret/rotate', successStatus: 200)]
#[ExposeWire(path: '/internal/v1/vertical-host/apps/rotate-webhook-secret', allowedCallers: ['crm', 'central'], mutation: true)]
#[RequiresPermission(permissionKey: 'entitlements.apps.manage', resourceParam: 'slug')]
final readonly class RotateExternalWebhookSecretAction
{
    /**
     * @param ?Closure(string, string, string, string): array{previous_secret_enc: ?string, previous_kid: ?string} $secretRotationStore
     *        `(accountId, installedAppId, newSecretEnc, newKid): array{previous_secret_enc: ?string, previous_kid: ?string}`
     *        Atomically moves `webhook_secret_enc` -> `webhook_prev_secret_enc` and stores new `webhook_secret_enc` + `webhook_secret_kid` in `mod.installed_apps`.
     * @param ?Closure(Closure(): RotateExternalWebhookSecretOutput): RotateExternalWebhookSecretOutput $txRunner
     * @param ?Closure(): DateTimeImmutable $clock
     */
    public function __construct(
        private InstalledAppRepository $installedApps,
        #[SensitiveParameter]
        private string $encryptionMasterKey,
        private ?Closure $secretRotationStore = null,
        private ?Closure $txRunner = null,
        private ?Closure $clock = null,
    ) {
        if (strlen($this->encryptionMasterKey) !== SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES) {
            throw new DomainProblem(
                category: ProblemCategory::Configuration,
                errorCode: 'webhook.invalid_master_key',
                detail: 'RotateExternalWebhookSecretAction requires a 32-byte XChaCha20-Poly1305 master key.',
            );
        }
    }

    #[\NoDiscard]
    public function execute(RotateExternalWebhookSecretInput $input, OperationContext $ctx): RotateExternalWebhookSecretOutput
    {
        if ($input->rotationGraceSeconds < 60 || $input->rotationGraceSeconds > 86400) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'webhook.invalid_rotation_grace',
                detail: 'rotationGraceSeconds must be between 60 and 86400.',
            );
        }

        $run = function () use ($input, $ctx): RotateExternalWebhookSecretOutput {
            $accountId = $ctx->accountId->value;
            $app = $this->installedApps->findBySlug($accountId, $input->appSlug);
            if ($app === null) {
                throw new DomainProblem(
                    category: ProblemCategory::NotFound,
                    errorCode: 'vertical_host.app_not_installed',
                    detail: sprintf('Application "%s" is not installed.', $input->appSlug),
                    context: ['slug' => $input->appSlug],
                );
            }

            if ($app->deliveryTier !== 'external_app') {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'vertical_host.not_external_app',
                    detail: sprintf('Application "%s" is not an external_app.', $input->appSlug),
                    context: ['slug' => $input->appSlug, 'delivery_tier' => $app->deliveryTier],
                );
            }

            $now = $this->clock !== null
                ? ($this->clock)()
                : new DateTimeImmutable('now', new DateTimeZone('UTC'));
            $windowExpires = $now->modify(sprintf('+%d seconds', $input->rotationGraceSeconds));

            $rawSecret = random_bytes(32);
            $newKid = 'whk_'.UuidV7::generate();
            $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
            $aad = self::encodePae([$accountId, $app->id, $newKid]);
            $newSecretEnc = $nonce.sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
                $rawSecret,
                $aad,
                $nonce,
                $this->encryptionMasterKey,
            );

            $prevKid = null;
            $hasPreviousSecret = false;
            if ($this->secretRotationStore !== null) {
                $rotated = ($this->secretRotationStore)($accountId, $app->id, $newSecretEnc, $newKid);
                $prevKid = $rotated['previous_kid'] ?? null;
                $hasPreviousSecret = is_string($rotated['previous_secret_enc'] ?? null)
                    && $rotated['previous_secret_enc'] !== '';
            }

            $eventId = UuidV7::generate();
            $idempotencyKey = $ctx->idempotencyKey ?? ('rotate_whk:'.$app->slug.':'.$ctx->operationId->value);
            $windowIso = $windowExpires->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');

            $this->installedApps->appendLifecycleEvent(new AppLifecycleEvent(
                id: $eventId,
                accountId: $accountId,
                installedAppId: $app->id,
                fromState: $app->lifecycleState,
                toState: $app->lifecycleState,
                operationId: $ctx->operationId->value,
                idempotencyKey: $idempotencyKey,
                actorId: $ctx->actorUserId->value,
                reasonCode: $input->reasonCode,
                detailsJson: [
                    'new_webhook_secret_kid' => $newKid,
                    'previous_webhook_secret_kid' => $prevKid,
                    'has_previous_secret' => $hasPreviousSecret,
                    'rotation_window_expires_at' => $windowIso,
                ],
                occurredAt: $now,
            ));

            return new RotateExternalWebhookSecretOutput(
                installedAppId: $app->id,
                appSlug: $app->slug,
                newSecretKid: $newKid,
                previousSecretKid: $prevKid,
                rotationWindowExpiresAt: $windowIso,
                lifecycleEventId: $eventId,
                newSigningSecretBase64: base64_encode($rawSecret),
            );
        };

        if ($this->txRunner !== null) {
            return ($this->txRunner)($run);
        }

        return $run();
    }

    /**
     * @param list<string> $pieces
     */
    private static function encodePae(array $pieces): string
    {
        $out = pack('P', count($pieces));
        foreach ($pieces as $piece) {
            $out .= pack('P', strlen($piece)).$piece;
        }

        return $out;
    }
}
