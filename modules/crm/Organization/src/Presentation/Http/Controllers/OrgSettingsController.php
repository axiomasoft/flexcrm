<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Presentation\Http\Controllers;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Organization\Domain\Problems\OrganizationProblems;
use FlexCrm\Modules\Organization\Application\LocaleResolver;
use FlexCrm\Modules\Organization\Application\Ports\OrgTransaction;
use FlexCrm\Modules\Organization\Contracts\Data\OrgActorContext;
use FlexCrm\Modules\Organization\Contracts\SettingsCascade;
use FlexCrm\Modules\Organization\Application\Ports\OrgDirectoryRepository;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgCommand;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgHttpContext;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgRequest;
use FlexCrm\Modules\Organization\Presentation\Http\Support\EtagPreconditionGuard;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class OrgSettingsController
{
    public function __construct(
        private OrgHttpContext $context,
        private OrgTransaction $transactions,
        private OrgDirectoryRepository $directory,
        private SettingsCascade $settings,
        private EtagPreconditionGuard $etags,
        private OrgCommand $commands,
        private CacheFactory $caches,
    ) {}

    public function show(Request $request): JsonResponse
    {
        $actor = $this->context->actor($request, 'org.settings.view');
        $receipt = $this->transactions->run(fn (): array => $this->receipt($actor));

        return new JsonResponse($receipt['body'], 200, ['ETag' => $receipt['etag']]);
    }

    public function update(Request $request): Response
    {
        $actor = $this->context->actor($request, 'org.settings.edit');
        $data = OrgRequest::input($request, [
            'locale' => 'sometimes|required|string|max:24|regex:/\A[a-z]{2,3}(?:[-_][a-zA-Z]{2,8})?\z/',
            'cross_company_dm_enabled' => 'sometimes|required|boolean',
            'scope_level' => 'sometimes|required|in:user,company,account',
        ]);
        if (array_key_exists('cross_company_dm_enabled', $data) && !is_bool($data['cross_company_dm_enabled'])) {
            throw OrganizationProblems::fromCode('validation_failed', 422);
        }
        $scope = $data['scope_level'] ?? 'company';
        unset($data['scope_level']);
        if ($data === [] || ($scope === 'user' && isset($data['cross_company_dm_enabled']))) {
            throw OrganizationProblems::fromCode('validation_failed', 422);
        }
        if ($scope === 'account' && $actor->companyMode !== 'holding_all') {
            throw OrganizationProblems::fromCode('tenant_scope_mismatch', 403);
        }

        return $this->commands->local($request, $actor, function () use ($actor, $request, $data, $scope): array {
            if (!$this->transactions->acquireAdvisoryXactLock('org:settings:'.$actor->accountId)) {
                throw OrganizationProblems::fromCode('command_in_progress', 409, true);
            }
            $this->etags->assertMatch($request->header('If-Match'), $this->receipt($actor)['etag']);
            foreach ($data as $field => $value) {
                $key = $field === 'locale' ? 'locale' : 'org.cross_company_dm_enabled';
                $this->settings->setSetting($actor, $scope, $key, $value,
                    $scope === 'account' ? null : $actor->companyId, $scope === 'user' ? $actor->actorId : null);
            }
            if (isset($data['locale'])) {
                $this->transactions->afterCommit(function () use ($actor): void {
                    try {
                        $this->caches->store('tenant')->forget(LocaleResolver::cacheKey($actor->accountId, $actor->actorId));
                    } catch (\Throwable $error) {
                        report($error);
                    }
                });
            }

            return $this->receipt($actor);
        });
    }

    private function receipt(OrgActorContext $actor): array
    {
        $locale = $this->settings->resolve($actor->accountId, 'locale', $actor->companyId, $actor->actorId);
        $dm = $this->settings->resolve($actor->accountId, 'org.cross_company_dm_enabled', $actor->companyId);
        $body = [
            'locale' => !$locale?->isSensitive && is_string($locale?->value) ? $locale->value : null,
            'cross_company_dm_enabled' => !$dm?->isSensitive && $dm?->value === true,
        ];
        $version = $this->directory->settingsChangedAt($actor->companyId, $actor->actorId);
        $revision = $version === null ? 0 : (int) (new \DateTimeImmutable($version))->format('Uu');

        return ['status' => 200, 'body' => $body, 'etag' => $this->etags->tag($revision, $body)];
    }
}
