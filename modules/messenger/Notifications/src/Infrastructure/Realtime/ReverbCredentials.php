<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Infrastructure\Realtime;

use Illuminate\Contracts\Config\Repository;
use RuntimeException;

final readonly class ReverbCredentials
{
    public function __construct(private Repository $config) {}

    /** @return array{string, string, string, array{host: string, port: int, scheme: string}} */
    public function read(): array
    {
        $settings = $this->config->get('broadcasting.connections.reverb');
        $key = $settings['key'] ?? null;
        $secret = $settings['secret'] ?? null;
        $app = $settings['app_id'] ?? null;
        $options = $settings['options'] ?? [];
        if (!is_string($key) || $key === '' || !is_string($secret) || $secret === '' || !is_string($app)
            || preg_match('/\A[A-Za-z0-9_-]+\z/', $app) !== 1 || !is_string($options['host'] ?? null)
            || preg_match('/\A[A-Za-z0-9.-]+\z/', $options['host']) !== 1 || !is_int($options['port'] ?? null)
            || !in_array($options['scheme'] ?? null, ['http', 'https'], true)) {
            throw new RuntimeException('Missing or invalid Comms Reverb credentials.');
        }

        return [$key, $secret, $app, $options];
    }
}
