<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Tests\Integration;

use RuntimeException;

/** A WebSocket client for exercising the running Reverb container. */
final class ReverbTestSocket
{
    /** @var resource */
    private $stream;

    public function __construct(string $host, int $port, string $key, string $origin)
    {
        $stream = stream_socket_client("tcp://{$host}:{$port}", timeout: 2);
        if ($stream === false) {
            throw new RuntimeException('Could not connect to the test Reverb server.');
        }
        $this->stream = $stream;
        stream_set_timeout($stream, 4);
        $nonce = base64_encode(random_bytes(16));
        fwrite($stream, "GET /app/{$key}?protocol=7&client=js&version=8.4.0 HTTP/1.1\r\n"
            ."Host: {$host}:{$port}\r\nOrigin: http://{$origin}\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
            ."Sec-WebSocket-Key: {$nonce}\r\nSec-WebSocket-Version: 13\r\n\r\n");
        $status = fgets($stream);
        if ($status === false || !str_starts_with($status, 'HTTP/1.1 101 ')) {
            throw new RuntimeException('Reverb refused the WebSocket handshake.');
        }
        while (($header = fgets($stream)) !== "\r\n") {
            if ($header === false) {
                throw new RuntimeException('Incomplete WebSocket handshake.');
            }
        }
    }

    public function send(string $event, array $data): void
    {
        $json = json_encode(['event' => $event, 'data' => $data], JSON_THROW_ON_ERROR);
        $length = strlen($json);
        $mask = random_bytes(4);
        $payload = $json ^ substr(str_repeat($mask, intdiv($length + 3, 4)), 0, $length);
        $lengthField = $length < 126 ? chr(0x80 | $length) : pack('Cn', 0x80 | 126, $length);
        $frame = "\x81".$lengthField.$mask.$payload;
        if (fwrite($this->stream, $frame) !== strlen($frame)) {
            throw new RuntimeException('Could not send the WebSocket frame.');
        }
    }

    public function receive(): ?array
    {
        $header = stream_get_contents($this->stream, 2);
        if ($header === '' && feof($this->stream)) {
            return null;
        }
        if (strlen((string) $header) !== 2) {
            throw new RuntimeException('Timed out waiting for a WebSocket frame.');
        }
        $opcode = ord($header[0]) & 0x0f;
        if ($opcode === 8) {
            return null;
        }
        $length = ord($header[1]);
        if ($opcode !== 1 || $length > 126) {
            throw new RuntimeException('Unexpected WebSocket frame.');
        }
        if ($length === 126) {
            $length = unpack('n', stream_get_contents($this->stream, 2))[1];
        }

        return json_decode(stream_get_contents($this->stream, $length), true, flags: JSON_THROW_ON_ERROR);
    }

    public function readableWithin(int $milliseconds): bool
    {
        $ready = [$this->stream];
        $write = $except = null;
        $count = stream_select($ready, $write, $except, 0, $milliseconds * 1000);
        if ($count === false) {
            throw new RuntimeException('Could not check the WebSocket.');
        }

        return $count !== 0;
    }

    public function __destruct()
    {
        if (isset($this->stream)) {
            fclose($this->stream);
        }
    }
}
