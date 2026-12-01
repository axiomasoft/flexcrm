<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Infrastructure\Exchange;

use FlexCrm\Modules\Spreadsheets\Domain\Shared\IdleTransactionPort;
use stdClass;
use Vaulter\Sheets\Configuration\WorkbookLimits;
use Vaulter\Sheets\Contracts\WorkbookExchangeRuntime;
use Vaulter\Sheets\Data\WorkbookProblem;
use Vaulter\Sheets\Exchange\ExchangeWire;

final readonly class GuardedWorkbookExchangeRuntime implements WorkbookExchangeRuntime
{
    public function __construct(
        private WorkbookExchangeRuntime $upstream,
        private IdleTransactionPort $transactions,
        private GuardCsvExport $csv,
    ) {}

    public function exchange(stdClass $request): stdClass
    {
        $this->transactions->assertIdle();
        if (($request->operation ?? null) !== 'export' || ($request->format ?? null) !== 'csv') {
            return $this->upstream->exchange($request);
        }
        $request = clone $request;
        $request->options = clone ($request->options ?? new stdClass());
        if (($request->options->formula_injection_defense ?? true) !== true) {
            throw new WorkbookProblem('unsupported_content', 422, ['reason' => 'formula_injection_defense_required']);
        }
        $request->options->formula_injection_defense = true;
        $request->options->formula_injection_mode = 'SingleQuote';
        $reply = $this->upstream->exchange($request);
        $dialect = $reply->report->dialect ?? null;
        if (!$dialect instanceof stdClass || ($dialect->formula_injection_defense ?? null) !== true
            || !is_string($dialect->delimiter ?? null) || !is_string($dialect->quote ?? null) || !is_string($dialect->line_ending ?? null)) {
            throw new WorkbookProblem('runtime_failed', 503);
        }
        $safe = $this->csv->sanitize(ExchangeWire::decodeOutput($reply), $dialect->delimiter, $dialect->quote, $dialect->line_ending);
        if (strlen($safe) > WorkbookLimits::fromConfig()->exportBytes) {
            throw new WorkbookProblem('limit_exceeded', 413);
        }
        $reply->output_sha256 = hash('sha256', $safe);
        $reply->report->output_sha256 = $reply->output_sha256;
        $reply->output_b64 = base64_encode($safe);

        return $reply;
    }
}
