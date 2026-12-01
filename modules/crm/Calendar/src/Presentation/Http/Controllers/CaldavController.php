<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Presentation\Http\Controllers;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\AccessControl\Contracts\AccessPipelinePort;
use FlexCrm\Modules\Calendar\Contracts\CaldavPasswordStore;
use FlexCrm\Modules\Calendar\Infrastructure\FlexCrmCaldavBackend;
use FlexCrm\Modules\Calendar\Infrastructure\ScopedCaldavPrincipalBackend;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use Sabre\CalDAV;
use Sabre\DAV;
use Sabre\DAVACL;
use Sabre\HTTP;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;

final readonly class CaldavController
{
    public function __construct(private AccessPipelinePort $access, private ScopedDatabasePort $db,
        private CaldavPasswordStore $passwords, private FlexCrmCaldavBackend $backend) {}

    public function discovery(): RedirectResponse
    {
        return new RedirectResponse('/caldav/', 301);
    }

    public function __invoke(Request $request): Response
    {
        if (!$request->isSecure()) {
            return new Response(status: 403);
        }
        $user = $request->getUser();
        $password = $request->getPassword();
        if (!is_string($user) || !is_string($password) || !preg_match('/\A[0-9a-f]{64}\z/', $password)) {
            return $this->challenge();
        }
        $grant = $this->access->prepare('cal.dav.use', []);
        $hash = $this->access->execute($grant, fn (Connection $connection): ?string =>
            $this->passwords->hash($connection, $this->db->scope()));
        if ($user !== $grant->actorId || $hash === null || !str_starts_with($hash, '$argon2id$') || !password_verify($password, $hash)) {
            return $this->challenge();
        }
        $body = $request->getContent();
        if (strlen($body) > 262144 || stripos($body, '<!DOCTYPE') !== false || str_contains($body, "\0")) {
            return new Response(status: 400);
        }
        $principals = new ScopedCaldavPrincipalBackend($user);
        $server = new DAV\Server([new DAVACL\PrincipalCollection($principals), new CalDAV\CalendarRoot($principals, $this->backend)]);
        $server->setBaseUri('/caldav/');
        $server->addPlugin(new DAV\Auth\Plugin(new class($user, $password) extends DAV\Auth\Backend\AbstractBasic {
            public function __construct(private readonly string $user, private readonly string $password) {}
            protected function validateUserPass($username, $password): bool
            {
                return $username === $this->user && hash_equals($this->password, $password);
            }
        }));
        $server->addPlugin(new DAVACL\Plugin());
        $server->addPlugin(new CalDAV\Plugin());
        $server->addPlugin(new DAV\Sync\Plugin());
        $davRequest = new HTTP\Request($request->method(), $request->getRequestUri(), $request->headers->all(), $body);
        $davResponse = new HTTP\Response();
        $server->httpRequest = $davRequest;
        $server->httpResponse = $davResponse;
        try {
            $server->invokeMethod($davRequest, $davResponse, false);
        } catch (DAV\Exception $error) {
            return new Response(status: $error->getHTTPCode(), headers: ['Cache-Control' => 'no-store']);
        }

        $headers = $davResponse->getHeaders();
        $headers['Cache-Control'] = 'no-store';

        return new Response($davResponse->getBodyAsString(), $davResponse->getStatus(), $headers);
    }

    private function challenge(): Response
    {
        return new Response(status: 401, headers: ['WWW-Authenticate' => 'Basic realm="FlexCRM CalDAV"', 'Cache-Control' => 'no-store']);
    }
}
