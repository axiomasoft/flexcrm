<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Application\Actions;

final readonly class RotateExternalWebhookSecretInput
{
    public function __construct(
        public string $appSlug,
        public int $rotationGraceSeconds = 3600,
        public string $reasonCode = 'manual_webhook_secret_rotation',
    ) {}
}
