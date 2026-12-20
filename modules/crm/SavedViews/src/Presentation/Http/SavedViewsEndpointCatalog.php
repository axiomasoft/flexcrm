<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Presentation\Http;

use BackedEnum;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Identifiers\UuidV7 as OperationId;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexChassis\Runtime\Http\OperationRouteRegistrar;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;
use FlexCrm\Modules\SavedViews\Application\Actions\CreateSavedViewAction;
use FlexCrm\Modules\SavedViews\Application\Actions\CreateSavedViewInput;
use FlexCrm\Modules\SavedViews\Application\Actions\CreateSavedViewOutput;
use FlexCrm\Modules\SavedViews\Application\Queries\ExecuteSavedViewInput;
use FlexCrm\Modules\SavedViews\Application\Queries\ExecuteSavedViewQuery;
use FlexCrm\Modules\SavedViews\Application\Queries\ListSavedViewsInput;
use FlexCrm\Modules\SavedViews\Application\Queries\ListSavedViewsOutput;
use FlexCrm\Modules\SavedViews\Application\Queries\ListSavedViewsQuery;
use FlexCrm\Modules\SavedViews\Domain\Contracts\SavedViewRepository;
use FlexCrm\Modules\SavedViews\Domain\Entities\SavedView;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use JsonSerializable;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Throwable;

/**
 * Declarative REST v1 endpoint catalog for `SavedViews`:
 * - `GET  /api/v1/views/saved-views`
 * - `POST /api/v1/views/saved-views` (201, required `Idempotency-Key`, 409 `idempotency_conflict`)
 * - `POST /api/v1/views/saved-views/{viewId}/execute` (`from_route: ['viewId' => 'viewId']`, `where_uuid: ['viewId']`, optional `Idempotency-Key`)
 */
final class SavedViewsEndpointCatalog
{
    private const string CREATE_HANDLER_BINDING = 'flexcrm.saved_views.http.create_handler';

    private const string LIST_HANDLER_BINDING = 'flexcrm.saved_views.http.list_handler';

    public static function register(Router $router, Application $app): void
    {
        self::bindHttpHandlers($app);

        $readSpecs = [
            [
                'method' => 'GET',
                'path' => 'saved-views',
                'handler' => self::LIST_HANDLER_BINDING,
                'input' => ListSavedViewsInput::class,
                'operation_id' => 'views.saved_views.list',
                'permission' => 'views.view.read',
                'require_idempotency_key' => false,
                'mutation' => false,
            ],
            [
                'method' => 'POST',
                'path' => 'saved-views/{viewId}/execute',
                'handler' => ExecuteSavedViewQuery::class,
                'input' => ExecuteSavedViewInput::class,
                'operation_id' => 'views.saved_views.execute',
                'permission' => 'views.view.execute',
                'from_route' => ['viewId' => 'viewId'],
                'where_uuid' => ['viewId'],
                'require_idempotency_key' => false,
                'mutation' => false,
            ],
        ];

        $writeSpecs = [
            [
                'method' => 'POST',
                'path' => 'saved-views',
                'handler' => self::CREATE_HANDLER_BINDING,
                'input' => CreateSavedViewInput::class,
                'operation_id' => 'views.saved_views.create',
                'permission' => 'views.view.create',
                'success_status' => 201,
                'require_idempotency_key' => true,
                'mutation' => true,
            ],
        ];

        $contextFactory = static fn (Request $request, array $spec): OperationContext => self::context($request, $app, $spec);
        $errorMapper = static fn (Throwable $error, Request $request, array $spec): ?Response => self::mapError($error, $request);
        $responder = static fn (mixed $output, Request $request, array $spec): Response => self::respond($output, $spec);

        $router->prefix('api/v1/views')
            ->middleware(['api'])
            ->group(static function (Router $group) use ($app, $readSpecs, $writeSpecs, $contextFactory, $errorMapper, $responder): void {
                $group->middleware('throttle:api-read')->group(
                    static function (Router $readGroup) use ($app, $readSpecs, $contextFactory, $errorMapper, $responder): void {
                        OperationRouteRegistrar::registerRoutes(
                            $readGroup,
                            $app,
                            $readSpecs,
                            $contextFactory,
                            errorMapper: $errorMapper,
                            responder: $responder,
                        );
                    },
                );
                $group->middleware('throttle:api-write')->group(
                    static function (Router $writeGroup) use ($app, $writeSpecs, $contextFactory, $errorMapper, $responder): void {
                        OperationRouteRegistrar::registerRoutes(
                            $writeGroup,
                            $app,
                            $writeSpecs,
                            $contextFactory,
                            errorMapper: $errorMapper,
                            responder: $responder,
                        );
                    },
                );
            });
    }

