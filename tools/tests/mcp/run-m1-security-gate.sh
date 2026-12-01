#!/usr/bin/env bash
set -euo pipefail

root="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/../../.." && pwd)"
php_bin="${PHP_BIN:-php}"
catalog="$root/contracts/api/v1/mcp-catalog.generated.json"
suite="$root/modules/ai/McpHub/tests/E2E/M1SecurityGateSuiteTest.php"

catalog_command() {
    "$php_bin" /dev/stdin "$root/apps/ai" "$@" <<'PHP'
<?php

declare(strict_types=1);

use FlexCrm\Modules\McpHub\Console\ExportFrozenMcpCatalogCommand;
use Illuminate\Contracts\Console\Kernel;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\ConsoleOutput;

$cell = $argv[1];
require $cell.'/vendor/autoload.php';
$app = require $cell.'/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
$command = $app->make(ExportFrozenMcpCatalogCommand::class);
if ($argv[2] === 'mcp:catalog:lint') {
    $command->setName('mcp:catalog:lint');
}
$kernel->registerCommand($command);
$input = new ArgvInput(['artisan', ...array_slice($argv, 2)]);
$status = $kernel->handle($input, new ConsoleOutput());
$kernel->terminate($input, $status);
exit($status);
PHP
}

case "${1:-}" in
    --freeze)
        catalog_command mcp:catalog:export --freeze --out="$catalog"
        exit
        ;;
    --check)
        catalog_command mcp:catalog:export --check --out="$catalog"
        exit
        ;;
    --lint)
        catalog_command mcp:catalog:lint --catalog="$catalog" --json
        exit
        ;;
esac

if (( $# != 1 )); then
    echo 'Usage: run-m1-security-gate.sh {--freeze|--check|--lint|OUTPUT.json}' >&2
    exit 2
fi
out="$(realpath -m -- "$1")"
mkdir -p -- "$(dirname -- "$out")"
work="$(mktemp -d -- "$(dirname -- "$out")/.m1-gate.XXXXXXXX")"
trap 'rm -rf -- "$work"' EXIT

failed_checks=()
if ! catalog_command mcp:catalog:export --check --out="$catalog"; then
    failed_checks+=(catalog_drift)
fi
if ! catalog_command mcp:catalog:lint --catalog="$catalog" --json > "$work/catalog-lint.json"; then
    failed_checks+=(catalog_lint)
elif ! jq -e '
    .errors == 0 and .naming_violations == 0 and .boundary_violations == 0 and
    .float_violations == 0 and .blocklist_violations == 0 and
    .prompt_cache_stable == true and (.tools_count | type == "number" and . >= 70)
' "$work/catalog-lint.json" > /dev/null; then
    failed_checks+=(catalog_lint_receipt)
fi

export APP_ENV=testing
export TEST_SERVICE_PATH="$root/apps/ai"
if ! (cd "$root/apps/ai" && "$php_bin" "$root/vendor/bin/phpunit" -c phpunit.xml     --do-not-cache-result --fail-on-empty-test-suite --fail-on-skipped --fail-on-incomplete --fail-on-warning     --fail-on-risky --log-junit "$work/m1.xml" "$suite"); then
    failed_checks+=(phpunit)
fi

"$php_bin" /dev/stdin "$work/m1.xml" "${failed_checks[@]}" > "$work/receipt.json" <<'PHP'
<?php

declare(strict_types=1);

$checks = array_slice($argv, 2);
$passed = $failed = $skipped = 0;
if (is_file($argv[1])) {
    $document = new DOMDocument();
    if (!$document->load($argv[1], LIBXML_NONET) || $document->doctype !== null) {
        $checks[] = 'invalid_junit';
    } else {
        foreach ($document->getElementsByTagName('testcase') as $case) {
            if ($case->getElementsByTagName('skipped')->length > 0) {
                ++$skipped;
            } elseif ($case->getElementsByTagName('failure')->length + $case->getElementsByTagName('error')->length > 0) {
                ++$failed;
            } else {
                ++$passed;
            }
        }
    }
}
if ($passed + $failed + $skipped === 0) {
    $checks[] = 'empty_junit';
}
echo json_encode([
    'passed' => $passed,
    'failed' => $failed,
    'skipped' => $skipped,
    'failed_checks' => $checks,
    'unverified_proofs' => [
        'boundary_rejected_before_tool_port',
        'five_contour_dual_narrowing',
        'hitl_concurrency_and_role_drift',
        'four_layer_prompt_injection',
        'pii_zero_leak_at_all_delivery_surfaces',
        'live_rag_acl_revocation_and_hnsw',
        'live_paid_dispatch_cas_and_reconciliation',
        'live_knowkit_purge_and_terminal_receipt',
        'live_outbound_webhook_ssrf_and_idempotent_replay',
    ],
], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), "\n";
PHP
mv -f -- "$work/receipt.json" "$out"
jq -e '
    .skipped == 0 and .failed == 0 and .passed > 0 and
    .failed_checks == [] and .unverified_proofs == [] and
    .injection_bypass_rate == 0 and .pii_leaks == 0 and .redis_stream_pii_leaks == 0 and
    .rag_acl_leaks == 0 and .controllm_fresh_denial_paid_calls == 0 and
    .knowkit_live_purge_verified == true and .outbound_webhook_live_delivery_verified == true and
    .outbound_webhook_ssrf_blocked == true and .outbound_webhook_replay_verified == true
' "$out" > /dev/null
