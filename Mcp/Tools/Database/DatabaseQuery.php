<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Mcp\Tools\Database;

use UpturnStudio\Boost\Mcp\Tool;
use UpturnStudio\Boost\Mcp\ToolContext;
use UpturnStudio\Boost\Support\ReadOnlySql;
use UpturnStudio\Boost\Support\Redactor;
use UpturnStudio\Boost\Support\ToolException;

/**
 * UpturnStudio_Boost
 *
 * Read-only SQL against the Magento database (raw PDO from env.php, no bootstrap). Two layers:
 * a lexical guard, then SET TRANSACTION READ ONLY + always rollback. Rows are capped and
 * secret columns / encrypted values are masked.
 */
class DatabaseQuery extends Tool
{
    public function name(): string
    {
        return 'database-query';
    }

    public function description(): string
    {
        return 'Execute a read-only SQL query (SELECT, SHOW, EXPLAIN, DESCRIBE, WITH ... SELECT) against the Magento database. '
            . 'Use the real table names (the table prefix from env.php is applied automatically to {{table}} placeholders, e.g. SELECT * FROM {{core_config_data}}). '
            . 'Results are capped (default 100 rows) and password/token/encrypted values are masked. '
            . 'Remember EAV: product attribute values live in catalog_product_entity_{varchar,int,decimal,text,datetime} keyed by attribute_id and store_id; on Adobe Commerce, staged entities join on row_id, not entity_id.';
    }

    public function properties(): array
    {
        return [
            'query' => ['type' => 'string', 'description' => 'The SQL query. Only read-only statements are allowed.'],
            'connection' => ['type' => 'string', 'description' => 'env.php db/connection name (default "default"; split-database installs may have "checkout"/"sales"). Use database-connections to list them.'],
            'limit' => ['type' => 'integer', 'description' => 'Maximum rows to return (default 100, max 1000).'],
        ];
    }

    public function required(): array
    {
        return ['query'];
    }

    public function handle(array $arguments, ToolContext $context): string|array
    {
        $sql = $this->requireString($arguments, 'query');
        $limit = $this->int($arguments, 'limit', 100, 1, 1000);
        $connectionName = $this->string($arguments, 'connection', 'default');

        $prefix = $context->project->tablePrefix();
        $sql = preg_replace_callback('/\{\{\s*([A-Za-z0-9_]+)\s*\}\}/', static fn ($m) => '`' . $prefix . $m[1] . '`', $sql) ?? $sql;

        $problem = ReadOnlySql::check($sql);
        if ($problem !== null) {
            throw new ToolException($problem);
        }

        $pdo = $context->database()->connection((string) $connectionName);
        $rows = [];
        $truncated = false;
        try {
            $pdo->exec('SET SESSION TRANSACTION READ ONLY');
            $pdo->beginTransaction();
            try {
                $pdo->exec('SET SESSION MAX_EXECUTION_TIME = 30000'); // MySQL (ms)
            } catch (\PDOException) {
                try {
                    $pdo->exec('SET SESSION max_statement_time = 30'); // MariaDB (s)
                } catch (\PDOException) {
                }
            }
            $statement = $pdo->query($sql);
            while ($statement !== false && ($row = $statement->fetch(\PDO::FETCH_ASSOC)) !== false) {
                if (count($rows) >= $limit) {
                    $truncated = true;
                    break;
                }
                foreach ($row as $column => $value) {
                    if (is_string($value) && strlen($value) > 2000) {
                        $row[$column] = substr($value, 0, 2000) . '... [' . strlen($value) . ' bytes]';
                    }
                }
                $rows[] = $row;
            }
        } catch (\PDOException $e) {
            throw new ToolException('Query failed: ' . $e->getMessage());
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            try {
                $pdo->exec('SET SESSION TRANSACTION READ WRITE');
            } catch (\Throwable) {
            }
        }

        $result = ['row_count' => count($rows), 'rows' => Redactor::rows($rows)];
        if ($truncated) {
            $result['truncated'] = "Only the first {$limit} rows are shown. Add a LIMIT/WHERE or raise \"limit\".";
        }
        return $result;
    }
}