    /**
     * @param array<string, mixed> $spec
     */
    private static function context(Request $request, Application $app, array $spec): OperationContext
    {
        $started = hrtime(true);
        $requireKey = (bool) ($spec['require_idempotency_key'] ?? false);
        $isMutation = (bool) ($spec['mutation'] ?? false);
        $keys = $request->headers->all('Idempotency-Key');

        if ($requireKey) {
            if (count($keys) !== 1 || ! is_string($keys[0]) || ! OperationContext::isValidIdempotencyKey($keys[0])) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'protocol.validation_failed',
                    detail: 'A single valid Idempotency-Key header is required.',
                    httpStatusOverride: 422,
                );
            }
            if ($request->query->count() !== 0) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'protocol.validation_failed',
                    detail: 'Unexpected query parameters on saved view creation.',
                    httpStatusOverride: 422,
                );
            }
            $idempotencyKey = $keys[0];
        } else {
            if (count($keys) > 1) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'protocol.validation_failed',
                    detail: 'Multiple Idempotency-Key headers are not allowed.',
                    httpStatusOverride: 422,
                );
            }
            $rawKey = $keys[0] ?? null;
            if (is_string($rawKey) && $rawKey !== '') {
                if (! OperationContext::isValidIdempotencyKey($rawKey)) {
                    throw new DomainProblem(
                        category: ProblemCategory::Validation,
                        errorCode: 'protocol.validation_failed',
                        detail: 'Invalid Idempotency-Key header format.',
                        httpStatusOverride: 422,
                    );
                }
                $idempotencyKey = $rawKey;
            } else {
                $idempotencyKey = null;
            }
        }

        if (! $app->bound(AccessPipeline::class)) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'views.access_denied',
                detail: 'Access pipeline is unavailable.',
            );
        }

        /** @var AccessPipeline $access */
        $access = $app->make(AccessPipeline::class);
        $permission = (string) ($spec['permission'] ?? 'views.view.read');
        $auth = $access->prepare(
            permission: $permission,
            fields: [],
            input: $isMutation ? [] : null,
            collection: ! $isMutation,
        );
        $request->attributes->set(PreparedAuthorization::class, $auth);

        $companyMode = 'scoped';
        $visibleCompanyIds = $auth->companyScopeIds !== [] ? array_values($auth->companyScopeIds) : [$auth->companyId];
        if (! in_array($auth->companyId, $visibleCompanyIds, true)) {
            $visibleCompanyIds[] = $auth->companyId;
        }

        if ($app->bound(ScopedDatabasePort::class)) {
            $dbPort = $app->make(ScopedDatabasePort::class);
            if ($dbPort instanceof ScopedDatabasePort) {
                $scope = $dbPort->isActive() ? $dbPort->scope() : $dbPort->run($dbPort->scope(...));
                $companyMode = $scope->scopeMode->value;
                if ($scope->visibleScopeIds !== []) {
                    $intersected = array_values(array_intersect($visibleCompanyIds, $scope->visibleScopeIds));
                    if ($intersected !== []) {
                        $visibleCompanyIds = $intersected;
                    }
                }
            }
        }

        return new OperationContext(
            accountId: UuidV7::fromString($auth->accountId),
            activeCompanyId: UuidV7::fromString($auth->companyId),
            companyMode: $companyMode,
            visibleCompanyIds: $visibleCompanyIds,
            actorUserId: UuidV7::fromString($auth->actorId),
            activeRoleId: UuidV7::fromString($auth->activeRoleId),
            orgScopeLtree: null,
            licensedAppSlots: [],
            policyEpoch: $auth->policyEpoch,
            operationId: UuidV7::fromString(OperationId::generate()),
            idempotencyKey: $idempotencyKey,
            traceparent: self::traceparent($request),
            deadlineMonotonicNs: $started + 5_000_000_000,
            channel: 'rest',
        );
    }

    private static function bindHttpHandlers(Application $app): void
    {
        $app->bind(self::LIST_HANDLER_BINDING, static fn (Application $c): object => new class($c) {
            public function __construct(private readonly Application $app) {}

            public function execute(ListSavedViewsInput $input, OperationContext $ctx): ListSavedViewsOutput
            {
                /** @var ListSavedViewsQuery $query */
                $query = $this->app->make(ListSavedViewsQuery::class);
                $request = $this->app->bound('request') ? $this->app->make('request') : null;
                $auth = $request instanceof Request ? $request->attributes->get(PreparedAuthorization::class) : null;

                if ($auth instanceof PreparedAuthorization && $this->app->bound(AccessPipeline::class)) {
                    /** @var AccessPipeline $access */
                    $access = $this->app->make(AccessPipeline::class);

                    /** @var ListSavedViewsOutput */
                    return $access->execute($auth, static fn (): ListSavedViewsOutput => $query->execute($input, $ctx));
                }

                return $query->execute($input, $ctx);
            }
        });

        $app->bind(self::CREATE_HANDLER_BINDING, static fn (Application $c): object => new class($c) {
            public function __construct(private readonly Application $app) {}

            public function execute(CreateSavedViewInput $input, OperationContext $ctx): CreateSavedViewOutput
            {
                /** @var CreateSavedViewAction $action */
                $action = $this->app->make(CreateSavedViewAction::class);
                $request = $this->app->bound('request') ? $this->app->make('request') : null;
                $auth = $request instanceof Request ? $request->attributes->get(PreparedAuthorization::class) : null;

                if (! $auth instanceof PreparedAuthorization || ! $this->app->bound(AccessPipeline::class)) {
                    return $action->execute($input, $ctx);
                }

                $idempotencyKey = $ctx->idempotencyKey;
                if ($idempotencyKey === null || ! OperationContext::isValidIdempotencyKey($idempotencyKey)) {
                    throw new DomainProblem(
                        category: ProblemCategory::Validation,
                        errorCode: 'protocol.validation_failed',
                        detail: 'A valid Idempotency-Key header is required.',
                        httpStatusOverride: 422,
                    );
                }

                // Phase 1 (Tx0): validate entityType against EntityFieldCatalog + resolve FLS + sanitize AST before opening Tx1.
                $entity = $action->prepareEntity($input, $ctx);

                $canonicalPayload = [
                    'entityType' => $entity->entityType->value,
                    'title' => $entity->title,
                    'viewType' => $entity->viewType->value,
                    'visibility' => $entity->visibility->value,
                    'creatorTimezone' => $entity->creatorTimezone,
                    'filterAstJson' => json_encode($entity->filterAst, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                    'sortSpecJson' => json_encode($entity->sortSpec, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                    'displayFields' => $entity->displayFields,
                ];
                $digestHex = hash('sha256', (new JcsCanonicalizer())->canonicalizeValue($canonicalPayload, zeroFloat: true));

                /** @var AccessPipeline $access */
                $access = $this->app->make(AccessPipeline::class);
                /** @var SavedViewRepository $views */
                $views = $this->app->make(SavedViewRepository::class);

                // Phase 2 (Tx1): revalidate epoch fence, fence idempotency key, insert saved view, and store receipt atomically.
                /** @var CreateSavedViewOutput */
                return $access->execute(
                    $auth,
                    static function (object $db) use ($views, $entity, $idempotencyKey, $digestHex, $auth): CreateSavedViewOutput {
                        if (! $db instanceof ConnectionInterface) {
                            $saved = $views->insert($entity->toRecord());

                            return CreateSavedViewOutput::fromEntity(SavedView::fromRecord($saved));
                        }

                        $fence = $db->selectOne(
                            "SELECT * FROM integration.fence_operation_v1(?, ?, decode(?, 'hex'), ?::uuid)",
                            ['views.saved_views.create', $idempotencyKey, $digestHex, $auth->principalId],
                            false,
                        );

                        $outcome = is_object($fence) ? ($fence->outcome ?? null) : null;
                        if ($outcome === 'busy') {
                            throw new DomainProblem(
                                category: ProblemCategory::Conflict,
                                errorCode: 'views.command_in_progress',
                                detail: 'Saved view creation is already in progress; retry.',
                                retryable: true,
                                httpStatusOverride: 409,
                                retryAfterSeconds: 1,
                                legacyCode: 'command_in_progress',
                            );
                        }
                        if ($outcome === 'mismatch') {
                            throw new DomainProblem(
                                category: ProblemCategory::Conflict,
                                errorCode: 'views.idempotency_conflict',
                                detail: 'The idempotency key was already used with a different request payload.',
                                httpStatusOverride: 409,
                                legacyCode: 'idempotency_conflict',
                            );
                        }
                        if ($outcome === 'replay') {
                            $decoded = json_decode((string) $fence->body, true, 64, JSON_THROW_ON_ERROR);
                            if (is_array($decoded)) {
                                return new CreateSavedViewOutput(
                                    viewId: (string) ($decoded['viewId'] ?? ''),
                                    entityType: (string) ($decoded['entityType'] ?? ''),
                                    title: (string) ($decoded['title'] ?? ''),
                                    viewType: (string) ($decoded['viewType'] ?? ''),
                                    visibility: (string) ($decoded['visibility'] ?? ''),
                                    creatorTimezone: (string) ($decoded['creatorTimezone'] ?? 'UTC'),
                                    filterAstJson: (string) ($decoded['filterAstJson'] ?? '{}'),
                                    sortSpecJson: (string) ($decoded['sortSpecJson'] ?? '[]'),
                                    displayFields: is_array($decoded['displayFields'] ?? null)
                                        ? array_values(array_map(strval(...), $decoded['displayFields']))
                                        : [],
                                    version: (int) ($decoded['version'] ?? 1),
                                );
                            }
                        }

                        $saved = $views->insert($entity->toRecord());
                        $output = CreateSavedViewOutput::fromEntity(SavedView::fromRecord($saved));
                        $body = get_object_vars($output);

                        $db->selectOne(
                            "SELECT integration.store_operation_v1(?, ?, decode(?, 'hex'), ?::uuid, ?::smallint, ?::jsonb)",
                            [
                                'views.saved_views.create',
                                $idempotencyKey,
                                $digestHex,
                                $auth->principalId,
                                201,
                                json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                            ],
                            false,
                        );

                        return $output;
                    },
                );
            }
        });
    }

    /**
     * @param array<string, mixed> $spec
     */
    private static function respond(mixed $output, array $spec): Response
    {
        $status = (int) ($spec['success_status'] ?? 200);
        if ($status === 204) {
            return new Response('', 204, ['Cache-Control' => 'no-store']);
        }

        $body = self::preserveDtoKeys($output);

        return new JsonResponse(
            data: $body,
            status: $status,
            headers: ['Cache-Control' => 'no-store'],
            options: JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );
    }

    private static function preserveDtoKeys(mixed $value): mixed
    {
        if ($value === null || is_scalar($value)) {
            return $value;
        }
        if ($value instanceof BackedEnum) {
            return $value->value;
        }
        if ($value instanceof JsonSerializable) {
            return self::preserveDtoKeys($value->jsonSerialize());
        }
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $out[$k] = self::preserveDtoKeys($v);
            }

            return $out;
        }
        if (is_object($value)) {
            $out = [];
            foreach (get_object_vars($value) as $prop => $propValue) {
                $out[$prop] = self::preserveDtoKeys($propValue);
            }

            return $out;
        }

        return $value;
    }

    private static function mapError(Throwable $error, Request $request): ?Response
    {
        $traceId = self::traceId($request);

        if ($error instanceof DomainProblem) {
            $status = $error->httpStatus();
            $code = self::normalizeCode($error->legacyV1Code() ?? $error->errorCode);

            return self::problem(
                status: $status,
                code: $code,
                detail: $error->getMessage(),
                retryable: $error->isRetryable(),
                traceId: $traceId,
                retryAfter: $error->retryAfterSeconds,
            );
        }

        if ($error instanceof WireError) {
            return self::problem(
                status: $error->status,
                code: self::normalizeCode($error->errorCode),
                detail: $error->getMessage(),
                retryable: $error->retryable,
                traceId: $traceId,
                retryAfter: $error->retryAfter,
            );
        }

        if ($error instanceof TooManyRequestsHttpException) {
            return self::problem(429, 'rate_limit_exceeded', 'Rate limit exceeded.', true, $traceId, 1);
        }

        if ($error instanceof QueryException) {
            $state = (string) ($error->errorInfo[0] ?? '');
            [$status, $code, $detail, $retryable] = match ($state) {
                '23503' => [404, 'views_not_found', 'Referenced saved view record was not found.', false],
                '23505' => [409, 'views_record_conflict', 'Saved view record conflicts with an existing record.', false],
                '23514', '22001', '22007', '22P02' => [422, 'validation_failed', 'Saved view input failed validation.', false],
                '42501' => [403, 'authorization_denied', 'The requested saved view operation is unavailable.', false],
                '55P03', '40001', '40P01' => [409, 'command_in_progress', 'Operation in progress; retry.', true],
                '57014' => [504, 'deadline_exceeded', 'Saved view operation timed out.', true],
                default => [503, 'views_unavailable', 'Saved view storage is temporarily unavailable.', true],
            };

            return self::problem($status, $code, $detail, $retryable, $traceId, $retryable ? 1 : null);
        }

        return null;
    }

    private static function normalizeCode(string $rawCode): string
    {
        $code = strtolower(trim($rawCode));
        if (str_starts_with($code, 'protocol.')) {
            $code = substr($code, strlen('protocol.'));
        }
        $code = str_replace('.', '_', $code);

        return preg_match('/\A[a-z][a-z0-9_]{1,95}\z/', $code) === 1 ? $code : 'views_error';
    }

    private static function problem(
        int $status,
        string $code,
        string $detail,
        bool $retryable,
        string $traceId,
        ?int $retryAfter = null,
    ): JsonResponse {
        $safeDetail = mb_substr(trim($detail) !== '' ? trim($detail) : 'Saved view request failed.', 0, 1000);
        $payload = [
            'type' => 'urn:flexcrm:error:'.$code,
            'title' => Response::$statusTexts[$status] ?? 'SavedViews error',
            'status' => $status,
            'detail' => $safeDetail,
            'error_code' => $code,
            'retryable' => $retryable,
            'trace_id' => $traceId,
        ];
        $headers = [
            'Content-Type' => 'application/problem+json',
            'Cache-Control' => 'no-store',
        ];
        if ($retryable || $retryAfter !== null) {
            $after = max(0, $retryAfter ?? 1);
            $payload['retry_after'] = $after;
            $headers['Retry-After'] = (string) $after;
        }

        return new JsonResponse(
            data: $payload,
            status: $status,
            headers: $headers,
            options: JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );
    }

    private static function traceparent(Request $request): string
    {
        $header = $request->header('traceparent');
        if (is_string($header) && preg_match('/\A[0-9a-f]{2}-[0-9a-f]{32}-[0-9a-f]{16}-[0-9a-f]{2}\z/', $header) === 1) {
            return $header;
        }

        return '00-'.bin2hex(random_bytes(16)).'-'.bin2hex(random_bytes(8)).'-01';
    }

    private static function traceId(Request $request): string
    {
        $header = $request->header('traceparent');
        if (is_string($header) && preg_match('/\A[0-9a-f]{2}-([0-9a-f]{32})-[0-9a-f]{16}-[0-9a-f]{2}\z/', $header, $matches) === 1) {
            return $matches[1];
        }

        return bin2hex(random_bytes(16));
    }
}
