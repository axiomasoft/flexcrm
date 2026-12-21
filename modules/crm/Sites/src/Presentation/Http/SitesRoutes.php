<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sites\Presentation\Http;

use App\Http\Middleware\EnsureFeatureLicensed;
use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;
use FlexCrm\Modules\Sites\Application\Actions\AcceptFormSubmissionAction;
use FlexCrm\Modules\Sites\Application\Actions\ActivateSiteReleaseAction;
use FlexCrm\Modules\Sites\Application\Actions\BindSiteDomainAction;
use FlexCrm\Modules\Sites\Application\Actions\PreviewSiteReleaseAction;
use FlexCrm\Modules\Sites\Application\Actions\PublishSiteAction;
use FlexCrm\Modules\Sites\Application\Actions\SaveSiteFormRevisionAction;
use FlexCrm\Modules\Sites\Application\Dtos\AcceptFormSubmissionInput;
use FlexCrm\Modules\Sites\Application\Dtos\PublishSiteInput;
use FlexCrm\Modules\Sites\Application\Dtos\SavePageRevisionInput;
use FlexCrm\Modules\Sites\Application\Queries\ReadPublicFormReceiptQuery;
use FlexCrm\Modules\Sites\Application\Queries\ReadSiteReleaseOperationQuery;
use FlexCrm\Modules\Sites\Application\Queries\ResolvePublicSiteQuery;
use FlexCrm\Modules\Sites\Infrastructure\Repositories\AcceptFormSubmissionRepository;
use FlexCrm\Modules\Sites\Infrastructure\Repositories\PublishSiteRepository;
use FlexCrm\Modules\Sites\Infrastructure\Repositories\SavePageRevisionRepository;
use FlexCrm\Sdk\Operations\OperationContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

