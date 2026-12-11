<?php

namespace nonini\DbMigration;

use Exception;
use nonini\ZfDb\Adapter\Pdo\PdoAdapter as Db;
use RuntimeException;

class Migration
{
    protected string $sql;
    protected int $version;

    public function __construct(int $version, string $sql)
    {
        $this->version = $version;
        $this->sql     = $sql;
    }

    public function apply(Db $db): self
    {
        // TODO: this is fragile and depends on accordingly written schema files:
        $sql = preg_replace('/-- .*$/m', '', $this->sql);
        if (!is_string($sql)) {
            throw new RuntimeException(sprintf('Migration %d is invalid', $this->version));
        }
        $queries = preg_split('/[\n\s\t]*;[\n\s\t]+/', $sql, -1, PREG_SPLIT_NO_EMPTY);

        if (empty($queries)) {
            throw new RuntimeException(sprintf('Migration %d has no queries', $this->version));
        }

        try {
            foreach ($queries as $query) {
                if (preg_match('/^(?:OPTIMIZE|EXECUTE) /i', $query)) {
                    $db->query($query);
                } else {
                    $db->exec($query);
                }
            }
        } catch (Exception $e) {
            throw new RuntimeException(sprintf(
                'Migration %d failed (%s) while running %s',
                $this->version,
                $e->getMessage(),
                $query
            ));
        }

        return $this;
    }
}
