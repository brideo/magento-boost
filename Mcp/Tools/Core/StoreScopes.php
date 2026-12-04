<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Mcp\Tools\Core;

use UpturnStudio\Boost\Mcp\ToolContext;
use UpturnStudio\Boost\Support\Project;

/**
 * UpturnStudio_Boost
 *
 * Websites -> store groups -> store views with ids, codes, root category, defaults and the
 * per-store-view base URLs, locale, currency and theme resolved through the config fallback
 * (store view -> website -> default; app/etc/env.php and config.php locks win over
 * core_config_data). PDO only - works even when Magento cannot bootstrap.
 */
class StoreScopes extends CoreTool
{
    private const PATHS = [
        'unsecure_base_url' => 'web/unsecure/base_url',
        'secure_base_url' => 'web/secure/base_url',
        'unsecure_link_url' => 'web/unsecure/base_link_url',
        'secure_link_url' => 'web/secure/base_link_url',
        'use_secure_frontend' => 'web/secure/use_in_frontend',
        'locale' => 'general/locale/code',
        'timezone' => 'general/locale/timezone',
        'base_currency' => 'currency/options/base',
        'default_display_currency' => 'currency/options/default',
        'theme_id' => 'design/theme/theme_id',
    ];

    public function name(): string
    {
        return 'store-scopes';
    }

    public function description(): string
    {
        return 'List Magento websites, store groups and store views with ids, codes, active flag, root category, default store, '
            . 'and per store view the resolved base URLs (secure/unsecure), locale, timezone, currencies and theme. Use it to get the '
            . 'right store_id / website_id / codes for queries, config scopes (config-get) and repositories, and to find the storefront URL.';
    }

    public function handle(array $arguments, ToolContext $context): string|array
    {
        $db = $context->database();
        $websites = $db->select('SELECT website_id, code, name, default_group_id, is_default FROM ' . $db->table('store_website') . ' ORDER BY website_id');
        $groups = $db->select('SELECT group_id, website_id, code, name, root_category_id, default_store_id FROM ' . $db->table('store_group') . ' ORDER BY group_id');
        $stores = $db->select('SELECT store_id, code, website_id, group_id, name, sort_order, is_active FROM ' . $db->table('store') . ' ORDER BY website_id, sort_order, store_id');

        $paths = array_merge(array_values(self::PATHS), ['general/single_store_mode/enabled']);
        $marks = implode(',', array_fill(0, count($paths), '?'));
        $rows = $db->select('SELECT scope, scope_id, path, value FROM ' . $db->table('core_config_data') . " WHERE path IN ({$marks})", $paths);
        $config = [];
        foreach ($rows as $r) {
            $config[$r['scope']][(int) $r['scope_id']][$r['path']] = $r['value'];
        }
        $themes = [];
        try {
            foreach ($db->select('SELECT theme_id, theme_path FROM ' . $db->table('theme') . " WHERE area = 'frontend'") as $t) {
                $themes[(int) $t['theme_id']] = $t['theme_path'];
            }
        } catch (\Throwable) {
        }
        $websiteCodes = array_column($websites, 'code', 'website_id');
        $categoryNames = $this->categoryNames($context, array_column($groups, 'root_category_id'));

        $out = [];
        foreach ($websites as $w) {
            $wid = (int) $w['website_id'];
            $website = [
                'website_id' => $wid,
                'code' => $w['code'],
                'name' => $w['name'],
                'is_default' => (bool) $w['is_default'],
                'groups' => [],
            ];
            foreach ($groups as $g) {
                if ((int) $g['website_id'] !== $wid) {
                    continue;
                }
                $group = [
                    'group_id' => (int) $g['group_id'],
                    'code' => $g['code'],
                    'name' => $g['name'],
                    'root_category' => (int) $g['root_category_id'] . (isset($categoryNames[(int) $g['root_category_id']]) ? ' (' . $categoryNames[(int) $g['root_category_id']] . ')' : ''),
                    'default_store_id' => (int) $g['default_store_id'],
                    'store_views' => [],
                ];
                foreach ($stores as $s) {
                    if ((int) $s['group_id'] !== (int) $g['group_id']) {
                        continue;
                    }
                    $sid = (int) $s['store_id'];
                    $resolved = [];
                    foreach (self::PATHS as $key => $path) {
                        $resolved[$key] = $this->resolve($context, $config, $path, $wid, (string) $w['code'], $sid, (string) $s['code']);
                    }
                    if ($resolved['theme_id'] !== null) {
                        $resolved['theme'] = ($themes[(int) $resolved['theme_id']] ?? '?') . ' (id ' . $resolved['theme_id'] . ')';
                    }
                    unset($resolved['theme_id']);
                    $group['store_views'][] = ['store_id' => $sid, 'code' => $s['code'], 'name' => $s['name'], 'active' => (bool) $s['is_active']]
                        + array_filter($resolved, static fn ($v) => $v !== null);
                }
                $website['groups'][] = $group;
            }
            $out[] = $website;
        }
        $admin = array_values(array_filter($stores, static fn ($s) => (int) $s['store_id'] === 0));
        return [
            'single_store_mode' => $this->resolve($context, $config, 'general/single_store_mode/enabled', 0, '', 0, '') === '1',
            'admin_store' => $admin !== [] ? 'store_id 0 (code "admin", website 0): the default scope for config and EAV values' : null,
            'websites' => array_values(array_filter($out, static fn ($w) => $w['website_id'] !== 0)),
            'admin_url_front_name' => $context->project->envValue('backend/frontName'),
            'note' => 'Values not shown fall back to config.xml defaults. "{{unsecure_base_url}}" placeholders are resolved by Magento at runtime. Website codes: ' . implode(', ', array_filter($websiteCodes, static fn ($c) => $c !== 'admin')),
        ];
    }