final class SitesRoutes
{
    private const string HOSTNAME_PATTERN = '/\A[a-z0-9][a-z0-9.-]{1,252}\z/';
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    public static function register(): void
    {
        Route::prefix('api/v1/sites')->name('sites.')
            ->middleware(['api', EnsureFeatureLicensed::class])
            ->group(static function (): void {
                Route::get('/', static function (Request $r, AccessPipeline $access): Response {
                    return self::respond(static function () use ($r, $access): Response {
                        $limit = self::parseLimit($r->query('limit'));
                        $grant = $access->prepare('sites.site.read', ['id', 'hostname', 'state', 'activeReleaseId', 'version', 'updatedAt'], collection: true);
                        self::assertCompanyGrant($grant);
                        if ($grant->staleEntitlements) {
                            return self::json(['sites' => []]);
                        }

                        $sites = $access->execute($grant, static function (ConnectionInterface $db) use ($grant, $limit): array {
                            $rows = $db->select(
                                'SELECT id, hostname, state, active_release_id AS "activeReleaseId", version, updated_at AS "updatedAt"'
                                .' FROM sites.sites WHERE company_id = ?::uuid ORDER BY updated_at DESC, id DESC LIMIT ?',
                                [$grant->companyId, $limit],
                            );

                            return array_map(static fn ($row): array => (array) $row, $rows);
                        });

                        return self::json(['sites' => $sites]);
                    });
                })->middleware('throttle:api-read')->name('sites.list');

                Route::post('/', static function (Request $r, AccessPipeline $access): Response {
                    return self::respond(static function () use ($r, $access): Response {
                        self::validateIdempotencyKey($r);
                        $payload = self::payload($r);
                        $rawHostname = $payload['hostname'] ?? null;
                        if (!is_string($rawHostname)) {
                            throw new DomainProblem(ProblemCategory::Validation, 'sites.hostname_invalid', 'Hostname is required.');
                        }
                        $hostname = strtolower(trim($rawHostname));
                        if (preg_match(self::HOSTNAME_PATTERN, $hostname) !== 1) {
                            throw new DomainProblem(ProblemCategory::Validation, 'sites.hostname_invalid', 'Invalid hostname.');
                        }

                        $grant = $access->prepare('sites.site.manage', ['hostname'], input: ['hostname' => $hostname]);
                        self::assertCompanyGrant($grant);
                        if ($grant->staleEntitlements) {
                            throw new DomainProblem(ProblemCategory::Authorization, 'sites.authorization_denied', 'Access denied.');
                        }

                        $site = $access->execute($grant, static function (ConnectionInterface $db) use ($grant, $hostname): array {
                            $id = (string) Str::uuid7();
                            $db->insert(
                                'INSERT INTO sites.sites (company_id, id, hostname, owner_id) VALUES (?::uuid, ?::uuid, ?, ?::uuid)',
                                [$grant->companyId, $id, $hostname, $grant->actorId],
                            );

                            return [
                                'id' => $id,
                                'hostname' => $hostname,
                                'state' => 'draft',
                                'activeReleaseId' => null,
                                'version' => 1,
                            ];
                        });

                        return self::json($site, 201);
                    });
                })->middleware('throttle:api-write')->name('sites.create');

                Route::get('/{site}/pages', static function (string $site, Request $r, AccessPipeline $access): Response {
                    return self::respond(static function () use ($site, $r, $access): Response {
                        $limit = self::parseLimit($r->query('limit'));
                        $grant = $access->prepare('sites.site.read', ['id', 'siteId', 'editorId', 'draftNo', 'version', 'updatedAt'], collection: true);
                        self::assertCompanyGrant($grant);
                        if ($grant->staleEntitlements) {
                            return self::json(['pages' => []]);
                        }

                        $pages = $access->execute($grant, static function (ConnectionInterface $db) use ($grant, $site, $limit): array {
                            $rows = $db->select(
                                'SELECT id, site_id AS "siteId", editor_id AS "editorId", draft_no AS "draftNo", version, updated_at AS "updatedAt"'
                                .' FROM sites.pages WHERE company_id = ?::uuid AND site_id = ?::uuid AND archived_at IS NULL'
                                .' ORDER BY updated_at DESC, id DESC LIMIT ?',
                                [$grant->companyId, $site, $limit],
                            );

                            return array_map(static fn ($row): array => (array) $row, $rows);
                        });

                        return self::json(['pages' => $pages]);
                    });
                })->whereUuid('site')->middleware('throttle:api-read')->name('pages.list');

                Route::post('/{site}/pages', static function (string $site, Request $r, AccessPipeline $access, SavePageRevisionRepository $revisions): Response {
                    return self::respond(static function () use ($site, $r, $access, $revisions): Response {
                        self::validateIdempotencyKey($r);
                        $operationId = self::resolveOperationId($r);
                        $payload = self::payload($r);
                        $title = $payload['title'] ?? null;
                        $schemaVersion = $payload['schemaVersion'] ?? 1;
                        $blocks = $payload['blocks'] ?? [];
                        if (!is_string($title) || !is_int($schemaVersion) || !is_array($blocks)) {
                            throw new DomainProblem(ProblemCategory::Validation, 'sites.validation_failed', 'Invalid page payload.');
                        }

                        $inputData = ['title' => $title, 'schemaVersion' => $schemaVersion, 'blocks' => $blocks];
                        $grant = $access->prepare('sites.site.manage', ['title', 'schemaVersion', 'blocks'], input: $inputData);
                        self::assertCompanyGrant($grant);
                        if ($grant->staleEntitlements) {
                            throw new DomainProblem(ProblemCategory::Authorization, 'sites.authorization_denied', 'Access denied.');
                        }

                        $revision = $access->execute(
                            $grant,
                            static fn (ConnectionInterface $db): array => $revisions->createPage(
                                $grant->companyId,
                                $grant->actorId,
                                $site,
                                $schemaVersion,
                                $title,
                                $blocks,
                                $operationId,
                                $db,
                            ),
                        );

                        return self::json(['revision' => $revision], 201);
                    });
                })->whereUuid('site')->middleware('throttle:api-write')->name('pages.create');

                Route::post('/{site}/pages/{page}/revisions', static function (string $site, string $page, Request $r, AccessPipeline $access, SavePageRevisionRepository $revisions): Response {
                    return self::respond(static function () use ($site, $page, $r, $access, $revisions): Response {
                        self::validateIdempotencyKey($r);
                        $operationId = self::resolveOperationId($r);
                        $payload = self::payload($r);
                        $expectedVersion = $payload['expectedVersion'] ?? null;
                        $schemaVersion = $payload['schemaVersion'] ?? 1;
                        $copyFrom = $payload['copyFromRevision'] ?? null;
                        $restoreFrom = $payload['restoreFromRevision'] ?? null;
                        $hasSourceRevision = $copyFrom !== null || $restoreFrom !== null;
                        $title = $payload['title'] ?? ($hasSourceRevision ? '' : null);
                        $blocks = $payload['blocks'] ?? [];

                        if (!is_int($expectedVersion) || !is_int($schemaVersion) || !is_string($title) || !is_array($blocks)
                            || ($copyFrom !== null && (!is_string($copyFrom) || preg_match(self::UUID_PATTERN, $copyFrom) !== 1))
                            || ($restoreFrom !== null && (!is_string($restoreFrom) || preg_match(self::UUID_PATTERN, $restoreFrom) !== 1))
                            || ($copyFrom !== null && $restoreFrom !== null)) {
                            throw new DomainProblem(ProblemCategory::Validation, 'sites.validation_failed', 'Invalid page revision payload.');
                        }

                        $inputData = [
                            'expectedVersion' => $expectedVersion,
                            'schemaVersion' => $schemaVersion,
                            'title' => $title,
                            'blocks' => $blocks,
                        ];
                        $grant = $access->prepare('sites.site.manage', ['expectedVersion', 'schemaVersion', 'title', 'blocks'], input: $inputData);
                        self::assertCompanyGrant($grant);
                        if ($grant->staleEntitlements) {
                            throw new DomainProblem(ProblemCategory::Authorization, 'sites.authorization_denied', 'Access denied.');
                        }

                        $input = new SavePageRevisionInput($site, $page, $expectedVersion, $schemaVersion, $title, $blocks, $copyFrom, $restoreFrom);
                        $revision = $access->execute(
                            $grant,
                            static fn (ConnectionInterface $db): array => $revisions->save(
                                $grant->companyId,
                                $grant->actorId,
                                $input,
                                $operationId,
                                $db,
                            ),
                        );

                        return self::json(['revision' => $revision], 201);
                    });
                })->whereUuid(['site', 'page'])->middleware('throttle:api-write')->name('pages.save_revision');

                Route::get('/{site}/pages/{page}/preview', static function (string $site, string $page, Request $r, AccessPipeline $access): Response {
                    return self::respond(static function () use ($site, $page, $r, $access): Response {
                        $width = $r->query('width', 'wide');
                        if (!is_string($width) || !in_array($width, ['wide', 'narrow'], true)) {
                            throw new DomainProblem(ProblemCategory::Validation, 'sites.preview_width_invalid', 'Invalid preview width.');
                        }

                        $grant = $access->prepare('sites.site.preview', ['id', 'title', 'blocks', 'schemaVersion', 'revisionNo']);
                        self::assertCompanyGrant($grant);
                        if ($grant->staleEntitlements) {
                            throw new DomainProblem(ProblemCategory::Authorization, 'sites.authorization_denied', 'Access denied.');
                        }

                        $revision = $access->execute($grant, static function (ConnectionInterface $db) use ($grant, $site, $page): array {
                            $row = $db->selectOne(
                                'SELECT v.id, v.title, v.blocks, v.schema_version AS "schemaVersion", v.revision_no AS "revisionNo"'
                                .' FROM sites.page_versions v'
                                .' JOIN sites.pages p ON p.company_id = v.company_id AND p.site_id = v.site_id AND p.id = v.page_id'
                                .' WHERE v.company_id = ?::uuid AND v.site_id = ?::uuid AND v.page_id = ?::uuid AND v.revision_no = p.draft_no',
                                [$grant->companyId, $site, $page],
                            );
                            if ($row === null) {
                                throw new DomainProblem(ProblemCategory::NotFound, 'sites.revision_not_found', 'Page revision not found.');
                            }

                            $data = (array) $row;
                            if (isset($data['blocks']) && is_string($data['blocks'])) {
                                $data['blocks'] = json_decode($data['blocks'], true, 16, JSON_THROW_ON_ERROR);
                            }

                            return $data;
                        });

                        return self::json(['revision' => $revision, 'width' => $width, 'cache' => 'no-store']);
                    });
                })->whereUuid(['site', 'page'])->middleware('throttle:api-read')->name('pages.preview');

                Route::put('/{site}/domains/{hostname}', static function (string $site, string $hostname, Request $r, AccessPipeline $access): Response {
                    return self::respond(static function () use ($site, $hostname, $r, $access): Response {
                        self::validateIdempotencyKey($r);
                        $payload = self::payload($r);
                        $proofRef = $payload['proofRef'] ?? null;
                        $expectedVersion = $payload['expectedVersion'] ?? null;
                        if (!is_string($proofRef) || ($expectedVersion !== null && !is_int($expectedVersion))) {
                            throw new DomainProblem(ProblemCategory::Validation, 'sites.validation_failed', 'Invalid domain binding payload.');
                        }

                        $grant = $access->prepare('sites.site.publish', ['hostname', 'proofRef'], input: ['hostname' => $hostname, 'proofRef' => $proofRef]);
                        self::assertCompanyGrant($grant);
                        if ($grant->staleEntitlements) {
                            throw new DomainProblem(ProblemCategory::Authorization, 'sites.authorization_denied', 'Access denied.');
                        }

                        $trustedDomains = config('sites.trusted_domains', []);
                        $binding = $access->execute(
                            $grant,
                            static fn (ConnectionInterface $db): array => (new BindSiteDomainAction(new PublishSiteRepository($db)))
                                ->execute($grant->companyId, $site, $hostname, $proofRef, $expectedVersion, is_array($trustedDomains) ? $trustedDomains : [], $db),
                        );

                        return self::json(['domainBinding' => $binding]);
                    });
                })->whereUuid('site')->middleware('throttle:api-write')->name('domains.bind');

                Route::post('/{site}/releases/preview', static function (string $site, Request $r, AccessPipeline $access): Response {
                    return self::respond(static function () use ($site, $r, $access): Response {
                        $payload = self::payload($r);
                        $baseVersion = $payload['baseVersion'] ?? null;
                        $pageRevisions = $payload['pageRevisions'] ?? null;
                        $storeBinding = $payload['storeBinding'] ?? null;
                        if (!is_int($baseVersion) || !is_array($pageRevisions) || ($storeBinding !== null && !is_array($storeBinding))) {
                            throw new DomainProblem(ProblemCategory::Validation, 'sites.validation_failed', 'Invalid release preview payload.');
                        }

                        $grant = $access->prepare('sites.site.publish', ['baseVersion', 'pageRevisions'], input: ['baseVersion' => $baseVersion]);
                        self::assertCompanyGrant($grant);
                        if ($grant->staleEntitlements) {
                            throw new DomainProblem(ProblemCategory::Authorization, 'sites.authorization_denied', 'Access denied.');
                        }

                        $input = PublishSiteInput::fromRaw($site, $baseVersion, $pageRevisions, false, $storeBinding);
                        $diff = $access->execute(
                            $grant,
                            static fn (ConnectionInterface $db): array => (new PreviewSiteReleaseAction(new PublishSiteRepository($db)))
                                ->execute($grant->companyId, $input, $db),
                        );

                        return self::json(['releaseDiff' => $diff]);
                    });
                })->whereUuid('site')->middleware('throttle:api-read')->name('releases.preview');

                Route::post('/{site}/releases', static function (string $site, Request $r, AccessPipeline $access): Response {
                    return self::respond(static function () use ($site, $r, $access): Response {
                        self::validateIdempotencyKey($r);
                        $operationId = self::resolveOperationId($r);
                        $payload = self::payload($r);
                        $expectedVersion = $payload['expectedVersion'] ?? null;
                        $pageRevisions = $payload['pageRevisions'] ?? null;
                        $confirmed = $payload['confirmed'] ?? false;
                        $storeBinding = $payload['storeBinding'] ?? null;
                        if (!is_int($expectedVersion) || !is_array($pageRevisions) || !is_bool($confirmed) || ($storeBinding !== null && !is_array($storeBinding))) {
                            throw new DomainProblem(ProblemCategory::Validation, 'sites.validation_failed', 'Invalid publish payload.');
                        }

                        $grant = $access->prepare('sites.site.publish', ['expectedVersion', 'pageRevisions', 'confirmed'], input: ['expectedVersion' => $expectedVersion]);
                        self::assertCompanyGrant($grant);
                        if ($grant->staleEntitlements) {
                            throw new DomainProblem(ProblemCategory::Authorization, 'sites.authorization_denied', 'Access denied.');
                        }

                        $input = PublishSiteInput::fromRaw($site, $expectedVersion, $pageRevisions, $confirmed, $storeBinding);
                        $operation = $access->execute(
                            $grant,
                            static fn (ConnectionInterface $db): array => (new PublishSiteAction(new PublishSiteRepository($db)))
                                ->execute($grant->companyId, $grant->actorId, $input, $operationId, $db),
                        );

                        return self::json(['operation' => $operation], 202);
                    });
                })->whereUuid('site')->middleware('throttle:api-write')->name('releases.publish');

                Route::get('/{site}/release-operations/{operation}', static function (string $site, string $operation, AccessPipeline $access): Response {
                    return self::respond(static function () use ($site, $operation, $access): Response {
                        $grant = $access->prepare('sites.site.publish', ['operationId', 'status', 'resultRef']);
                        self::assertCompanyGrant($grant);
                        if ($grant->staleEntitlements) {
                            throw new DomainProblem(ProblemCategory::Authorization, 'sites.authorization_denied', 'Access denied.');
                        }

                        $status = $access->execute(
                            $grant,
                            static fn (ConnectionInterface $db): array => (new ReadSiteReleaseOperationQuery(new PublishSiteRepository($db)))
                                ->execute($grant->companyId, $site, $operation, $db),
                        );

                        return self::json(['operation' => $status]);
                    });
                })->whereUuid(['site', 'operation'])->middleware('throttle:api-read')->name('releases.status');

                Route::post('/{site}/pages/{page}/form-revisions', static function (string $site, string $page, Request $r, AccessPipeline $access): Response {
                    return self::respond(static function () use ($site, $page, $r, $access): Response {
                        self::validateIdempotencyKey($r);
                        $payload = self::payload($r);
                        $grant = $access->prepare('sites.site.manage', ['expectedVersion', 'blockKey', 'fields', 'fieldMap', 'consentPolicy', 'duplicatePolicy'], input: $payload);
                        self::assertCompanyGrant($grant);
                        if ($grant->staleEntitlements) {
                            throw new DomainProblem(ProblemCategory::Authorization, 'sites.authorization_denied', 'Access denied.');
                        }

                        $formRevision = $access->execute(
                            $grant,
                            static fn (ConnectionInterface $db): array => (new SaveSiteFormRevisionAction($db))
                                ->execute($grant->companyId, $grant->actorId, $site, $page, $payload, $db),
                        );

                        return self::json(['formRevision' => $formRevision], 201);
                    });
                })->whereUuid(['site', 'page'])->middleware('throttle:api-write')->name('forms.save_revision');

                Route::post('/{site}/releases/{release}/activate', static function (string $site, string $release, Request $r, AccessPipeline $access): Response {
                    return self::respond(static function () use ($site, $release, $r, $access): Response {
                        self::validateIdempotencyKey($r);
                        $payload = self::payload($r);
                        $expectedVersion = $payload['expectedVersion'] ?? null;
                        $reason = $payload['reason'] ?? null;
                        if (!is_int($expectedVersion) || !is_string($reason)) {
                            throw new DomainProblem(ProblemCategory::Validation, 'sites.validation_failed', 'Invalid activate release payload.');
                        }

                        $grant = $access->prepare('sites.site.publish', ['expectedVersion', 'reason'], input: ['expectedVersion' => $expectedVersion]);
                        self::assertCompanyGrant($grant);
                        if ($grant->staleEntitlements) {
                            throw new DomainProblem(ProblemCategory::Authorization, 'sites.authorization_denied', 'Access denied.');
                        }

                        $activated = $access->execute(
                            $grant,
                            static fn (ConnectionInterface $db): array => (new ActivateSiteReleaseAction(new PublishSiteRepository($db)))
                                ->execute($grant->companyId, $site, $release, $expectedVersion, $reason, null, null, $db),
                        );

                        return self::json(['release' => $activated]);
                    });
                })->whereUuid(['site', 'release'])->middleware('throttle:api-write')->name('releases.activate');
            });

        Route::get('api/v1/public/site', static function (Request $r, ConnectionInterface $db): Response {
            return self::respond(static function () use ($r, $db): Response {
                $trustedDomains = config('sites.trusted_domains', []);
                $verifiedHost = VerifiedPublicSiteHost::resolveFromRequest($r, is_array($trustedDomains) ? $trustedDomains : []);
                $path = is_string($r->query('path')) ? $r->query('path') : '/';
                $model = (new ResolvePublicSiteQuery(new PublishSiteRepository($db)))
                    ->execute($verifiedHost, $path, [], $db);

                return new JsonResponse(['page' => $model], 200, [
                    'Cache-Control' => 'public, max-age=300',
                    'X-Sites-Release-Id' => $model['releaseId'],
                    'X-Sites-Cache-Key' => $model['cacheKey'],
                ]);
            });
        })->middleware('throttle:api-read')->name('sites.public.resolve');

        Route::post('api/v1/public/forms/{slug}/submissions', static function (string $slug, Request $r, ConnectionInterface $db): Response {
            return self::respond(static function () use ($slug, $r, $db): Response {
                $trustedDomains = config('sites.trusted_domains', []);
                $verifiedHost = VerifiedPublicSiteHost::resolveFromRequest($r, is_array($trustedDomains) ? $trustedDomains : []);
                $payload = self::payload($r);
                $sessionToken = $r->header('x-site-session') ?? $r->cookie('site_session') ?? '';
                if (!is_string($sessionToken) || trim($sessionToken) === '') {
                    throw new DomainProblem(ProblemCategory::Authorization, 'sites.session_required', 'Signed visitor session is required.');
                }

                $input = new AcceptFormSubmissionInput(
                    slug: $slug,
                    releaseId: is_string($payload['release'] ?? null) ? $payload['release'] : '',
                    formVersionId: is_string($payload['formVersion'] ?? null) ? $payload['formVersion'] : '',
                    fields: is_array($payload['fields'] ?? null) ? $payload['fields'] : [],
                    consent: is_array($payload['consent'] ?? null) ? $payload['consent'] : [],
                    clientSubmissionId: is_string($payload['clientSubmissionId'] ?? null) ? $payload['clientSubmissionId'] : '',
                    sessionToken: $sessionToken,
                    pagePath: is_string($payload['path'] ?? null) ? $payload['path'] : '/',
                );

                $result = (new AcceptFormSubmissionAction(new AcceptFormSubmissionRepository($db)))
                    ->execute($verifiedHost, $input, $db);

                return self::json([
                    'receipt' => $result['receipt'],
                    'status' => $result['status'],
                    'statusUrl' => $result['statusUrl'],
                ], 202);
            });
        })->middleware('throttle:api-write')->name('sites.forms.submit');

        Route::get('api/v1/public/forms/{slug}/receipts/{receipt}', static function (string $slug, string $receipt, Request $r, ConnectionInterface $db): Response {
            return self::respond(static function () use ($receipt, $r, $db): Response {
                $trustedDomains = config('sites.trusted_domains', []);
                $verifiedHost = VerifiedPublicSiteHost::resolveFromRequest($r, is_array($trustedDomains) ? $trustedDomains : []);
                $sessionToken = $r->header('x-site-session') ?? $r->cookie('site_session') ?? '';
                if (!is_string($sessionToken) || trim($sessionToken) === '') {
                    throw new DomainProblem(ProblemCategory::NotFound, 'sites.receipt_not_found', 'Form receipt not found.');
                }

                $status = (new ReadPublicFormReceiptQuery(new AcceptFormSubmissionRepository($db)))
                    ->execute($verifiedHost, $receipt, $sessionToken, $db);

                return self::json($status);
            });
        })->middleware('throttle:api-read')->name('sites.forms.receipt');
    }

