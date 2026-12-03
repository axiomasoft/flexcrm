<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Infrastructure;

use DOMDocument;
use DOMXPath;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\Calendar\Contracts\CalDavTransport;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Calendar\Domain\Problems\CalendarProblems;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\HandlerStack;
use LogicException;
use Psr\Http\Message\ResponseInterface;

final readonly class HttpCalDavTransport implements CalDavTransport
{
    public function __construct(private ScopedDatabasePort $database) {}

    public function pull(string $endpoint, string $credentials, ?string $cursor): array
    {
        $body = '<d:sync-collection xmlns:d="DAV:"><d:sync-token>'.$this->xml($cursor ?? '')
            .'</d:sync-token><d:sync-level>1</d:sync-level><d:prop><d:getetag/></d:prop></d:sync-collection>';
        $response = $this->request('REPORT', $endpoint, $credentials, $body, ['Depth' => '1']);
        $complete = $cursor === null;
        if (in_array($response->getStatusCode(), [403, 405, 410, 501], true)) {
            $complete = true;
            $response = $this->request('PROPFIND', $endpoint, $credentials,
                '<d:propfind xmlns:d="DAV:"><d:prop><d:getetag/><d:resourcetype/></d:prop></d:propfind>', ['Depth' => '1']);
        }
        $xml = $this->multiStatus($response);
        $next = $xml->evaluate('string(/d:multistatus/d:sync-token)');
        $items = $this->rows($xml, $endpoint);
        $fetch = array_filter($items, static fn (array $row): bool => $row['etag'] !== null);
        foreach (array_chunk($fetch, 50, true) as $chunk) {
            $hrefs = implode('', array_map(fn (string $href): string => '<d:href>'.$this->xml($href).'</d:href>', array_keys($chunk)));
            $result = $this->request('REPORT', $endpoint, $credentials,
                '<c:calendar-multiget xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav">'
                .'<d:prop><d:getetag/><c:calendar-data/></d:prop>'.$hrefs.'</c:calendar-multiget>', ['Depth' => '1']);
            $loaded = $this->rows($this->multiStatus($result), $endpoint);
            foreach ($chunk as $href => $_) {
                if (!isset($loaded[$href]) || ($loaded[$href]['etag'] !== null && $loaded[$href]['ical'] === null)) {
                    throw $this->unavailable();
                }
                $items[$href] = $loaded[$href];
            }
        }

        return ['cursor' => $next === '' ? null : $next, 'items' => array_values($items), 'complete' => $complete];
    }

    public function put(string $endpoint, string $credentials, string $href, string $ical, ?string $etag): array
    {
        $uri = $this->objectUri($endpoint, $href);
        if ($uri === null || ($etag !== null && !preg_match('/\A"[^"\r\n]*"\z/', $etag))) {
            throw $this->unavailable();
        }
        $response = $this->request('PUT', $uri, $credentials, $ical, ['Content-Type' => 'text/calendar; charset=utf-8']
            + ($etag === null ? ['If-None-Match' => '*'] : ['If-Match' => $etag]));

        return ['status' => $response->getStatusCode(), 'etag' => $response->hasHeader('ETag') ? $response->getHeaderLine('ETag') : null];
    }

    public function validateEndpoint(string $endpoint): void
    {
        $this->destination($endpoint);
        $parts = parse_url($endpoint);
        if (!str_ends_with($parts['path'] ?? '', '/')) {
            throw CalendarProblems::invalid('A CalDAV collection URL must end with a slash.');
        }
    }

    private function request(string $method, string $uri, string $credentials, string $body, array $headers): ResponseInterface
    {
        if ($this->database->isActive()) {
            throw new LogicException('CalDAV transport requires transaction level zero.');
        }
        [$host, $port, $ip] = $this->destination($uri);
        [$user, $password] = json_decode($credentials, true, flags: JSON_THROW_ON_ERROR);
        $client = new Client(['handler' => HandlerStack::create(new CurlHandler())]);

        return $client->request($method, $uri, [
            'auth' => [$user, $password], 'body' => $body,
            'headers' => $headers + ['Content-Type' => 'application/xml; charset=utf-8'], 'timeout' => 8, 'connect_timeout' => 2,
            'allow_redirects' => false, 'http_errors' => false, 'proxy' => '', 'decode_content' => false,
            'curl' => [CURLOPT_RESOLVE => [$host.':'.$port.':'.$ip], CURLOPT_MAXFILESIZE => 4 * 1024 * 1024],
            'on_headers' => function (ResponseInterface $response): void {
                if ((int) $response->getHeaderLine('Content-Length') > 4 * 1024 * 1024) {
                    throw $this->unavailable();
                }
            },
        ]);
    }

    private function destination(string $uri): array
    {
        $parts = parse_url($uri);
        $host = strtolower($parts['host'] ?? '');
        $port = $parts['port'] ?? 443;
        $allowed = json_decode(getenv('FLEXCRM_CALDAV_DESTINATIONS') ?: '{}', true, flags: JSON_THROW_ON_ERROR);
        $ip = $allowed[$host.':'.$port] ?? null;
        if (($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment']) || str_contains($uri, '\\')
            || !preg_match('/\A[a-z0-9][a-z0-9.-]*\z/', $host) || !is_string($ip)
            || !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE)) {
            throw CalendarProblems::invalid('The CalDAV destination is unavailable.');
        }

        return [$host, $port, $ip];
    }

    private function multiStatus(ResponseInterface $response): DOMXPath
    {
        $xml = (string) $response->getBody();
        $document = new DOMDocument();
        if ($response->getStatusCode() !== 207 || strlen($xml) > 4 * 1024 * 1024 || str_contains($xml, "\0") || stripos($xml, '<!DOCTYPE') !== false
            || !@$document->loadXML($xml, LIBXML_NONET)
            || $document->documentElement?->namespaceURI !== 'DAV:' || $document->documentElement?->localName !== 'multistatus') {
            throw $this->unavailable();
        }
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('d', 'DAV:');
        $xpath->registerNamespace('c', 'urn:ietf:params:xml:ns:caldav');

        return $xpath;
    }

    private function rows(DOMXPath $xml, string $endpoint): array
    {
        $rows = [];
        foreach ($xml->query('/d:multistatus/d:response') as $entry) {
            $href = $xml->evaluate('string(d:href)', $entry);
            if ($this->objectUri($endpoint, $href) === null || $xml->evaluate('boolean(.//d:collection)', $entry)) {
                continue;
            }
            $gone = preg_match('/\s(404|410)(?:\s|$)/', $xml->evaluate('string(d:status)', $entry)) === 1;
            $etag = $xml->evaluate('string(.//d:getetag)', $entry);
            $ical = $xml->evaluate('string(.//c:calendar-data)', $entry);
            if ((!$gone && $etag === '') || isset($rows[$href]) || count($rows) >= 500) {
                throw $this->unavailable();
            }
            $rows[$href] = ['href' => $href, 'etag' => $gone ? null : $etag, 'ical' => $ical === '' ? null : $ical];
        }

        return $rows;
    }

    private function objectUri(string $endpoint, string $href): ?string
    {
        $parts = parse_url($endpoint);
        $base = $parts['path'] ?? '/';
        if (!str_starts_with($href, $base)) {
            return null;
        }
        $name = substr($href, strlen($base));
        $decoded = rawurldecode($name);
        if ($name === '' || !preg_match('/\A[A-Za-z0-9_.%~-]+\z/', $name) || !preg_match('/\A[^\/\\\\?#\x00-\x1f]+\.ics\z/i', $decoded)) {
            return null;
        }

        return $endpoint.$name;
    }

    private function unavailable(): DomainProblem
    {
        return CalendarProblems::fromCode('cal.sync.remote_unavailable', 503, 'The remote calendar could not be synchronized.');
    }

    private function xml(string $text): string
    {
        return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
