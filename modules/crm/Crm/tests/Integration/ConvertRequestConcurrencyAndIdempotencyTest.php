<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Crm\Tests\Integration;

use FlexChassis\Kernel\Entitlements\LocalEntityCapPort;
use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\AccessControl\Contracts\AccessPipelinePort;
use FlexCrm\Modules\AccessControl\Contracts\PreparedAuthorization;
use FlexCrm\Modules\AccessControl\Contracts\ResolvedFieldPolicy;
use FlexCrm\Modules\AccessControl\Infrastructure\Quotas\LocalEntityCapGuard;
use FlexCrm\Modules\Crm\Application\Company\Services\CrmRecordAccess;
use FlexCrm\Modules\Crm\Application\Lead\Actions\ConvertLeadAction;
use FlexCrm\Modules\Crm\Application\Request\Services\ConvertRequestService;
use FlexCrm\Modules\Crm\Application\Request\Services\PrepareConversionCounterparties;
use FlexCrm\Modules\Crm\Application\Stage\Ports\SalesEventPublisher;
use FlexCrm\Modules\Crm\Contracts\CrmProblem;
use FlexCrm\Modules\Crm\Domain\Stage\SalesEntity;
use FlexCrm\Modules\Crm\Infrastructure\Persistence\Repositories\PgConversionRepository;
use FlexCrm\Modules\Crm\Infrastructure\Persistence\Repositories\PgCrmRecordRepository;
use FlexCrm\Modules\Crm\Infrastructure\Persistence\Repositories\PgIdempotencyRepository;
use FlexCrm\Modules\Crm\Infrastructure\Persistence\Repositories\PgLeadModeRepository;
use Throwable;

require_once __DIR__.'/CrmSalesPostgresTestCase.php';

final class ConvertRequestConcurrencyAndIdempotencyTest extends CrmSalesPostgresTestCase
{
    public function testParallelConvertHasOneWinnerAndReplaysCanonicalInput(): void
    {
        [$id] = $this->seedRequests(1);
        try {
            $codes = $this->runWorkers([$id, $id], static fn (int $i): string => 'same-key');
            sort($codes);
            self::assertTrue(in_array($codes, [[0, 0], [0, 9]], true));
            $service = $this->conversion();
            $expected = $service->convert($id, 'same-key', '{"version":1,"title":"Converted"}');
            self::assertSame($expected, $service->convert($id, 'same-key', '{"title":"Converted", "version":1}'));
            $admin = self::admin();
            self::assertSame(1, (int) self::sql($admin, 'SELECT count(*) FROM crm.crm_deals WHERE source_request_id = ?', [$id])->fetchColumn());
            try {
                $service->convert($id, 'same-key', '{"version":1,"title":"Changed"}');
                self::fail('A changed body may not reuse the idempotency key.');
            } catch (CrmProblem $error) {
                self::assertSame('idempotency_key_conflict', $error->errorCode);
            }
        } finally {
            $this->clearFixtures();
        }
    }