    /** @param Closure(): Response $callback */
    private static function respond(Closure $callback): Response
    {
        try {
            $response = $callback();
            $response->headers->set('Cache-Control', 'no-store');
            $response->headers->set('Referrer-Policy', 'no-referrer');

            return $response;
        } catch (DomainProblem $error) {
            return self::problem($error->httpStatus(), $error->errorCode, $error->getMessage());
        } catch (WireError $error) {
            return self::problem($error->status, $error->errorCode, $error->getMessage());
        } catch (InvalidArgumentException $error) {
            return self::problem(422, 'sites.validation_failed', $error->getMessage());
        } catch (QueryException $query) {
            [$status, $code, $detail] = match ($query->errorInfo[0] ?? null) {
                '23503', '23505', '23P01' => [409, 'sites.record_conflict', 'A site record conflicts with this operation.'],
                '23514', '22001', '22007', '22P02' => [422, 'sites.validation_failed', 'Invalid site input.'],
                '42501' => [403, 'sites.authorization_denied', 'The site operation is unavailable.'],
                '55P03', '40001', '40P01' => [409, 'sites.command_in_progress', 'Retry the site operation.'],
                default => [503, 'sites.unavailable', 'Site storage is temporarily unavailable.'],
            };

            return self::problem($status, $code, $detail);
        }
    }

