<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Mcp\Tools\Core;

use Magento\Framework\Component\ComponentRegistrar;
use UpturnStudio\Boost\Mcp\ToolContext;
use UpturnStudio\Boost\Support\ToolException;

/**
 * UpturnStudio_Boost
 *
 * Lists modules (enabled state from app/etc/config.php, path from ComponentRegistrar, composer
 * name/version from the module's composer.json) or describes one module: sequence, dependents,
 * composer requirements, DB schema/data versions, patches and applied state, and a manifest of
 * what its etc/ files declare per area. Works from files + PDO only - no Magento bootstrap.
 */
class ModuleInfo extends CoreTool
{
    private const AREA_DIRS = ['', 'frontend/', 'adminhtml/', 'webapi_rest/', 'webapi_soap/', 'graphql/', 'crontab/'];

    private const FILES = [
        'di.xml', 'events.xml', 'routes.xml', 'crontab.xml', 'cron_groups.xml', 'webapi.xml', 'acl.xml',
        'system.xml', 'config.xml', 'menu.xml', 'db_schema.xml', 'db_schema_whitelist.json', 'indexer.xml',
        'mview.xml', 'communication.xml', 'queue_consumer.xml', 'queue_publisher.xml', 'queue_topology.xml',
        'extension_attributes.xml', 'email_templates.xml', 'widget.xml', 'schema.graphqls', 'cache.xml',
        'csp_whitelist.xml', 'sections.xml', 'fieldset.xml', 'catalog_attributes.xml',
    ];

    public function name(): string
    {
        return 'module-info';
    }

    public function description(): string
    {
        return 'List Magento modules (enabled/disabled, path, composer package and version) or, with "module", describe one module: '
            . 'load-order <sequence>, modules that sequence it, composer requirements, setup_module versions, data/schema patches and '
            . 'whether each is applied, and what its etc/ files declare per area (plugins, preferences, observers, routes, cron jobs, '
            . 'tables, CLI commands, webapi routes, GraphQL types). Use it before creating a module or to find which module owns a feature.';
    }

    public function properties(): array
    {
        return [
            'module' => ['type' => 'string', 'description' => 'Module name, e.g. "Magento_Catalog". Omit to list modules.'],
            'filter' => ['type' => 'string', 'description' => 'List mode: substring or glob on the module name, e.g. "UpturnStudio_" or "Magento_Catalog*".'],
            'status' => ['type' => 'string', 'enum' => ['all', 'enabled', 'disabled'], 'description' => 'List mode: filter by state (default all).'],
            'non_core_only' => ['type' => 'boolean', 'description' => 'List mode: hide magento/* and mage-os/* modules. Defaults to true when no "filter" is given (core modules are then only counted), false otherwise.'],
            'limit' => ['type' => 'integer', 'description' => 'List mode: max modules (default 400).'],
        ];
    }

    public function handle(array $arguments, ToolContext $context): string|array
    {
        $module = $this->string($arguments, 'module');
        return $module === null ? $this->listModules($arguments, $context) : $this->describe($module, $context);
    }

    private function listModules(array $arguments, ToolContext $context): array
    {
        $filter = $this->string($arguments, 'filter');
        $status = $this->string($arguments, 'status', 'all');
        $nonCore = $this->bool($arguments, 'non_core_only', $filter === null);
        $limit = $this->int($arguments, 'limit', 400, 1, 2000);
        $paths = (new ComponentRegistrar())->getPaths(ComponentRegistrar::MODULE);
        $flags = $context->project->modules();

        $rows = [];
        $counts = ['enabled' => 0, 'disabled' => 0, 'not_in_config_php' => 0];
        $names = array_unique(array_merge(array_keys($flags), array_keys($paths)));
        foreach ($names as $name) {
            $enabled = isset($flags[$name]) ? (int) $flags[$name] === 1 : null;
            $counts[$enabled === null ? 'not_in_config_php' : ($enabled ? 'enabled' : 'disabled')]++;
            if (!self::matches($name, $filter)) {
                continue;
            }
            if (($status === 'enabled' && $enabled !== true) || ($status === 'disabled' && $enabled !== false)) {
                continue;
            }
            $path = $paths[$name] ?? null;
            $composer = $path !== null ? $this->composer($path) : [];
            $core = $this->isCore($context, $path, $composer['name'] ?? null);
            if ($nonCore && $core) {
                continue;
            }
            $rows[] = array_filter([
                'name' => $name,
                'enabled' => $enabled,
                'package' => $composer['name'] ?? null,
                'version' => $composer['version'] ?? ($composer['name'] ?? null ? $context->project->packageVersion($composer['name']) : null),
                'path' => $this->relative($context, $path),
                'core' => $core,
            ], static fn ($v) => $v !== null);
        }
        $total = count($rows);
        return [
            'counts' => $counts,
            'matched' => $total,
            'truncated' => $total > $limit,
            'modules' => array_slice($rows, 0, $limit),
            'note' => 'Order is app/etc/config.php load order (sequence-resolved). "not_in_config_php" modules are registered but never enabled (run module:enable).',
        ];
    }

