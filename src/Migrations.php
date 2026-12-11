<?php

namespace nonini\DbMigration;

use DirectoryIterator;
use Exception;
use nonini\ZfDb\Adapter\Exception\AdapterException;
use nonini\ZfDb\Adapter\Pdo\PdoAdapter as Db;
use nonini\ZfDb\Adapter\Pdo\Mysql;
use nonini\ZfDb\Adapter\Pdo\Pgsql;
use InvalidArgumentException;
use RuntimeException;

class Migrations
{
    public const DB_TYPE_MYSQL = 'mysql';
    public const DB_TYPE_POSTGRESQL = 'pgsql';

    protected Db $db;
    /** @var string mysql or pgsql */
    protected string $dbType;
    protected string $schemaDirectory;
    protected string $tableName;

    public function __construct(Db $db, string $schemaDirectory, string $tableName = 'schema_migration')
    {
        $this->db = $db;
        $this->tableName = $tableName;
        $this->schemaDirectory = $schemaDirectory;
        if ($db instanceof Mysql) {
            $this->dbType = self::DB_TYPE_MYSQL;
        } elseif ($db instanceof Pgsql) {
            $this->dbType = self::DB_TYPE_POSTGRESQL;
        } else {
            throw new InvalidArgumentException(sprintf(
                'Migrations are currently supported for MySQL and PostgreSQL only, got %s',
                get_class($db)
            ));
        }
    }

    /**
     * Still unused
     *
     * @throws AdapterException
     */
    protected function createMigrationsTable(): void
    {
        if ($this->dbType === self::DB_TYPE_POSTGRESQL) {
            $create = /** @lang text */
                <<<SQL

CREATE TABLE {$this->tableName} (
  schema_version SMALLINT NOT NULL,
  migration_time TIMESTAMP WITH TIME ZONE NOT NULL,
  PRIMARY KEY (schema_version)
);

SQL;
        } else {
            $create = /** @lang text */
                <<<SQL
CREATE TABLE {$this->tableName} (
  schema_version SMALLINT UNSIGNED NOT NULL,
  migration_time DATETIME NOT NULL,
  PRIMARY KEY (schema_version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE utf8mb4_bin;
SQL;
        }
        $this->db->exec($create);
    }

    public function getLastMigrationNumber(): int
    {
        try {
            $query = $this->db->select()->from(
                ['m' => $this->getTableName()],
                ['schema_version' => 'MAX(schema_version)']
            );

            return (int) $this->db->fetchOne($query);
        } catch (Exception $e) {
            return 0;
        }
    }

    protected function getTableName(): string
    {
        return $this->tableName;
    }

    /**
     * @return bool
     */
    public function hasAnyTable(): bool
    {
        return count($this->db->listTables()) > 0;
    }

    public function hasTable(string $tableName): bool
    {
        return in_array($tableName, $this->db->listTables());
    }

    public function hasMigrationsTable(): bool
    {
        return $this->hasTable($this->tableName);
    }

    public function hasSchema(): bool
    {
        return $this->listPendingMigrations() !== [0];
    }

    public function hasPendingMigrations(): bool
    {
        return $this->countPendingMigrations() > 0;
    }

    public function countPendingMigrations(): int
    {
        return count($this->listPendingMigrations());
    }

    /**
     * @return Migration[]
     */
    public function getPendingMigrations(): array
    {
        $migrations = array();
        foreach ($this->listPendingMigrations() as $version) {
            $migrations[] = new Migration(
                $version,
                $this->loadMigrationFile($version)
            );
        }

        return $migrations;
    }

    public function applyPendingMigrations(): self
    {
        foreach ($this->getPendingMigrations() as $migration) {
            $migration->apply($this->db);
        }

        return $this;
    }

    /**
     * @return int[]
     */
    public function listPendingMigrations(): array
    {
        $lastMigration = $this->getLastMigrationNumber();
        if ($lastMigration === 0) {
            return [0];
        }

        return $this->listMigrationsAfter($lastMigration);
    }

    /**
     * @return int[]
     */
    public function listAllMigrations(): array
    {
        $dir = $this->getMigrationsDirectory();
        $versions = [];

        if (! is_readable($dir)) {
            return $versions;
        }

        foreach (new DirectoryIterator($dir) as $file) {
            if ($file->isDot()) {
                continue;
            }

            $filename = $file->getFilename();
            if (preg_match('/^upgrade_(\d+)\.sql$/', $filename, $match)) {
                $versions[] = (int) $match[1];
            }
        }

        sort($versions);

        return $versions;
    }

    public function loadMigrationFile(int $version): string
    {
        if ($version === 0) {
            $filename = $this->getFullSchemaFile();
        } else {
            $filename = sprintf(
                '%s/upgrade_%d.sql',
                $this->getMigrationsDirectory(),
                $version
            );
        }

        $content = file_get_contents($filename);
        if ($content === false) {
            throw new RuntimeException("Failed to load migration $version from $filename");
        }

        return $content;
    }

    /**
     * @return int[]
     */
    protected function listMigrationsAfter(int $version): array
    {
        $filtered = [];
        foreach ($this->listAllMigrations() as $available) {
            if ($available > $version) {
                $filtered[] = $available;
            }
        }

        return $filtered;
    }

    public function getSchemaDirectory(?string $subDirectory = null): string
    {
        if ($subDirectory === null) {
            return $this->schemaDirectory;
        } else {
            return $this->schemaDirectory . '/' . ltrim($subDirectory, '/');
        }
    }

    public function getMigrationsDirectory(): string
    {
        return $this->getSchemaDirectory($this->dbType . '-migrations');
    }

    protected function getFullSchemaFile(): string
    {
        return $this->getSchemaDirectory($this->dbType . '.sql');
    }
}
