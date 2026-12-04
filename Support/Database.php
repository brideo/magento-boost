<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Support;

use PDO;

/**
 * UpturnStudio_Boost
 *
 * A plain PDO connection built from app/etc/env.php - no Magento bootstrap - so database
 * tools keep working when the application is broken. Supports split databases
 * (db/connection/<name>), unix sockets and host:port notation.
 */
class Database
{
    /** @var array<string, PDO> */
    private array $connections = [];

    public function __construct(private readonly Project $project)
    {
    }

    /** @return string[] */
    public function connectionNames(): array
    {
        return array_keys((array) $this->project->envValue('db/connection', []));
    }

    public function connection(string $name = 'default'): PDO
    {
        if (isset($this->connections[$name])) {
            return $this->connections[$name];
        }
        $config = $this->project->envValue('db/connection/' . $name);
        if (!is_array($config)) {
            throw new ToolException("No database connection named \"{$name}\" in app/etc/env.php (db/connection). Available: " . implode(', ', $this->connectionNames()));
        }
        $host = (string) ($config['host'] ?? 'localhost');
        $dsn = 'mysql:dbname=' . ($config['dbname'] ?? '') . ';charset=utf8mb4';
        if (str_starts_with($host, '/')) {
            $dsn .= ';unix_socket=' . $host;
        } elseif (str_contains($host, ':') && !str_contains($host, ']')) {
            [$h, $port] = explode(':', $host, 2);
            $dsn .= is_numeric($port) ? ";host={$h};port={$port}" : ";unix_socket={$port}";
        } else {
            $dsn .= ';host=' . $host;
        }
        try {
            $pdo = new PDO($dsn, (string) ($config['username'] ?? ''), (string) ($config['password'] ?? ''), [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_TIMEOUT => 5,
            ]);
        } catch (\PDOException $e) {
            throw new ToolException('Could not connect to the database configured in app/etc/env.php (' . $name . '): '
                . $e->getMessage() . '. Is the database service running?');
        }
        return $this->connections[$name] = $pdo;
    }

    public function databaseName(string $name = 'default'): string
    {
        return (string) $this->project->envValue('db/connection/' . $name . '/dbname', '');
    }

    public function table(string $table): string
    {
        return $this->project->tablePrefix() . $table;
    }

    /** @return array<int, array<string, mixed>> */
    public function select(string $sql, array $bind = [], string $connection = 'default'): array
    {
        $statement = $this->connection($connection)->prepare($sql);
        $statement->execute($bind);
        return $statement->fetchAll();
    }
}