    private function describe(string $module, ToolContext $context): array
    {
        $paths = (new ComponentRegistrar())->getPaths(ComponentRegistrar::MODULE);
        if (!isset($paths[$module])) {
            $close = array_values(array_filter(array_keys($paths), static fn ($n) => stripos($n, $module) !== false));
            throw new ToolException("Module {$module} is not registered." . ($close ? ' Did you mean: ' . implode(', ', array_slice($close, 0, 8)) . '?' : ''));
        }
        $dir = rtrim($paths[$module], '/');
        $flags = $context->project->modules();
        $composer = $this->composer($dir);
        $declaration = $this->moduleXml($dir);

        $dependents = [];
        foreach ($paths as $name => $otherDir) {
            if ($name !== $module && in_array($module, $this->moduleXml((string) $otherDir)['sequence'], true)) {
                $dependents[] = $name;
            }
        }

        $files = [];
        foreach (self::AREA_DIRS as $areaDir) {
            foreach (self::FILES as $file) {
                if (is_file($dir . '/etc/' . $areaDir . $file)) {
                    $files[$areaDir === '' ? 'global' : rtrim($areaDir, '/')][] = 'etc/' . $areaDir . $file;
                }
            }
        }

        return array_filter([
            'name' => $module,
            'enabled' => isset($flags[$module]) ? (int) $flags[$module] === 1 : null,
            'path' => $this->relative($context, $dir),
            'package' => $composer['name'] ?? null,
            'version' => $composer['version'] ?? (isset($composer['name']) ? $context->project->packageVersion($composer['name']) : null),
            'setup_version' => $declaration['setup_version'],
            'sequence' => $declaration['sequence'],
            'sequenced_by' => $dependents,
            'composer_require' => $composer['require'] ?? null,
            'db' => $declaration['setup_version'] !== null ? $this->dbState($module, $context) : null,
            'patches' => $this->patches($dir, $module, $context),
            'files' => $files,
            'declares' => $this->declares($dir),
        ], static fn ($v) => $v !== null && $v !== []);
    }

    private function composer(string $dir): array
    {
        $file = $dir . '/composer.json';
        if (!is_file($file)) {
            return [];
        }
        $json = (array) json_decode((string) file_get_contents($file), true);
        return array_filter([
            'name' => isset($json['name']) ? strtolower((string) $json['name']) : null,
            'version' => $json['version'] ?? null,
            'require' => $json['require'] ?? null,
        ], static fn ($v) => $v !== null);
    }

    /** @return array{setup_version: ?string, sequence: string[]} */
    private function moduleXml(string $dir): array
    {
        $result = ['setup_version' => null, 'sequence' => []];
        $xpath = is_file($dir . '/etc/module.xml') ? $this->xpath((string) file_get_contents($dir . '/etc/module.xml')) : null;
        if ($xpath === null) {
            return $result;
        }
        $node = $xpath->query('/config/module')->item(0);
        if ($node instanceof \DOMElement && $node->hasAttribute('setup_version')) {
            $result['setup_version'] = $node->getAttribute('setup_version');
        }
        foreach ($xpath->query('/config/module/sequence/module') as $seq) {
            $result['sequence'][] = $seq->getAttribute('name');
        }
        return $result;
    }

    private function isCore(ToolContext $context, ?string $path, ?string $package): bool
    {
        if ($package !== null && (str_starts_with($package, 'magento/') || str_starts_with($package, 'mage-os/'))) {
            return true;
        }
        $vendor = $context->project->vendorDir();
        return $path !== null && (str_starts_with($path, $vendor . '/magento/') || str_starts_with($path, $vendor . '/mage-os/'));
    }