    private static function assertCompanyGrant(PreparedAuthorization $grant): void
    {
        if (!in_array($grant->dataScope, ['company', 'holding_subtree', 'holding_all'], true)
            || !in_array($grant->companyId, $grant->companyScopeIds, true)) {
            throw new DomainProblem(ProblemCategory::Authorization, 'sites.authorization_denied', 'Access denied.');
        }
    }

    /** @return array<string, mixed> */
    private static function payload(Request $request): array
    {
        $data = $request->isJson() ? $request->json()->all() : $request->request->all();
        if (!is_array($data)) {
            throw new DomainProblem(ProblemCategory::Validation, 'sites.validation_failed', 'Request body must be an object.');
        }

        return $data;
    }

    private static function parseLimit(mixed $raw): int
    {
        if ($raw === null || $raw === '') {
            return 50;
        }
        if (is_int($raw)) {
            $limit = $raw;
        } elseif (is_string($raw) && preg_match('/\A[1-9]\d{0,2}\z/', $raw) === 1) {
            $limit = (int) $raw;
        } else {
            throw new DomainProblem(ProblemCategory::Validation, 'sites.validation_failed', 'limit must be an integer between 1 and 100.');
        }

        return max(1, min(100, $limit));
    }

    private static function validateIdempotencyKey(Request $request): void
    {
        $key = $request->header('idempotency-key');
        if ($key === null || $key === '') {
            throw new DomainProblem(ProblemCategory::Validation, 'sites.idempotency_key_required', 'Idempotency-Key header is required.');
        }
        if (!is_string($key) || !OperationContext::isValidIdempotencyKey($key)) {
            throw new DomainProblem(ProblemCategory::Validation, 'sites.idempotency_key_invalid', 'Invalid Idempotency-Key header.');
        }
    }

    private static function resolveOperationId(Request $request): string
    {
        $header = $request->header('x-operation-id');
        if (is_string($header) && preg_match(self::UUID_PATTERN, $header) === 1) {
            return strtolower($header);
        }

        return (string) Str::uuid7();
    }

    /** @param array<string, mixed> $data */
    private static function json(array $data, int $status = 200): JsonResponse
    {
        return new JsonResponse($data, $status, [
            'Cache-Control' => 'no-store',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    private static function problem(int $status, string $code, string $detail): JsonResponse
    {
        return new JsonResponse([
            'type' => 'urn:flexcrm:error:'.str_replace('.', ':', $code),
            'title' => Response::$statusTexts[$status] ?? 'Site operation failed',
            'status' => $status,
            'detail' => $detail,
            'error_code' => $code,
        ], $status, [
            'Content-Type' => 'application/problem+json',
            'Cache-Control' => 'no-store',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }
}
