<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Infrastructure\Tariffler;

use Illuminate\Contracts\Config\Repository;
use Tariffler\Quotas\Contracts\FeedAccessDenied;
use Tariffler\Quotas\Contracts\FeedScopeAuthorizer;
use Tariffler\Quotas\Data\FeedScope;

/**
 * Host-provided fail-closed authorization gate for BillableFeedV2.
 */
final readonly class FlexCrmFeedScopeAuthorizer implements FeedScopeAuthorizer
{
    public function __construct(private Repository $config) {}

    public function authorize(FeedScope $scope): void
    {
        $spaceId = $this->config->get('tariffler.space_id');
        if (!is_string($spaceId) || $spaceId === '' || !hash_equals($spaceId, $scope->spaceId)) {
            throw new FeedAccessDenied('space_out_of_scope');
        }

        $configuredEnvironment = $this->config->get(
            'saas_billing.environment',
            $this->config->get('billium.environment'),
        );
        if (is_string($configuredEnvironment) && $configuredEnvironment !== '') {
            if (!hash_equals($configuredEnvironment, $scope->environment)) {
                throw new FeedAccessDenied('environment_out_of_scope');
            }
        } elseif (!in_array($scope->environment, ['test', 'live'], true)) {
            throw new FeedAccessDenied('environment_out_of_scope');
        }

        $allowedInstallations = $this->config->get('tariffler.billable_feed_allowed_installations', []);
        if (!is_array($allowedInstallations) || $allowedInstallations === []) {
            throw new FeedAccessDenied('foreign_installation');
        }

        $matched = false;
        foreach ($allowedInstallations as $entry) {
            if (is_string($entry) && $entry !== '' && hash_equals($entry, $scope->recipientRef)) {
                $matched = true;
            }
        }
        if (!$matched) {
            throw new FeedAccessDenied('foreign_installation');
        }
    }
}