    private function dbState(string $module, ToolContext $context): ?array
    {
        try {
            $db = $context->database();
            $row = $db->select('SELECT schema_version, data_version FROM ' . $db->table('setup_module') . ' WHERE module = ?', [$module]);
            return $row[0] ?? ['schema_version' => null, 'data_version' => null, 'note' => 'setup_version declared but no setup_module row: run setup:upgrade'];
        } catch (\Throwable $e) {
            return ['error' => 'database unavailable: ' . $e->getMessage()];
        }
    }

    private function patches(string $dir, string $module, ToolContext $context): array
    {
        $namespace = str_replace('_', '\\', $module) . '\\Setup\\Patch\\';
        $classes = [];
        foreach (['Data', 'Schema'] as $type) {
            foreach (glob($dir . '/Setup/Patch/' . $type . '/*.php') ?: [] as $file) {
                $classes[strtolower($type)][] = $namespace . $type . '\\' . basename($file, '.php');
            }
        }
        if ($classes === []) {
            return [];
        }
        $applied = [];
        try {
            $db = $context->database();
            $all = array_merge(...array_values($classes));
            $marks = implode(',', array_fill(0, count($all), '?'));
            foreach ($db->select('SELECT patch_name FROM ' . $db->table('patch_list') . " WHERE patch_name IN ({$marks})", $all) as $row) {
                $applied[$row['patch_name']] = true;
            }
        } catch (\Throwable) {
            $applied = null;
        }
        $result = [];
        foreach ($classes as $type => $list) {
            foreach ($list as $class) {
                $result[$type][] = ['class' => $class, 'applied' => $applied === null ? null : isset($applied[$class])];
            }
        }
        return $result;
    }

    private function declares(string $dir): array
    {
        $out = [];
        $count = function (string $file, string $query) use ($dir): array {
            $result = [];
            foreach (self::AREA_DIRS as $areaDir) {
                $path = $dir . '/etc/' . $areaDir . $file;
                if (!is_file($path) || ($xpath = $this->xpath((string) file_get_contents($path))) === null) {
                    continue;
                }
                $n = $xpath->query($query)->length;
                if ($n > 0) {
                    $result[$areaDir === '' ? 'global' : rtrim($areaDir, '/')] = $n;
                }
            }
            return $result;
        };
        $names = function (string $file, string $query, string $attr) use ($dir): array {
            $result = [];
            foreach (self::AREA_DIRS as $areaDir) {
                $path = $dir . '/etc/' . $areaDir . $file;
                if (!is_file($path) || ($xpath = $this->xpath((string) file_get_contents($path))) === null) {
                    continue;
                }
                foreach ($xpath->query($query) as $node) {
                    $result[] = $node instanceof \DOMElement ? $node->getAttribute($attr) : trim($node->nodeValue);
                }
            }
            return array_values(array_unique(array_filter($result)));
        };
        $out['plugins'] = $count('di.xml', '//type/plugin');
        $out['preferences'] = $count('di.xml', '//preference');
        $out['virtual_types'] = $count('di.xml', '//virtualType');
        $out['observers'] = $count('events.xml', '//event/observer');
        $out['routes'] = $names('routes.xml', '//route', 'frontName');
        $out['cron_jobs'] = $names('crontab.xml', '//job', 'name');
        $out['tables'] = $names('db_schema.xml', '/schema/table', 'name');
        $out['webapi_routes'] = $count('webapi.xml', '//route');
        $out['commands'] = $names('di.xml', "//type[@name='Magento\\Framework\\Console\\CommandListInterface']/arguments/argument[@name='commands']/item", 'name');
        $out['indexers'] = $names('indexer.xml', '//indexer', 'id');
        $out['consumers'] = $names('queue_consumer.xml', '//consumer', 'name');
        if (is_file($dir . '/etc/schema.graphqls')) {
            preg_match_all('/^\s*(?:extend\s+)?(?:type|input|interface|enum|union)\s+(\w+)/m', (string) file_get_contents($dir . '/etc/schema.graphqls'), $m);
            $out['graphql_types'] = count(array_unique($m[1]));
        }
        $controllers = is_dir($dir . '/Controller') ? count(iterator_to_array(new \RegexIterator(
            new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir . '/Controller', \FilesystemIterator::SKIP_DOTS)),
            '/\.php$/'
        ))) : 0;
        if ($controllers > 0) {
            $out['controller_files'] = $controllers;
        }
        return array_filter($out, static fn ($v) => $v !== [] && $v !== 0);
    }
}
