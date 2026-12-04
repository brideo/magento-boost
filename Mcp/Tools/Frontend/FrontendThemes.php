<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Mcp\Tools\Frontend;

use UpturnStudio\Boost\Mcp\Tool;
use UpturnStudio\Boost\Mcp\ToolContext;
use UpturnStudio\Boost\Support\Project;

/**
 * UpturnStudio_Boost
 *
 * Frontend themes, their parent chains and frontend family (hyva/luma/breeze/custom), and which
 * theme each store view actually uses - resolved from design/theme/theme_id in core_config_data
 * with store > website > default precedence (what DesignInterface::getConfigurationDesignTheme
 * returns). Reads theme.xml/registration.php files and the database directly: no bootstrap.
 */
class FrontendThemes extends Tool
{
    public function name(): string
    {
        return 'frontend-themes';
    }

    public function description(): string
    {
        return 'List frontend themes with their parent chain, directory, frontend family (hyva | luma | breeze | custom) and the store views each one is active on (design/theme/theme_id with store > website > default precedence), plus Hyvä / Hyvä Checkout / Breeze versions. Call this before editing any theme file to know which theme renders which store view and whether it is editable in place (not under vendor/).';
    }

    public function properties(): array
    {
        return [
            'area' => ['type' => 'string', 'enum' => ['frontend', 'adminhtml'], 'description' => 'Theme area (default frontend).'],
        ];
    }

    public function handle(array $arguments, ToolContext $context): string|array
    {
        $project = $context->project;
        $area = $this->string($arguments, 'area', 'frontend');
        $warnings = [];

        $themes = [];
        foreach ($project->themes() as $key => $theme) {
            if ($theme['area'] !== $area) {
                continue;
            }
            $dir = $this->relative($project, $theme['path']);
            $themes[$theme['code']] = [
                'code' => $theme['code'],
                'id' => null,
                'parent_chain' => array_slice($theme['chain'], 1),
                'family' => $theme['family'],
                'path' => $dir,
                'editable_in_place' => !str_starts_with($dir, 'vendor/'),
                'registered' => false,
                'store_views' => [],
            ];
        }

        $storeViews = [];
        try {
            $db = $context->database();
            $rows = $db->select('SELECT theme_id, code, area FROM ' . $db->table('theme') . ' WHERE area = ?', [$area]);
            $byId = [];
            foreach ($rows as $row) {
                $code = (string) $row['code'];
                $byId[(int) $row['theme_id']] = $code;
                $themes[$code] ??= ['code' => $code, 'id' => null, 'parent_chain' => [], 'family' => Project::themeFamily([$code]),
                    'path' => null, 'editable_in_place' => false, 'registered' => false, 'store_views' => []];
                $themes[$code]['id'] = (int) $row['theme_id'];
                $themes[$code]['registered'] = true;
                if ($themes[$code]['path'] === null) {
                    $warnings[] = "Theme {$code} is in the database but its files were not found (physically removed?).";
                }
            }
            if ($area === 'frontend') {
                $storeViews = $this->storeViews($db, $byId, $themes);
            }
        } catch (\Throwable $e) {
            $warnings[] = 'Database not available, store view assignment unknown: ' . $e->getMessage();
        }

        foreach ($themes as $code => $theme) {
            if (!$theme['registered']) {
                $warnings[] = "Theme {$code} exists on disk but is not registered yet: run setup:upgrade.";
            }
        }

        $result = [
            'themes' => array_values($themes),
            'store_views' => $storeViews,
            'stack' => (object) array_filter([
                'hyva' => $project->hyvaVersion(),
                'hyva_checkout' => $project->packageVersion('hyva-themes/magento2-hyva-checkout'),
                'hyva_luma_checkout' => $project->packageVersion('hyva-themes/magento2-luma-checkout'),
                'breeze' => $project->packageVersion('swissup/module-breeze'),
            ]),
            'mode' => $project->mode(),
        ];
        if ($warnings !== []) {
            $result['warnings'] = $warnings;
        }
        return $result;
    }

    /**
     * @param array<int, string> $byId
     */
    private function storeViews(\UpturnStudio\Boost\Support\Database $db, array $byId, array &$themes): array
    {
        $config = ['default' => [], 'websites' => [], 'stores' => []];
        foreach ($db->select('SELECT scope, scope_id, value FROM ' . $db->table('core_config_data') . " WHERE path = 'design/theme/theme_id'") as $row) {
            $config[(string) $row['scope']][(int) $row['scope_id']] = (string) $row['value'];
        }
        $out = [];
        $stores = $db->select('SELECT s.store_id, s.code, s.name, s.website_id, s.is_active, w.code AS website FROM '
            . $db->table('store') . ' s JOIN ' . $db->table('store_website') . ' w ON w.website_id = s.website_id WHERE s.store_id > 0 ORDER BY s.store_id');
        foreach ($stores as $store) {
            $storeId = (int) $store['store_id'];
            $websiteId = (int) $store['website_id'];
            if (isset($config['stores'][$storeId])) {
                [$value, $scope] = [$config['stores'][$storeId], 'stores'];
            } elseif (isset($config['websites'][$websiteId])) {
                [$value, $scope] = [$config['websites'][$websiteId], 'websites'];
            } else {
                [$value, $scope] = [$config['default'][0] ?? null, 'default'];
            }
            $code = $value === null ? null : (is_numeric($value) ? ($byId[(int) $value] ?? "#{$value}") : $value);
            if ($code !== null && isset($themes[$code])) {
                $themes[$code]['store_views'][] = (string) $store['code'];
            }
            $out[] = [
                'store' => (string) $store['code'],
                'website' => (string) $store['website'],
                'active' => (bool) $store['is_active'],
                'theme' => $code,
                'family' => $code !== null && isset($themes[$code]) ? $themes[$code]['family'] : null,
                'configured_at' => $scope,
            ];
        }
        return $out;
    }

    private function relative(Project $project, string $path): string
    {
        $root = rtrim(realpath($project->root()) ?: $project->root(), '/') . '/';
        $path = realpath($path) ?: $path;
        return str_starts_with($path, $root) ? substr($path, strlen($root)) : $path;
    }
}
