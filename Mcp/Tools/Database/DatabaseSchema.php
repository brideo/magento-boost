<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Mcp\Tools\Database;

use UpturnStudio\Boost\Mcp\Tool;
use UpturnStudio\Boost\Mcp\ToolContext;
use UpturnStudio\Boost\Support\ModulePaths;
use UpturnStudio\Boost\Support\ToolException;

/**
 * UpturnStudio_Boost
 *
 * Database structure from information_schema plus which module's etc/db_schema.xml declares
 * each table. Magento has 400+ tables, so without a filter only names are returned.
 */
class DatabaseSchema extends Tool
{
    public function name(): string
    {
        return 'database-schema';
    }

    public function description(): string
    {
        return 'Read the Magento database schema: tables, columns, indexes and foreign keys, plus which module\'s etc/db_schema.xml declares (and which modules extend) each table. '
            . 'Call without "filter" first for a compact list of table names with row estimates and owning module, then call again with "filter" (substring, e.g. "sales_order" or "catalog_product_entity") for full details. '
            . 'Use this before writing db_schema.xml, patches, resource models or SQL. Change schema only through db_schema.xml + db_schema_whitelist.json, never with ALTER statements.';
    }

    public function properties(): array
    {
        return [
            'filter' => ['type' => 'string', 'description' => 'Substring match on table names. Required for column/index details.'],
            'module' => ['type' => 'string', 'description' => 'Only tables declared or extended by this module, e.g. Magento_Sales.'],
            'include_column_details' => ['type' => 'boolean', 'description' => 'Add nullable, default, extra (auto_increment) and comments to columns. Default false.'],
            'max_tables' => ['type' => 'integer', 'description' => 'Maximum tables with full details (default 15).'],
        ];
    }

