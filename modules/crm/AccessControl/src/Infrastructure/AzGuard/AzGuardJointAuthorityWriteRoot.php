<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Infrastructure\AzGuard;

use AzGuard\AzGuard;
use AzGuard\Authorization\Internal\Authorizer;
use Closure;
use FlexChassis\Kernel\Events\EventEnvelope;
use FlexChassis\Outbox\Writer\OutboxWriter;
use FlexChassis\Runtime\Tenancy\TenantRefBridge;
use FlexCrm\Modules\AccessControl\Application\Ports\EpochFenceRevalidatorPort;
use FlexCrm\Modules\AccessControl\Application\SixStageAccessPipeline;
use FlexCrm\Modules\AccessControl\Contracts\AuthorityWriteRootPort;
use FlexCrm\Modules\AccessControl\Contracts\PreparedAuthorization;
use InvalidArgumentException;

final readonly class AzGuardJointAuthorityWriteRoot implements AuthorityWriteRootPort
{
    public function __construct(
        private TenantDynamicConnectionResolver $connections,
        private FlexCrmAccessContext $context,
        private AzGuard $azguard,
        private Authorizer $authorizer,
        private EpochFenceRevalidatorPort $fence,
        private OutboxWriter $outbox = new OutboxWriter(rejectFloats: true),
    ) {}

    public function run(PreparedAuthorization $authorization, Closure $mutation, array $affected, object $event): mixed
    {
        $db = $this->connections->connection();
        SixStageAccessPipeline::assertOutsideTransaction($db);
        if (!$event instanceof EventEnvelope || !$authorization->mutation || $affected === []
            || $event->accountId !== $authorization->accountId || $event->actorId !== $authorization->actorId
            || $event->activeRoleId !== $authorization->activeRoleId || $event->scopeId !== $authorization->companyId) {
            throw new InvalidArgumentException('Authority mutations require an outbox event and affected principals in the admitted scope.');
        }
        $principals = [];
        foreach ($affected as $principal) {
            if (!in_array($principal['principal_type'], ['user', 'api_key', 'agent'], true)
                || !TenantRefBridge::isUuidV7($principal['principal_id'])
                || $principal['company_id'] !== $authorization->companyId) {
                throw new InvalidArgumentException('An affected principal is outside the authority write scope.');
            }
            $principals[$principal['principal_type'].':'.$principal['principal_id']] = $principal;
        }
        ksort($principals, SORT_STRING);

        return $this->context->within(function () use ($db, $authorization, $mutation, $principals, $event): mixed {
            $this->context->admitPreparedMutation($authorization);
            // The pinned AzGuard release exposes the joint root on its internal Authorizer.
            $panel = $this->azguard->panel('crm')->definition();

            return $this->authorizer->withinAuthorityTransaction($panel, function () use ($db, $authorization, $mutation, $principals, $event): mixed {
                $this->fence->revalidate($authorization, $db);
                $result = $mutation($db);
                foreach ($principals as $principal) {
                    $db->statement(<<<'SQL'
                        INSERT INTO access.acc_epoch_fence AS f (principal_type, principal_id, company_id)
                        VALUES (?, ?, ?)
                        ON CONFLICT (principal_type, principal_id, company_id) DO UPDATE
                        SET access_epoch = f.access_epoch + 1, updated_at = pg_catalog.statement_timestamp()
                        SQL, [$principal['principal_type'], $principal['principal_id'], $principal['company_id']]);
                }
                $this->outbox->write($db, $event);

                return $result;
            });
        });
    }
}
