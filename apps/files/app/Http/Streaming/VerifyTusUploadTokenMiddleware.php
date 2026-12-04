<?php

declare(strict_types=1);

namespace App\Http\Streaming;

use Closure;
use FlexCrm\Modules\DocumentVault\Domain\Problems\DocumentVaultProblems;
use FlexCrm\Modules\DocumentVault\Presentation\Http\Middleware\IdleTxGuard;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Verifies TUS `1.0.0` upload tokens, protocol version header, and `S04` zero-transaction state
 * prior to streaming upload chunks. Fails closed unless a configured HMAC secret or token store
 * validates the token.
 */
final readonly class VerifyTusUploadTokenMiddleware
{
    public const string ATTR_UPLOAD_TOKEN = 'files.tus.upload_token';
    public const string TUS_VERSION = '1.0.0';

    /**
     * @param ?Closure(string): bool $tokenVerifier
     */
    public function __construct(
        private ?DatabaseManager $database = null,
        private ?string $hmacSecret = null,
        private ?Closure $tokenVerifier = null,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        IdleTxGuard::assertZeroTransactions($this->database?->connection('pgsql'));

        $tusVersion = $request->headers->get('Tus-Resumable');
        if ($tusVersion !== self::TUS_VERSION) {
            throw DocumentVaultProblems::fromCode(
                'unsupported_tus_version',
                412,
                detail: 'Tus-Resumable: 1.0.0 header is required.',
            );
        }

        $uploadToken = (string) ($request->route('uploadToken') ?? $request->route('upload') ?? '');
        if (! $this->isValidToken($uploadToken)) {
            throw DocumentVaultProblems::fromCode(
                'invalid_upload_token',
                403,
                detail: 'Invalid or malformed TUS upload token.',
            );
        }

        $request->attributes->set(self::ATTR_UPLOAD_TOKEN, $uploadToken);

        return $next($request);
    }

    public function isValidToken(string $token): bool
    {
        if ($token === '') {
            return false;
        }

        if ($this->hmacSecret !== null && $this->hmacSecret !== '') {
            if (preg_match('/\A([A-Za-z0-9_-]+)\.([0-9a-f]{64})\z/', $token, $m) !== 1) {
                return false;
            }

            $expected = hash_hmac('sha256', $m[1], $this->hmacSecret);

            return hash_equals($expected, $m[2]);
        }

        if ($this->tokenVerifier !== null) {
            if (preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $token) !== 1) {
                return false;
            }

            return (bool) ($this->tokenVerifier)($token);
        }

        return false;
    }
}
