<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Mcp\Tools\App;

use UpturnStudio\Boost\Mcp\Tool;
use UpturnStudio\Boost\Mcp\ToolContext;

/**
 * UpturnStudio_Boost
 *
 * The first thing an agent should read: what this Magento is. Built from files + PDO only,
 * so it answers even when the application cannot bootstrap.
 */
class ApplicationInfo extends Tool
{
    public function name(): string
    {
        return 'application-info';
    }

    public function description(): string
    {
        return 'Get an overview of this Magento application: distribution/edition (Magento Open Source, Mage-OS, Adobe Commerce, Cloud, B2B) and versions, PHP, deploy mode, compiled DI state, database/search/cache/session/queue backends, frontend stack (Hyvä/Luma/Breeze themes and the active theme per store view), dev environment, third-party and custom modules, and key composer packages. Use it at the start of a task instead of guessing versions.';
    }

    public function properties(): array
    {
        return [
            'include_modules' => ['type' => 'string', 'enum' => ['custom', 'all', 'none'], 'description' => '"custom" (default): non-Magento modules only; "all": every module with enabled flag; "none".'],
        ];
    }

    public function handle(array $arguments, ToolContext $context): string|array
    {
        $p = $context->project;
        $env = $p->environment();
        $info = [
            'distribution' => $p->editionLabel(),
            'magento_version' => $p->magentoVersion(),
        ];
        if ($p->isMageOs()) {
            $info['mage_os_version'] = $p->mageOsVersion();
        }
        if ($p->isAdobeCommerce()) {
            $info['b2b'] = $p->hasB2B() ? ($p->packageVersion('magento/extension-b2b') ?? 'enabled') : false;
            $info['cloud'] = $p->isCloud();
        }
        $info += [
            'php_version' => PHP_VERSION,
            'mode' => $p->mode(),
            'compiled_di' => is_file($p->path('generated/metadata/global.php'))
                ? 'yes (generated/metadata exists: DI config is read from compiled files; run setup:di:compile after di.xml changes)'
                : 'no (runtime DI)',
            'environment' => $env->label(),
            'commands' => [
                'magento' => $env->magentoCommand(),
                'composer' => $env->composerCommand(),
            ],
        ];

        // Backends -----------------------------------------------------------------------
        $cache = [];
        foreach ((array) $p->envValue('cache/frontend', []) as $name => $frontend) {
            $backend = (string) ($frontend['backend'] ?? 'file');
            $cache[$name] = str_contains($backend, 'Redis') || $backend === 'redis' ? 'redis' : (str_contains(strtolower($backend), 'valkey') ? 'valkey' : $backend);
        }
        $info['backends'] = [
            'database' => null,
            'search_engine' => null,
            'cache' => $cache ?: ['default' => 'file'],
            'full_page_cache' => null,
            'session' => (string) $p->envValue('session/save', 'files'),
            'queue' => $p->envValue('queue/amqp/host') !== null ? 'amqp (' . $p->envValue('queue/amqp/host') . ')' : ($p->envValue('queue/consumers_wait_for_messages') !== null ? 'mysql' : 'mysql (default)'),
            'varnish_hosts' => $p->envValue('http_cache_hosts') !== null ? count((array) $p->envValue('http_cache_hosts')) : 0,
        ];

        $db = null;
        try {
            $db = $context->database();
            $info['backends']['database'] = $db->select('SELECT VERSION() AS v')[0]['v'] ?? null;
            $config = $db->select(
                'SELECT path, scope, scope_id, value FROM ' . $db->table('core_config_data')
                . " WHERE path IN ('catalog/search/engine','system/full_page_cache/caching_application','design/theme/theme_id','web/secure/base_url','opensearch_server_hostname','catalog/search/opensearch_server_hostname','catalog/search/opensearch_server_port')"
            );
            $byPath = [];
            foreach ($config as $row) {
                $byPath[$row['path']][] = $row;
            }
            $engine = $p->searchEngine() ?? ($byPath['catalog/search/engine'][0]['value'] ?? 'opensearch');
            $host = $p->envValue('system/default/catalog/search/opensearch_server_hostname') ?? ($byPath['catalog/search/opensearch_server_hostname'][0]['value'] ?? null);
            $port = $p->envValue('system/default/catalog/search/opensearch_server_port') ?? ($byPath['catalog/search/opensearch_server_port'][0]['value'] ?? null);
            $info['backends']['search_engine'] = $engine . ($host ? " ({$host}" . ($port ? ":{$port}" : '') . ')' : '');
            $fpc = (string) ($byPath['system/full_page_cache/caching_application'][0]['value'] ?? '1');
            $info['backends']['full_page_cache'] = $fpc === '2' ? 'varnish' : 'built-in';
            $info['frontend'] = $this->frontend($context, $db);
        } catch (\Throwable $e) {
            $info['backends']['database'] = 'unreachable: ' . $e->getMessage();
            $info['frontend'] = $this->frontend($context, null);
        }

        // Modules ------------------------------------------------------------------------
        $mode = $this->string($arguments, 'include_modules', 'custom');
        $modules = $p->modules();
        $info['modules'] = [
            'enabled' => count(array_filter($modules, static fn ($v) => (int) $v === 1)),
            'disabled' => count(array_filter($modules, static fn ($v) => (int) $v === 0)),
        ];
        if ($mode === 'all') {
            $info['modules']['list'] = $modules;
        } elseif ($mode === 'custom') {
            $custom = [];
            foreach ($modules as $name => $enabled) {
                if (!str_starts_with($name, 'Magento_') && !str_starts_with($name, 'MageOS_') && !str_starts_with($name, 'PayPal_')) {
                    $custom[$name] = (int) $enabled === 1 ? 'enabled' : 'disabled';
                }
            }
            $info['modules']['custom_and_third_party'] = $custom;
        }

        // Packages -----------------------------------------------------------------------
        $notable = [];
        foreach ($p->packages() as $name => $package) {
            if ($package['direct'] && !str_starts_with($name, 'mage-os/module-') && !str_starts_with($name, 'magento/module-')
                && !str_contains($name, 'sample-data') && !str_starts_with($name, 'mage-os/language-')
            ) {
                $notable[$name] = $package['version'] . ($package['dev'] ? ' (dev)' : '');
            }
        }
        ksort($notable);
        $info['direct_composer_packages'] = $notable;

        $tools = [];
        foreach (['phpunit', 'phpcs', 'phpstan', 'rector', 'php-cs-fixer', 'n98-magerun2', 'mftf'] as $bin) {
            if ($p->hasBinary($bin)) {
                $tools[] = $bin;
            }
        }
        $info['dev_tools'] = $tools;
        return $info;
    }

