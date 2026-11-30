<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Http;

use Closure;
use FlexCrm\Modules\DocumentVault\Domain\Stream\ByteRange;
use OutOfRangeException;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class EncryptedStreamResponse
{
    /** @param Closure(): resource $open */
    public static function make(?string $range, int $size, Closure $open, bool $head = false): Response
    {
        $headers = [
            'Cache-Control' => 'private, no-store',
            'Pragma' => 'no-cache',
            'Accept-Ranges' => 'bytes',
            'Content-Type' => 'application/octet-stream',
            'Content-Disposition' => 'attachment',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Referrer-Policy' => 'no-referrer',
            'Strict-Transport-Security' => 'max-age=63072000; includeSubDomains',
            'X-Accel-Buffering' => 'no',
        ];
        try {
            $bytes = ByteRange::parse($range, $size);
        } catch (OutOfRangeException) {
            return new Response('', 416, $headers + ['Content-Range' => "bytes */{$size}"]);
        }
        $headers['Content-Length'] = (string) $bytes->length;
        if ($bytes->partial) {
            $end = $bytes->start + $bytes->length - 1;
            $headers['Content-Range'] = "bytes {$bytes->start}-{$end}/{$size}";
        }
        $status = $bytes->partial ? 206 : 200;
        if ($head) {
            return new Response('', $status, $headers);
        }

        return new StreamedResponse(static function () use ($open, $bytes): void {
            $stream = $open();
            try {
                if (fseek($stream, $bytes->start) !== 0) {
                    throw new RuntimeException('Unable to seek Vault stream.');
                }
                for ($remaining = $bytes->length; $remaining > 0; $remaining -= strlen($chunk)) {
                    $chunk = fread($stream, min(65_536, $remaining));
                    if ($chunk === false || $chunk === '') {
                        throw new RuntimeException('Vault stream ended while serving a verified range.');
                    }
                    echo $chunk;
                    if (connection_aborted()) {
                        break;
                    }
                }
            } finally {
                fclose($stream);
            }
        }, $status, $headers);
    }
}
