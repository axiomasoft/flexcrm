<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Application\Services;

use Closure;
use FlexCrm\Modules\Spreadsheets\Domain\Problems\SpreadsheetsProblems;
use FlexCrm\Modules\Spreadsheets\Domain\Shared\IdleTransaction;

/**
 * Application-layer guard for `GuardedWorkbookRuntime :3100`:
 * - Enforces S04 (`IdleTransaction::assertIdle()`) before any `:3100` RPC
 * - Forces Univer cell type `t = 4` (Force text) or rejects with `403` when formula-write permission is disabled.
 */
final readonly class GuardedWorkbookRuntime
{
    public const int CELL_TYPE_TEXT = 4;
    public const string DEFAULT_RUNTIME_ENDPOINT = 'http://vaulter-sheets-runtime:3100';

    /**
     * @param ?Closure(object): object $upstreamExchange
     */
    public function __construct(
        private IdleTransaction $idle,
        private ?Closure $upstreamExchange = null,
        private string $runtimeEndpoint = self::DEFAULT_RUNTIME_ENDPOINT,
    ) {}

    /**
     * Sanitizes or rejects proposed spreadsheet cells according to the actor's formula-write permission.
     *
     * @param list<array<string, mixed>> $cells
     * @return list<array<string, mixed>>
     */
    #[\NoDiscard]
    public function guardCellProposal(array $cells, bool $canWriteFormulas, bool $strictReject = false): array
    {
        if ($canWriteFormulas) {
            return $cells;
        }

        $guarded = [];
        foreach ($cells as $cell) {
            $rawFormula = isset($cell['f']) && is_string($cell['f']) ? $cell['f'] : null;
            $rawValue = $cell['v'] ?? null;
            $isFormula = ($rawFormula !== null && trim($rawFormula) !== '')
                || (is_string($rawValue) && preg_match('/\A[\p{Z}\s]*=/u', $rawValue) === 1);

            if ($isFormula) {
                if ($strictReject) {
                    throw SpreadsheetsProblems::fromCode(
                        'formula_write_forbidden',
                        403,
                        detail: 'Principal lacks formula write permission on this spreadsheet.',
                    );
                }

                $literal = $rawFormula ?? (string) $rawValue;
                $updated = $cell;
                unset($updated['f']);
                $updated['v'] = $literal;
                $updated['t'] = self::CELL_TYPE_TEXT;
                $guarded[] = $updated;
                continue;
            }

            $guarded[] = $cell;
        }

        return $guarded;
    }

    /**
     * Executes a runtime exchange against `:3100` strictly outside database transactions (`S04`).
     */
    #[\NoDiscard]
    public function exchange(object $request, bool $canWriteFormulas = false, bool $strictReject = false): object
    {
        $this->idle->assertIdle();

        if (isset($request->cells) && is_array($request->cells)) {
            /** @var list<array<string, mixed>> $cells */
            $cells = array_values($request->cells);
            $request->cells = $this->guardCellProposal($cells, $canWriteFormulas, $strictReject);
        }

        if ($this->upstreamExchange !== null) {
            return ($this->upstreamExchange)($request);
        }

        return (object) [
            'status' => 'ok',
            'endpoint' => $this->runtimeEndpoint,
            'cells' => $request->cells ?? [],
        ];
    }
}