    private function frontend(ToolContext $context, ?\UpturnStudio\Boost\Support\Database $db): array
    {
        $p = $context->project;
        $themes = [];
        foreach ($p->themes() as $theme) {
            if ($theme['area'] === 'frontend') {
                $themes[$theme['code']] = ['family' => $theme['family'], 'chain' => implode(' > ', $theme['chain'])];
            }
        }
        $frontend = [
            'stack' => array_values(array_filter([
                $p->usesHyva() ? 'hyva ' . ($p->hyvaVersion() ?? '') : null,
                $p->usesHyvaCheckout() ? 'hyva-checkout' : null,
                $p->usesBreeze() ? 'breeze' : null,
                $p->usesLuma() ? 'luma' : null,
            ])),
            'themes' => $themes,
        ];
        if ($db !== null) {
            try {
                $rows = $db->select(
                    'SELECT s.code AS store, t.theme_path AS theme, c.scope, c.scope_id FROM ' . $db->table('core_config_data') . ' c'
                    . ' JOIN ' . $db->table('theme') . ' t ON t.theme_id = c.value'
                    . ' LEFT JOIN ' . $db->table('store') . " s ON c.scope = 'stores' AND s.store_id = c.scope_id"
                    . " WHERE c.path = 'design/theme/theme_id'"
                );
                $active = [];
                foreach ($rows as $row) {
                    $scope = $row['scope'] === 'default' ? 'default' : ($row['scope'] . ':' . ($row['store'] ?? $row['scope_id']));
                    $active[$scope] = $row['theme'];
                }
                $frontend['active_theme'] = $active ?: ['default' => 'Magento/luma (no design config row)'];
            } catch (\Throwable) {
            }
        }
        return $frontend;
    }
}
