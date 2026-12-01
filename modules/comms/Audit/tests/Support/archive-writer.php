<?php

declare(strict_types=1);

use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\Audit\Application\Actions\AppendAuditRecordAction;
use FlexCrm\Modules\Audit\Domain\AuditCanonicalRow;
use FlexCrm\Modules\Audit\Domain\AuditRedactor;
use FlexCrm\Modules\Audit\Infrastructure\Repositories\PgAuditLog;
use FlexCrm\Modules\Audit\Infrastructure\Security\JcsAuditCanonicalizer;
use FlexCrm\Modules\Audit\Tests\Support\AuditFixture as Fixture;
use Illuminate\Database\Connectors\PostgresConnector;
use Illuminate\Database\PostgresConnection;
use Ramsey\Uuid\Uuid;

require __DIR__.'/integration-bootstrap.php';

['connection' => $config, 'binding' => $data] = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
$pdo = (new PostgresConnector())->connect($config);
$db = new PostgresConnection($pdo, $config['database'], '', $config);
if ($db->scalar('SELECT current_user') !== 'comms_social_runtime') {
    throw new RuntimeException('Unexpected archive qualification writer role.');
}
$db->statement("SET lock_timeout = '50ms'");
$scope = Fixture::scope(new TenantBindingExpectation(...$data));
$append = new AppendAuditRecordAction(new AuditRedactor(), new PgAuditLog(
    $db, new AuditCanonicalRow(new JcsAuditCanonicalizer(new JcsCanonicalizer())),
));
$started = hrtime(true);
for ($i = 0; $i < 800; $i++) {
    $delay = $started + $i * 5_000_000 - hrtime(true);
    if ($delay > 0) {
        usleep(intdiv($delay, 1000));
    }
    $append->handle($scope, Fixture::input(), (string) Uuid::uuid7(), ['type' => 'human'], null);
    if ($i === 0) {
        fwrite(STDOUT, "ready\n");
    }
}
fwrite(STDOUT, "800\n");
