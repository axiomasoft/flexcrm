<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Application\Actions;

use SensitiveParameter;

final readonly class RotateExternalWebhookSecretOutput
{
    public function __construct(
        public string $installedAppId,
        public string $appSlug,
        public string $newSecretKid,
        public ?string $previousSecretKid,
        public string $rotationWindowExpiresAt,
        public string $lifecycleEventId,
        #[SensitiveParameter]
        public string $newSigningSecretBase64,
    ) {}
}