    public function handle(array $arguments, ToolContext $context): string|array
    {
        $db = $context->database();
        $schema = $db->databaseName();
        $prefix = $context->project->tablePrefix();
        $filter = $this->string($arguments, 'filter');
        $module = $this->string($arguments, 'module');
        $details = $this->bool($arguments, 'include_column_details');
        $maxTables = $this->int($arguments, 'max_tables', 15, 1, 100);

        $owners = ModulePaths::schemaOwners($context->project);
        $tables = $db->select(
            'SELECT TABLE_NAME AS name, TABLE_ROWS AS row_estimate, TABLE_TYPE AS type, ENGINE AS engine, TABLE_COMMENT AS comment
             FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME',
            [$schema]
        );

        $selected = [];
        foreach ($tables as $table) {
            $name = (string) $table['name'];
            $unprefixed = $prefix !== '' && str_starts_with($name, $prefix) ? substr($name, strlen($prefix)) : $name;
            if ($filter !== null && stripos($unprefixed, $filter) === false) {
                continue;
            }
            $tableOwners = $owners[$unprefixed] ?? [];
            if ($module !== null && !in_array($module, $tableOwners, true)) {
                continue;
            }
            $selected[$name] = $table + ['unprefixed' => $unprefixed, 'owners' => $tableOwners];
        }

        if ($filter === null && $module === null) {
            $list = [];
            foreach ($selected as $name => $table) {
                $list[$table['unprefixed']] = trim(($table['owners'][0] ?? '?') . ' ~' . (int) $table['row_estimate'] . ($table['type'] === 'VIEW' ? ' VIEW' : ''));
            }
            return [
                'engine' => 'mysql',
                'database' => $schema,
                'table_prefix' => $prefix,
                'table_count' => count($list),
                'hint' => 'Values are "<declaring module> ~<row estimate>". Call again with "filter" for columns, indexes and foreign keys.',
                'tables' => $list,
            ];
        }

        if ($selected === []) {
            throw new ToolException('No tables match. Call without "filter" to list all tables.');
        }

        $result = ['engine' => 'mysql', 'database' => $schema, 'table_prefix' => $prefix, 'tables' => []];
        $names = array_slice(array_keys($selected), 0, $maxTables);
        if (count($selected) > $maxTables) {
            $result['truncated'] = count($selected) . ' tables match; showing ' . $maxTables . '. Narrow the filter or raise max_tables. Also matching: '
                . implode(', ', array_slice(array_keys($selected), $maxTables, 60));
        }
        $in = implode(',', array_fill(0, count($names), '?'));
        $columns = $db->select(
            "SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA, COLUMN_COMMENT
             FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME IN ({$in}) ORDER BY TABLE_NAME, ORDINAL_POSITION",
            array_merge([$schema], $names)
        );
        $indexes = $db->select(
            "SELECT TABLE_NAME, INDEX_NAME, NON_UNIQUE, COLUMN_NAME, INDEX_TYPE
             FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = ? AND TABLE_NAME IN ({$in}) ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX",
            array_merge([$schema], $names)
        );
        $foreignKeys = $db->select(
            "SELECT k.TABLE_NAME, k.CONSTRAINT_NAME, k.COLUMN_NAME, k.REFERENCED_TABLE_NAME, k.REFERENCED_COLUMN_NAME, r.DELETE_RULE
             FROM information_schema.KEY_COLUMN_USAGE k
             JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA = k.TABLE_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME
             WHERE k.TABLE_SCHEMA = ? AND k.TABLE_NAME IN ({$in}) AND k.REFERENCED_TABLE_NAME IS NOT NULL",
            array_merge([$schema], $names)
        );

        foreach ($names as $name) {
            $table = $selected[$name];
            $entry = [
                'declared_by' => $table['owners'][0] ?? null,
                'extended_by' => array_slice($table['owners'], 1),
                'row_estimate' => (int) $table['row_estimate'],
                'columns' => [],
                'indexes' => [],
                'foreign_keys' => [],
            ];
            if ($table['comment'] !== '') {
                $entry['comment'] = $table['comment'];
            }
            $result['tables'][$table['unprefixed']] = $entry;
        }
        $key = static fn (string $name) => $prefix !== '' && str_starts_with($name, $prefix) ? substr($name, strlen($prefix)) : $name;
        foreach ($columns as $c) {
            $column = $details
                ? array_filter([
                    'type' => $c['COLUMN_TYPE'],
                    'nullable' => $c['IS_NULLABLE'] === 'YES',
                    'default' => $c['COLUMN_DEFAULT'],
                    'extra' => $c['EXTRA'] ?: null,
                    'comment' => $c['COLUMN_COMMENT'] ?: null,
                ], static fn ($v) => $v !== null)
                : $c['COLUMN_TYPE'] . ($c['IS_NULLABLE'] === 'YES' ? ' null' : '') . (str_contains((string) $c['EXTRA'], 'auto_increment') ? ' auto_increment' : '');
            $result['tables'][$key($c['TABLE_NAME'])]['columns'][$c['COLUMN_NAME']] = $column;
        }
        foreach ($indexes as $i) {
            $idx = &$result['tables'][$key($i['TABLE_NAME'])]['indexes'][$i['INDEX_NAME']];
            $idx['columns'][] = $i['COLUMN_NAME'];
            $idx['type'] = $i['INDEX_NAME'] === 'PRIMARY' ? 'primary' : ((int) $i['NON_UNIQUE'] === 0 ? 'unique' : strtolower((string) $i['INDEX_TYPE']));
            unset($idx);
        }
        foreach ($foreignKeys as $f) {
            $result['tables'][$key($f['TABLE_NAME'])]['foreign_keys'][] = $f['COLUMN_NAME'] . ' -> ' . $key((string) $f['REFERENCED_TABLE_NAME']) . '.' . $f['REFERENCED_COLUMN_NAME'] . ' ON DELETE ' . $f['DELETE_RULE'];
        }
        return $result;
    }
}
