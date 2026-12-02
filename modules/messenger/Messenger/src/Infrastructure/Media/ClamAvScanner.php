<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Media;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexChassis\Runtime\ConnectionHygiene;
use FlexCrm\Modules\Messenger\Application\Ports\MalwareScanner;

final readonly class ClamAvScanner implements MalwareScanner
{
    public function __construct(private string $endpoint, private ConnectionHygiene $hygiene) {}

    public function scan(string $path): array
    {
        $this->hygiene->assertIdle();
        $deadline = hrtime(true) + 10_000_000_000;
        $versionSocket = $this->connect();
        try {
            $this->write($versionSocket, "zVERSION\0", $deadline);
            $version = $this->read($versionSocket, $deadline);
        } finally {
            fclose($versionSocket);
        }

        if (preg_match('/\AClamAV ([0-9]+\.[0-9]+\.[0-9]+)\/([0-9]+)\/[^\x00\r\n]+\z/', $version, $match) !== 1
            || version_compare($match[1], '1.5.5', '<')) {
            throw $this->unavailable();
        }

        $file = fopen($path, 'rb');
        if ($file === false) {
            throw $this->unavailable();
        }
        try {
            $stream = $this->connect();
            try {
                $this->write($stream, "zINSTREAM\0", $deadline);
                while (!feof($file)) {
                    $data = fread($file, 65536);
                    if ($data === false || ($data === '' && !feof($file))) {
                        throw $this->unavailable();
                    }
                    if ($data !== '') {
                        $this->write($stream, pack('N', strlen($data)).$data, $deadline);
                    }
                }
                $this->write($stream, pack('N', 0), $deadline);
                $result = self::classify($this->read($stream, $deadline));
            } finally {
                fclose($stream);
            }
        } finally {
            fclose($file);
        }

        return ['clean' => $result, 'definitions' => $match[1].'/'.$match[2]];
    }

    public static function classify(string $response): bool
    {
        return match (true) {
            $response === 'stream: OK' => true,
            preg_match('/\Astream: [^\x00\r\n]+ FOUND\z/', $response) === 1 => false,
            default => throw new DomainProblem(ProblemCategory::Unavailable, 'messenger.malware_scan_unavailable', 'Malware scanner returned an unexpected response.', legacyCode: 'malware_scan_unavailable'),
        };
    }

    /** @return resource */
    private function connect(): mixed
    {
        $socket = @stream_socket_client($this->endpoint, $error, $message, 1.0);
        if ($socket === false) {
            throw $this->unavailable();
        }
        stream_set_blocking($socket, false);

        return $socket;
    }

    /** @param resource $socket */
    private function write($socket, string $data, int $deadline): void
    {
        while ($data !== '') {
            $this->wait($socket, $deadline, true);
            $size = @fwrite($socket, $data);
            if ($size === false || $size === 0) {
                throw $this->unavailable();
            }
            $data = substr($data, $size);
        }
    }

    /** @param resource $socket */
    private function read($socket, int $deadline): string
    {
        $data = '';
        while (strlen($data) < 4096) {
            $this->wait($socket, $deadline, false);
            $chunk = @fread($socket, 4096 - strlen($data));
            if ($chunk === false || $chunk === '') {
                break;
            }
            $data .= $chunk;
            if (str_ends_with($data, "\0")) {
                return substr($data, 0, -1);
            }
        }

        throw $this->unavailable();
    }

    /** @param resource $socket */
    private function wait($socket, int $deadline, bool $writing): void
    {
        $remaining = intdiv($deadline - hrtime(true), 1000);
        if ($remaining <= 0) {
            throw $this->unavailable();
        }
        $read = $writing ? [] : [$socket];
        $write = $writing ? [$socket] : [];
        $except = [];
        if (@stream_select($read, $write, $except, intdiv($remaining, 1_000_000), $remaining % 1_000_000) !== 1) {
            throw $this->unavailable();
        }
    }

    private function unavailable(): DomainProblem
    {
        return new DomainProblem(ProblemCategory::Unavailable, 'messenger.malware_scan_unavailable', 'Malware scanner is unavailable.', legacyCode: 'malware_scan_unavailable');
    }
}
