<?php

declare(strict_types=1);

namespace FlexChassis\Kernel;

use Illuminate\Console\Events\CommandStarting;
use Illuminate\Support\ServiceProvider;
use LogicException;

/**
 * Product-neutral Ring 0 kernel provider enforcing Level-2 protection against
 * ad-hoc Artisan `migrate*` execution outside authorized control-plane cells.
 */
final class KernelServiceProvider extends ServiceProvider
{
    /** @var list<string> */
    public const array DEFAULT_ALLOWED_MIGRATE_CELLS = ['central'];

    public function register(): void
    {
        // Intentionally side-effect free (no I/O, no env() reads).
    }

    public function boot(): void
    {
        if (!$this->app->bound('events')) {
            return;
        }

        $this->app->make('events')->listen(
            CommandStarting::class,
            $this->guardCommandStarting(...),
        );
    }

    public function guardCommandStarting(CommandStarting $event): void
    {
        self::assertArtisanCommandAllowed(
            command: $event->command,
            cellName: $this->resolveCellName(),
            allowedCells: $this->resolveAllowedMigrateCells(),
        );
    }

    /**
     * Blocks Artisan `migrate*` commands outside allowed cells to prevent
     * accidental creation or mutation of `public.migrations` (V3 Level-2 guard).
     *
     * @param  list<string>  $allowedCells
     */
    public static function assertArtisanCommandAllowed(
        ?string $command,
        string $cellName,
        array $allowedCells = self::DEFAULT_ALLOWED_MIGRATE_CELLS,
    ): void {
        if ($command === null || preg_match('/\Amigrate(?::|\z)/i', trim($command)) !== 1) {
            return;
        }

        $normalizedCell = strtolower(trim($cellName));
        if ($normalizedCell !== '' && in_array($normalizedCell, $allowedCells, true)) {
            return;
        }

        throw new LogicException(sprintf(
            'Artisan command "%s" is forbidden in tenant cell "%s"; run tenant migrations via the DAG manifest executor.',
            $command,
            $normalizedCell !== '' ? $normalizedCell : 'unknown',
        ));
    }

    private function resolveCellName(): string
    {
        if ($this->app->bound('config')) {
            $config = $this->app->make('config');
            $configured = $config->get('kernel.cell', $config->get('app.cell'));
            if (is_string($configured) && trim($configured) !== '') {
                return strtolower(trim($configured));
            }
        }

        return strtolower(basename($this->app->basePath()));
    }

    /** @return list<string> */
    private function resolveAllowedMigrateCells(): array
    {
        if (!$this->app->bound('config')) {
            return self::DEFAULT_ALLOWED_MIGRATE_CELLS;
        }

        $configured = $this->app->make('config')->get('kernel.allowed_migrate_cells');
        if (!is_array($configured) || $configured === []) {
            return self::DEFAULT_ALLOWED_MIGRATE_CELLS;
        }

        return array_values(array_map(
            static fn (mixed $cell): string => strtolower(trim((string) $cell)),
            $configured,
        ));
    }
}
