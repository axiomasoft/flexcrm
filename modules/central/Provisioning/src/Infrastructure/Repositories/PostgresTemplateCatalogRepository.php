<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Infrastructure\Repositories;

use FlexCrm\Modules\Provisioning\Application\Ports\TemplateCatalogRepository;
use FlexCrm\Modules\Provisioning\Application\Ports\TemplateDba;
use FlexCrm\Modules\Provisioning\Domain\ClusterRoleCatalog;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

final readonly class PostgresTemplateCatalogRepository implements TemplateCatalogRepository
{
    public function __construct(private TemplateDba $dba) {}

    public function assertOutsideTransaction(object $controlConnection, object $dbaConnection): void
    {
        if (self::pdo($dbaConnection)->inTransaction() || self::pdo($controlConnection)->inTransaction()) {
            throw new RuntimeException('Template catalog operations must run outside open database transactions.');
        }
    }

    public function assertSameCluster(object $controlConnection, object $dbaConnection): void
    {
        $controlPdo = self::pdo($controlConnection);
        $dbaPdo = self::pdo($dbaConnection);
        if ($controlPdo === $dbaPdo) {
            return;
        }
        $sql = 'SELECT system_identifier FROM pg_catalog.pg_control_system()';
        if ($controlPdo->query($sql)->fetchColumn() !== $dbaPdo->query($sql)->fetchColumn()) {
            throw new RuntimeException('Template publication requires the control catalog and DBA connection on the same cluster.');
        }
    }

    public function loadTemplate(object $controlConnection, int $version, bool $lock = false): ?array
    {
        $sql = 'SELECT id, status, db_name, schema_hash FROM provisioning.tenant_pg_templates WHERE version = ?';
        $stmt = self::pdo($controlConnection)->prepare($sql.($lock ? ' FOR UPDATE NOWAIT' : ''));
        $stmt->execute([$version]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function insertBuildingTemplate(
        object $controlConnection,
        string $templateId,
        int $version,
        string $targetDb,
        string $schemaHash,
    ): array {
        $pdo = self::pdo($controlConnection);
        $insert = $pdo->prepare(<<<'SQL'
            INSERT INTO provisioning.tenant_pg_templates (id, version, status, db_name, schema_hash)
            VALUES (?, ?, 'building', ?, ?)
            SQL);
        $insert->execute([$templateId, $version, $targetDb, $schemaHash]);

        return $this->loadTemplate($pdo, $version)
            ?? throw new RuntimeException("Failed to load building template row for version {$version}.");
    }

    public function registerReadyTemplate(
        object $controlConnection,
        object $dbaConnection,
        array $template,
        int $version,
    ): void {
        $controlPdo = self::pdo($controlConnection);
        $dbaPdo = self::pdo($dbaConnection);
        $retiredDbQuoted = null;
        $controlPdo->beginTransaction();
        try {
            $controlPdo->exec('LOCK TABLE provisioning.tenant_pg_templates IN SHARE ROW EXCLUSIVE MODE NOWAIT');
            $this->advanceReadyVersion($controlPdo, $dbaPdo, $template, $version, $retiredDbQuoted);
            $controlPdo->commit();
        } catch (Throwable $failure) {
            if ($controlPdo->inTransaction()) {
                $controlPdo->rollBack();
            }
            if ($retiredDbQuoted !== null) {
                try {
                    $dbaPdo->exec("ALTER DATABASE {$retiredDbQuoted} RESET flexcrm.template_retired_at");
                } catch (Throwable) {
                }
            }
            throw $failure;
        }
    }

    /**
     * The caller seals and renames the database on this same connection and transaction.
     * A failed version fence therefore leaves the previous ready database and row intact.
     */
    public function registerSealedTemplate(PDO $pdo, string $templateId, int $version, string $target, string $catalogHash): void
    {
        if (!$pdo->inTransaction()) {
            throw new RuntimeException('Sealed template registration requires the publication transaction.');
        }
        $pdo->exec('LOCK TABLE provisioning.tenant_pg_templates IN SHARE ROW EXCLUSIVE MODE NOWAIT');
        $template = $this->insertBuildingTemplate($pdo, $templateId, $version, $target, $catalogHash);
        $retiredDbQuoted = null;
        $this->advanceReadyVersion($pdo, $pdo, $template, $version, $retiredDbQuoted);
    }

    /** @param array<string, mixed> $template */
    private function advanceReadyVersion(PDO $controlPdo, PDO $dbaPdo, array $template, int $version, ?string &$retiredDbQuoted): void
    {
        $current = $this->loadTemplate($controlPdo, $version, lock: true);
        if ($current !== $template || $current['status'] !== 'building') {
            throw new RuntimeException('Template publication intent changed during verification.');
        }
        $latest = $controlPdo->query(<<<'SQL'
            SELECT id, version, db_name
              FROM provisioning.tenant_pg_templates
             WHERE status IN ('ready', 'retired', 'dropping', 'dropped')
             ORDER BY version DESC LIMIT 1
            SQL)->fetch(PDO::FETCH_ASSOC);
        if (is_array($latest) && (int) $latest['version'] >= $version) {
            throw new RuntimeException('A newer template version has already been published.');
        }

        $previous = $controlPdo->query(<<<'SQL'
            SELECT id, version, db_name, schema_hash
              FROM provisioning.tenant_pg_templates
             WHERE status = 'ready' ORDER BY version DESC LIMIT 1 FOR UPDATE NOWAIT
            SQL)->fetch(PDO::FETCH_ASSOC);
        if (is_array($previous)) {
            $previousVersion = (int) $previous['version'];
            $database = $this->dba->resolveTemplateDbName($previousVersion, $previous['db_name']);
            $physical = $this->dba->physicalTemplate($controlPdo, $database);
            if ($physical === null || !$physical['is_template'] || !$this->dba->matchesPhysical($physical, $previous, $previousVersion)) {
                throw new RuntimeException('The ready predecessor does not match its physical template identity.');
            }
            $timestamp = $controlPdo->query('SELECT clock_timestamp()::text')->fetchColumn();
            $qPreviousDb = ClusterRoleCatalog::quoteIdent($database);
            $retireGucSql = 'ALTER DATABASE '.$qPreviousDb.' SET flexcrm.template_retired_at = '.$dbaPdo->quote((string) $timestamp);
            if ($controlPdo === $dbaPdo) {
                $controlPdo->exec($retireGucSql);
            } else {
                $dbaPdo->exec($retireGucSql);
                $retiredDbQuoted = $qPreviousDb;
            }
            $controlPdo->prepare("UPDATE provisioning.tenant_pg_templates SET status = 'retired' WHERE id = ?")->execute([$previous['id']]);
        }
        $controlPdo->prepare("UPDATE provisioning.tenant_pg_templates SET status = 'ready' WHERE id = ?")->execute([$template['id']]);
    }

    public function beginTemplateRetirement(object $controlConnection, int $version): array
    {
        $controlPdo = self::pdo($controlConnection);
        $controlPdo->beginTransaction();
        try {
            $template = $this->loadTemplate($controlPdo, $version, lock: true);
            if ($template === null || !in_array($template['status'], ['retired', 'dropping'], true)) {
                return ['action' => 'skip'];
            }
            $dbName = $this->dba->resolveTemplateDbName($version, $template['db_name']);
            $physical = $this->dba->physicalTemplate($controlPdo, $dbName);
            if ($physical === null && $template['status'] === 'dropping') {
                $controlPdo->prepare("UPDATE provisioning.tenant_pg_templates SET status = 'dropped' WHERE id = ?")->execute([$template['id']]);
                $controlPdo->commit();

                return ['action' => 'already_dropped'];
            }
            if ($physical === null || !$this->dba->matchesPhysical($physical, $template, $version)
                || !$physical['past_retention'] || ($template['status'] === 'retired' && !$physical['is_template'])) {
                return ['action' => 'skip'];
            }

            $inUse = $controlPdo->prepare(<<<'SQL'
                SELECT EXISTS (
                    SELECT 1 FROM provisioning.cp_provisioning_sagas
                     WHERE template_version = ? AND state NOT IN ('COMPLETED', 'FAILED_COMPENSATED')
                    UNION ALL
                    SELECT 1 FROM provisioning.tenant_pg_provision_attempts
                     WHERE template_version = ? AND status IN ('accepted', 'running', 'uncertain')
                )
                SQL);
            $inUse->execute([$version, $version]);
            if ($inUse->fetchColumn()) {
                return ['action' => 'skip'];
            }

            // PendingPool takes the same row lock and admits work only while status is ready.
            $controlPdo->prepare("UPDATE provisioning.tenant_pg_templates SET status = 'dropping' WHERE id = ?")->execute([$template['id']]);
            $controlPdo->commit();

            return ['action' => 'drop', 'template' => $template, 'db_name' => $dbName];
        } finally {
            if ($controlPdo->inTransaction()) {
                $controlPdo->rollBack();
            }
        }
    }

    public function markTemplateDropped(object $controlConnection, string $templateId): void
    {
        self::pdo($controlConnection)
            ->prepare("UPDATE provisioning.tenant_pg_templates SET status = 'dropped' WHERE id = ? AND status = 'dropping'")
            ->execute([$templateId]);
    }

    private static function pdo(object $connection): PDO
    {
        if (!$connection instanceof PDO) {
            throw new InvalidArgumentException('PostgresTemplateCatalogRepository requires a PDO connection.');
        }

        return $connection;
    }
}