    private function resolve(ToolContext $context, array $config, string $path, int $websiteId, string $websiteCode, int $storeId, string $storeCode): ?string
    {
        $levels = [];
        if ($storeCode !== '') {
            $levels[] = ['stores/' . $storeCode, 'stores', $storeId];
        }
        if ($websiteCode !== '') {
            $levels[] = ['websites/' . $websiteCode, 'websites', $websiteId];
        }
        $levels[] = ['default', 'default', 0];
        foreach ($levels as [$key, $scope, $id]) {
            foreach ([$context->project->env(), $context->project->sharedConfig()] as $file) {
                $locked = Project::dig($file, 'system/' . $key . '/' . $path);
                if ($locked !== null && !is_array($locked)) {
                    return (string) $locked;
                }
            }
            if (isset($config[$scope][$id][$path])) {
                return $config[$scope][$id][$path];
            }
        }
        return null;
    }

    /** @param array<int|string> $ids */
    private function categoryNames(ToolContext $context, array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ($ids === []) {
            return [];
        }
        try {
            $db = $context->database();
            $link = $this->hasColumn($context, 'catalog_category_entity', 'row_id') ? 'row_id' : 'entity_id';
            $marks = implode(',', array_fill(0, count($ids), '?'));
            $rows = $db->select(
                'SELECT e.entity_id, v.value FROM ' . $db->table('catalog_category_entity') . ' e'
                . ' JOIN ' . $db->table('catalog_category_entity_varchar') . " v ON v.{$link} = e.{$link} AND v.store_id = 0"
                . ' JOIN ' . $db->table('eav_attribute') . " a ON a.attribute_id = v.attribute_id AND a.attribute_code = 'name'"
                . " AND a.entity_type_id = (SELECT entity_type_id FROM " . $db->table('eav_entity_type') . " WHERE entity_type_code = 'catalog_category')"
                . " WHERE e.entity_id IN ({$marks})",
                $ids
            );
            return array_column($rows, 'value', 'entity_id');
        } catch (\Throwable) {
            return [];
        }
    }

    private function hasColumn(ToolContext $context, string $table, string $column): bool
    {
        $db = $context->database();
        return $db->select('SHOW COLUMNS FROM ' . $db->table($table) . ' LIKE ?', [$column]) !== [];
    }
}
