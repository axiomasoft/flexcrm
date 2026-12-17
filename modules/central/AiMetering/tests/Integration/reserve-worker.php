<?php

declare(strict_types=1);

use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexCrm\Modules\AiMetering\Application\Actions\ReserveCreditsAction;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\AiMetering\Domain\MeteringRequest;
use FlexCrm\Modules\AiMetering\Domain\MeteringScope;
use FlexCrm\Modules\AiMetering\Infrastructure\Repositories\MeteringDatabase;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;

if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) {
    return;
}

$root = dirname(__DIR__, 5);
require $root.'/packages/testing/tests/integration-bootstrap.php';

try {
    $input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
    if (!preg_match('/\Aflexcrm_test_'.preg_quote((string) getenv('FLEXCRM_TEST_RUN_ID'), '/').'_p71_[0-9a-f]{8}\z/', $input['database'])) {
        throw new RuntimeException('Invalid metering test database.');
    }
    $app = require $root.'/apps/central/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    foreach (['central', 'control_plane'] as $name) {
        $app['config']->set('database.connections.'.$name, array_replace($app['config']->get('database.connections.'.$name), [
            'host' => getenv('TEST_PGHOST'), 'port' => getenv('TEST_PGPORT'), 'database' => $input['database'],
            'username' => 'cp_runtime', 'password' => getenv('FLEXCRM_DB_PASSWORD_CP_RUNTIME'), 'url' => null,
        ]));
        $app['db']->purge($name);
    }
    $app['db']->purge('control_plane::direct');
    $app['config']->set([
        'controllm.meter_id' => $input['meter'],
        'controllm.rate_card_keys' => ['p71-key' => $input['rate_card_key']],
        'controllm.model_limits' => ['provider:model' => ['max_context_tokens' => 20, 'hard_max_output_tokens' => 10]],
        'controllm.credits_per_usd' => '100',
    ]);
    $pid = $app->make(MeteringDatabase::class)->connection()->scalar('SELECT pg_catalog.pg_backend_pid()', [], false);
    $scope = new MeteringScope($input['account'], $input['company'], 'p71');
    $body = [
        'provider' => 'provider', 'model' => 'model', 'prompt_tokens' => 1, 'max_output_tokens' => 1,
        'max_credits_per_run' => '10000', 'attempt_key' => $input['attempt'],
    ];
    $deadline = WireDeadlineBudget::start(30_000);
    $request = new MeteringRequest($scope, hash('sha256', json_encode($body, JSON_THROW_ON_ERROR)), $deadline, $body, $input['attempt']);
    for ($i = 0; $i < 4; $i++) {
        try {
            $result = $app->make(ReserveCreditsAction::class)->execute($request);
            echo json_encode(['pid' => $pid, 'reservation_id' => $result->data['reservation_id']], JSON_THROW_ON_ERROR);
            exit(0);
        } catch (DomainProblem $error) {
            if (($error->errorCode !== 'ai_metering.command_in_progress' && $error->errorCode !== 'command_in_progress') || $i === 3) {
                throw $error;
            }
            usleep(50_000);
        }
    }
} catch (Throwable $failure) {
    echo json_encode(['failure' => $failure instanceof QueryException ? $failure->errorInfo[0] : $failure->getMessage()], JSON_THROW_ON_ERROR);
    exit(1);
}
