<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure\Security;

use FlexChassis\Wire\WireError;

final readonly class AuditActiveSession
{
    public function __construct(public string $key, public string $channel)
    {
        if (preg_match('/\A[A-Za-z0-9._:-]{1,128}\z/', $key) !== 1
            || !in_array($channel, ['web_session', 'oauth_token', 'ws_reverb', 'mcp_session', 'queue_job'], true)) {
            throw self::denied();
        }
    }

    public static function from(mixed $key, mixed $channel): self
    {
        if (!is_string($key) || !is_string($channel)) {
            throw self::denied();
        }

        return new self($key, $channel);
    }

    private static function denied(): WireError
    {
        return new WireError('audit_session_denied', 403, 'A current audit role session is required.');
    }
}