    public function testFiveParallelRequestsAt998Of1000AllowExactlyTwoDeals(): void
    {
        $ids = $this->seedRequests(5, counter: 998);
        try {
            $results = $this->runWorkers($ids, static fn (int $index): string => 'quota-'.$index);
            sort($results);
            self::assertSame([0, 0, 2, 2, 2], $results);
            $db = self::admin();
            self::assertSame(1000, (int) self::sql($db, "SELECT current_count FROM access.acc_quota_counters
                WHERE company_id = ? AND metric_key = 'crm.deals.active'", [$this->companyA])->fetchColumn());
            self::assertSame(2, (int) self::sql($db, "SELECT count(*) FROM crm.crm_requests
                WHERE company_id = ? AND status = 'converted'", [$this->companyA])->fetchColumn());
        } finally {
            $this->clearFixtures();
        }
    }

    public function testDisabledLeadModeConvertsRequestsDirectlyAndDrainsExistingLeads(): void
    {
        [$requestId] = $this->seedRequests(1);
        try {
            $pdo = self::runtime();
            [, $database, $records, $stages] = $this->sales($pdo);
            $mode = new PgLeadModeRepository($database);
            $leadId = $database->run(function () use ($pdo, $mode, $stages): string {
                $mode->setEnabled(true);
                [$pipeline] = $this->pipeline($pdo, SalesEntity::Lead);
                $lead = $stages->initialize(SalesEntity::Lead, $pipeline, ['title' => 'Legacy', 'owner_id' => $this->actor]);
                $mode->setEnabled(false);

                return $lead['id'];
            });
            self::assertFalse($database->run(fn (): bool => $mode->enabled()));
            self::assertSame(1, $database->run(fn (): int => $mode->countOpenLeads()));
            self::assertSame('Legacy', $database->run(fn (): array => $records->findVisible(SalesEntity::Lead, $leadId))['title']);
            $conversion = $this->conversion();
            self::assertSame('deal', $conversion->convert($requestId, 'direct', '{"version":1}')['entity_type']);
            self::assertSame('deal', (new ConvertLeadAction($conversion))->execute($leadId, 'drain', '{"version":1}')['entity_type']);
            self::assertSame(0, $database->run(fn (): int => $mode->countOpenLeads()));
        } finally {
            $this->clearFixtures();
        }
    }

    private function conversion(): ConvertRequestService
    {
        [$db, $database, $records, $stages] = $this->sales(self::runtime());
        $access = $this->createStub(AccessPipelinePort::class);
        $access->method('prepare')->willReturnCallback(fn (string $permission): PreparedAuthorization => new PreparedAuthorization(
            $db, $this->account, $this->companyA, $this->actor, 'human', $this->actor, $this->actor, 'owner',
            $this->actor, $this->actor, 1, 1, 1, 1, 1, 1, $permission, ResolvedFieldPolicy::fromRules([]),
        ));
        $access->method('execute')->willReturnCallback(static fn (PreparedAuthorization $auth, callable $work): mixed => $database->run($work));
        $tariffs = $this->createStub(TariffGatePort::class);
        $tariffs->method('limitFor')->willReturn('1000');
        $quotas = $this->createStub(LocalEntityCapPort::class);
        $quotas->method('prepare')->willReturnCallback(
            static fn (string $account, string $op, string $metric, int $epoch) => LocalEntityCapGuard::prepare($database, $tariffs, $account, $op, $metric, $epoch),
        );
        $cards = new PgCrmRecordRepository($database);

        return new ConvertRequestService(
            $database, $access, $quotas, new PgLeadModeRepository($database), $records,
            new PgConversionRepository($database), $stages, new PgIdempotencyRepository($database),
            $this->createStub(SalesEventPublisher::class),
            new PrepareConversionCounterparties($access, new CrmRecordAccess($access, $database, $cards), $cards, $quotas),
        );
    }

    /** @return list<string> */
    private function seedRequests(int $count, int $counter = 0): array
    {
        $pdo = self::runtime();
        [, $database, , $stages] = $this->sales($pdo);
        $ids = $database->run(function () use ($pdo, $count, $stages): array {
            [$pipeline] = $this->pipeline($pdo, SalesEntity::Request);
            $this->pipeline($pdo, SalesEntity::Deal);
            $ids = [];
            for ($i = 0; $i < $count; $i++) {
                $ids[] = $stages->initialize(SalesEntity::Request, $pipeline, [
                    'subject' => 'Incoming '.$i, 'intake_channel' => 'api', 'owner_id' => $this->actor,
                ])['id'];
            }

            return $ids;
        });
        self::sql(self::admin(), "INSERT INTO access.acc_quota_counters (company_id, metric_key, current_count)
            VALUES (?, 'crm.deals.active', ?)", [$this->companyA, $counter]);

        return $ids;
    }

    /** @param list<string> $ids @param callable(int): string $key @return list<int> */
    private function runWorkers(array $ids, callable $key): array
    {
        self::assertTrue(function_exists('pcntl_fork'));
        $workers = [];
        try {
            foreach ($ids as $index => $id) {
                $gate = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
                self::assertIsArray($gate);
                $pid = pcntl_fork();
                self::assertGreaterThanOrEqual(0, $pid);
                if ($pid === 0) {
                    fclose($gate[0]);
                    if (fread($gate[1], 1) !== '1') {
                        exit(99);
                    }
                    fclose($gate[1]);
                    try {
                        $this->conversion()->convert($id, $key($index), '{"version":1,"title":"Converted"}');
                        exit(0);
                    } catch (CrmProblem|WireError $error) {
                        exit(match ($error->errorCode) {'quota_exceeded' => 2, 'command_in_progress' => 9, default => 98});
                    } catch (Throwable) {
                        exit(97);
                    }
                }
                fclose($gate[1]);
                $workers[] = [$pid, $gate[0]];
            }
        } finally {
            foreach ($workers as [, $gate]) {
                fwrite($gate, '1');
                fclose($gate);
            }
        }
        $codes = [];
        foreach ($workers as [$pid]) {
            pcntl_waitpid($pid, $status);
            $codes[] = pcntl_wifexited($status) ? pcntl_wexitstatus($status) : 99;
        }

        return $codes;
    }

    private function clearFixtures(): void
    {
        $pdo = self::admin();
        $pdo->beginTransaction();
        try {
            self::sql($pdo, 'UPDATE crm.crm_deals SET source_request_id = NULL, source_lead_id = NULL WHERE company_id = ?', [$this->companyA]);
            foreach (['crm_stage_history', 'crm_idempotency_keys', 'crm_requests', 'crm_leads', 'crm_deals', 'crm_stages', 'crm_pipelines', 'crm_settings'] as $table) {
                self::sql($pdo, "DELETE FROM crm.$table WHERE company_id = ?", [$this->companyA]);
            }
            self::sql($pdo, 'DELETE FROM access.acc_quota_counters WHERE company_id = ?', [$this->companyA]);
            $pdo->commit();
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }
}
