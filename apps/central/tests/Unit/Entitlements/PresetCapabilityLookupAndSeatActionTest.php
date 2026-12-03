<?php

declare(strict_types=1);

namespace FlexCrm\ControlPlane\Tests\Unit\Entitlements;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Entitlements\Application\Actions\AcquireSeatAction;
use FlexCrm\Modules\Entitlements\Application\Actions\ReleaseSeatAction;
use FlexCrm\Modules\Entitlements\Application\Ports\DeadlineClock;
use FlexCrm\Modules\Entitlements\Application\Ports\SeatQuotaRepository;
use FlexCrm\Modules\Entitlements\Application\Quotas\QuotaCommandResult;
use FlexCrm\Modules\Entitlements\Application\Quotas\QuotaWireCommand;
use FlexCrm\Modules\Entitlements\Domain\QuotaMetrics;
use FlexCrm\Modules\Entitlements\Infrastructure\Wire\PresetCapabilityLookup;
use PHPUnit\Framework\TestCase;

final class PresetCapabilityLookupAndSeatActionTest extends TestCase
{
    public function test_compiled_access_catalog_exposes_org_syscaps_for_owner_and_admin_and_denies_employee_or_unknown(): void
    {
        $lookup = new PresetCapabilityLookup();

        $ownerCaps = $lookup->forRoleSlug('system_account_owner');
        self::assertIsArray($ownerCaps);
        self::assertContains('org.seats.manage', $ownerCaps);
        self::assertContains('org.account.manage_ownership', $ownerCaps);
        self::assertContains('entitlements.apps.manage', $ownerCaps);
        self::assertContains('access.roles.manage', $ownerCaps);
        self::assertSame($ownerCaps, $lookup->forRoleSlug('system.account_owner'));

        $adminCaps = $lookup->forRoleSlug('system_company_admin');
        self::assertIsArray($adminCaps);
        self::assertContains('org.seats.manage', $adminCaps);
        self::assertContains('access.roles.manage', $adminCaps);
        self::assertNotContains('org.account.manage_ownership', $adminCaps);
        self::assertNotContains('entitlements.apps.manage', $adminCaps);
        self::assertSame($adminCaps, $lookup->forRoleSlug('system.company_admin'));

        $employeeCaps = $lookup->forRoleSlug('system_employee');
        self::assertIsArray($employeeCaps);
        self::assertNotContains('org.seats.manage', $employeeCaps);
        self::assertNotContains('org.account.manage_ownership', $employeeCaps);

        self::assertNull($lookup->forRoleSlug(null));
        self::assertNull($lookup->forRoleSlug(''));
        self::assertNull($lookup->forRoleSlug('unrecognized_role_slug'));
    }

    public function test_acquire_and_release_seat_actions_enforce_preset_capabilities(): void
    {
        $lookup = new PresetCapabilityLookup();
        $repo = $this->makeSeatRepository();
        $acquire = new AcquireSeatAction($repo);
        $release = new ReleaseSeatAction($repo);
        $deadline = new class implements DeadlineClock {
            public function statementTimeoutMs(): int
            {
                return 5000;
            }
        };

        $accountId = '01950000-0000-7000-8000-000000000010';
        $actorId = '01950000-0000-7000-8000-000000000020';
        $otherHolderId = '01950000-0000-7000-8000-000000000030';

        foreach (['system_account_owner', 'system_company_admin'] as $allowedSlug) {
            $caps = $lookup->forRoleSlug($allowedSlug);
            $acqResult = $acquire->execute(
                $this->makeCommand('cp.quotas.acquire_seat', $accountId, $actorId, $otherHolderId, $allowedSlug, $caps),
                $deadline,
            );
            self::assertSame($otherHolderId, $acqResult->data['seat_holder_id'] ?? null);

            $relResult = $release->execute(
                $this->makeCommand('cp.quotas.release_seat', $accountId, $actorId, $otherHolderId, $allowedSlug, $caps),
                $deadline,
            );
            self::assertSame($otherHolderId, $relResult->data['seat_holder_id'] ?? null);
        }

        foreach (['system_employee', 'unknown_role', null] as $deniedSlug) {
            $caps = $lookup->forRoleSlug($deniedSlug);

            foreach ([$acquire, $release] as $action) {
                $op = $action instanceof AcquireSeatAction ? 'cp.quotas.acquire_seat' : 'cp.quotas.release_seat';
                try {
                    $action->execute(
                        $this->makeCommand($op, $accountId, $actorId, $otherHolderId, $deniedSlug, $caps),
                        $deadline,
                    );
                    self::fail(sprintf('Expected 403 DomainProblem for role slug "%s" on %s.', (string) $deniedSlug, $op));
                } catch (DomainProblem $problem) {
                    self::assertSame('entitlements.unverifiable', $problem->errorCode);
                    self::assertSame('entitlement_unverifiable', $problem->legacyV1Code());
                    self::assertSame(403, $problem->httpStatus());
                }
            }
        }
    }

    public function test_lookup_supports_compiled_php_catalog_files(): void
    {
        $tmpPhp = sys_get_temp_dir().'/preset_lookup_test_'.bin2hex(random_bytes(4)).'.php';
        file_put_contents($tmpPhp, "<?php\nreturn ".var_export([
            'presets' => [
                'system.company_admin' => [
                    'preset_key' => 'system.company_admin',
                    'role_code' => 'system_company_admin',
                    'target_archetype' => 'system.company_admin',
                    'permission_keys' => ['org.seats.manage'],
                ],
            ],
        ], true).";\n");

        try {
            $lookup = new PresetCapabilityLookup($tmpPhp);
            self::assertSame(['org.seats.manage'], $lookup->forRoleSlug('system_company_admin'));
            self::assertNull($lookup->forRoleSlug('system_employee'));
        } finally {
            @unlink($tmpPhp);
        }
    }

    /**
     * @param list<string>|null $capabilities
     */
    private function makeCommand(
        string $operationName,
        string $accountId,
        string $actorId,
        string $holderId,
        ?string $roleSlug,
        ?array $capabilities,
    ): QuotaWireCommand {
        return new QuotaWireCommand(
            operationName: $operationName,
            operationId: '01950000-0000-7000-8000-000000000099',
            idempotencyKey: '01950000-0000-7000-8000-000000000088',
            inputHash: str_repeat('a', 64),
            accountId: $accountId,
            actorId: $actorId,
            activeRoleSlug: $roleSlug,
            issuerCell: 'crm',
            payload: [
                'account_id' => $accountId,
                'metric_key' => QuotaMetrics::SEAT_METRIC,
                'seat_holder_id' => $holderId,
            ],
            capabilities: $capabilities,
        );
    }

    private function makeSeatRepository(): SeatQuotaRepository
    {
        return new class implements SeatQuotaRepository {
            public function acquire(
                string $accountId,
                string $issuerCell,
                string $operationId,
                string $idempotencyKey,
                string $seatHolderId,
                DeadlineClock $deadline,
            ): QuotaCommandResult {
                return new QuotaCommandResult([
                    'allocation_ref' => '01950000-0000-7000-8000-000000000100',
                    'seat_holder_id' => $seatHolderId,
                ]);
            }

            public function release(
                string $accountId,
                string $issuerCell,
                string $operationId,
                string $idempotencyKey,
                string $seatHolderId,
                ?string $allocationRef,
                DeadlineClock $deadline,
            ): QuotaCommandResult {
                return new QuotaCommandResult([
                    'allocation_ref' => $allocationRef ?? '01950000-0000-7000-8000-000000000100',
                    'seat_holder_id' => $seatHolderId,
                ]);
            }
        };
    }
}
