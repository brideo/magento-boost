<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Mcp\Tools\Database;

use UpturnStudio\Boost\Mcp\Tool;
use UpturnStudio\Boost\Mcp\ToolContext;

/**
 * UpturnStudio_Boost
 */
class DatabaseConnections extends Tool
{
    public function name(): string
    {
        return 'database-connections';
    }

    public function description(): string
    {
        return 'List the database connections configured in app/etc/env.php (default, plus checkout/sales on split-database installs), with host, database name and table prefix. Credentials are never returned.';
    }

    public function handle(array $arguments, ToolContext $context): string|array
    {
        $connections = [];
        foreach ((array) $context->project->envValue('db/connection', []) as $name => $config) {
            $connections[$name] = [
                'host' => $config['host'] ?? null,
                'dbname' => $config['dbname'] ?? null,
                'engine' => $config['engine'] ?? 'innodb',
                'active' => (string) ($config['active'] ?? '1') === '1',
            ];
        }
        $result = [
            'connections' => $connections,
            'table_prefix' => $context->project->tablePrefix(),
            'resources' => array_map(static fn ($r) => $r['connection'] ?? null, (array) $context->project->envValue('resource', [])),
        ];
        try {
            $version = $context->database()->select('SELECT VERSION() AS v')[0]['v'] ?? null;
            $result['server_version'] = $version;
        } catch (\Throwable $e) {
            $result['server_version'] = 'unreachable: ' . $e->getMessage();
        }
        return $result;
    }
}
