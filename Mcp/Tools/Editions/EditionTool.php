<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Mcp\Tools\Editions;

use UpturnStudio\Boost\Mcp\Tool;
use UpturnStudio\Boost\Mcp\ToolContext;
use UpturnStudio\Boost\Support\Project;
use UpturnStudio\Boost\Support\Redactor;

/**
 * UpturnStudio_Boost
 *
 * Shared helpers for the edition tools (Mage-OS, Adobe Commerce, Cloud, B2B, SaaS services).
 * Everything here works from files and raw PDO, never by instantiating Adobe-only classes, so
 * the tools load (and correctly stay unregistered) on Open Source and Mage-OS.
 */
abstract class EditionTool extends Tool
{
    /** @var array<string, array>|null */
    private ?array $lock = null;

    /** composer.lock packages keyed by lower-case name, with require/replace/extra kept. */
    protected function lockPackages(Project $project): array
    {
        if ($this->lock !== null) {
            return $this->lock;
        }
        $this->lock = [];
        $file = $project->path('composer.lock');
        if (!is_file($file)) {
            return $this->lock;
        }
        $data = (array) json_decode((string) file_get_contents($file), true);
        foreach (['packages', 'packages-dev'] as $key) {
            foreach ((array) ($data[$key] ?? []) as $package) {
                if (isset($package['name'])) {
                    $this->lock[strtolower((string) $package['name'])] = $package;
                }
            }
        }
        return $this->lock;
    }

    /** Module name declared by an installed package (etc/module.xml), or null. */
    protected function moduleNameOfPackage(Project $project, string $package): ?string
    {
        $path = $project->package($package)['path'] ?? null;
        if ($path === null || !is_file($path . '/etc/module.xml')) {
            return null;
        }
        $xml = (string) @file_get_contents($path . '/etc/module.xml');
        return preg_match('/<module\s+name="([A-Za-z0-9_]+)"/', $xml, $m) ? $m[1] : null;
    }

    /**
     * core_config_data rows whose path starts with one of the prefixes, with secrets masked.
     * env.php "system" overrides are reported separately because they win over the database.
     *
     * @return array{rows: array<int, array>, env_overrides: array, error: ?string}
     */
    protected function configRows(ToolContext $context, array $prefixes, bool $maskAll = false): array
    {
        $rows = [];
        $error = null;
        try {
            $db = $context->database();
            $where = implode(' OR ', array_fill(0, count($prefixes), 'path LIKE ?'));
            $bind = array_map(static fn ($p) => rtrim($p, '/') . '/%', $prefixes);
            $rows = $db->select(
                'SELECT scope, scope_id, path, value FROM ' . $db->table('core_config_data') . " WHERE {$where} ORDER BY path, scope, scope_id",
                $bind
            );
        } catch (\Throwable $e) {
            $error = $e->getMessage();
        }
        $rows = $maskAll ? array_map(static fn ($r) => ['value' => self::maskValue($r['value'])] + $r, $rows) : Redactor::rows($rows);

        $overrides = [];
        foreach ((array) $context->project->envValue('system', []) as $scope => $scopeData) {
            foreach ($prefixes as $prefix) {
                $value = Project::dig((array) $scopeData, $prefix);
                if ($value === null && is_array($scopeData)) {
                    // websites/stores scopes: system/websites/<code>/<path>
                    foreach ($scopeData as $code => $codeData) {
                        $nested = is_array($codeData) ? Project::dig($codeData, $prefix) : null;
                        if ($nested !== null) {
                            $overrides["{$scope}/{$code}/{$prefix}"] = Redactor::config((array) $nested);
                        }
                    }
                    continue;
                }
                if ($value !== null) {
                    $overrides["{$scope}/{$prefix}"] = is_array($value) ? Redactor::config($value) : $value;
                }
            }
        }
        return ['rows' => $rows, 'env_overrides' => $overrides, 'error' => $error];
    }

    /** Show only that a secret is set, plus its last 4 characters for telling keys apart. */
    protected static function maskValue(mixed $value): mixed
    {
        if (!is_string($value) || $value === '') {
            return $value;
        }
        if (Redactor::looksEncrypted($value)) {
            return Redactor::MASK . ' (encrypted)';
        }
        return strlen($value) > 8 ? Redactor::MASK . ' …' . substr($value, -4) : Redactor::MASK;
    }

    protected function tableExists(ToolContext $context, string $table): bool
    {
        try {
            $db = $context->database();
            return $db->select('SHOW TABLES LIKE ?', [$db->table($table)]) !== [];
        } catch (\Throwable) {
            return false;
        }
    }

    protected function count(ToolContext $context, string $table): ?int
    {
        if (!$this->tableExists($context, $table)) {
            return null;
        }
        $db = $context->database();
        return (int) ($db->select('SELECT COUNT(*) AS c FROM ' . $db->table($table))[0]['c'] ?? 0);
    }
}
