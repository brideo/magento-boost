<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Mcp\Tools\Editions;

use UpturnStudio\Boost\Mcp\ToolContext;

/**
 * UpturnStudio_Boost
 *
 * Mage-OS distribution facts, read from composer.lock/composer.json/config.php (no bootstrap):
 * distro vs upstream Magento version (metapackage extra.magento_version), Mage-OS-only modules
 * (mage-os/* packages with no "replace" of a magento/* package), version consistency of the
 * mage-os/* core packages, accidental magento/* core packages, and optionally the newer
 * releases listed on repo.mage-os.org (public JSON, nothing about the project is sent).
 */
class MageOsInfo extends EditionTool
{
    private const REPO_URL = 'https://repo.mage-os.org/p2/mage-os/product-community-edition.json';
    private const METAPACKAGES = ['mage-os/product-community-edition', 'mage-os/product-minimal-edition'];

    public function name(): string
    {
        return 'mage-os-info';
    }

    public function description(): string
    {
        return 'Mage-OS distribution details: Mage-OS version and the upstream Magento Open Source version it is based on, Mage-OS-only modules (MageOS_*) with enabled state, '
            . 'mage-os/* packages and the magento/* packages they replace, version mismatches, mixed-in magento/* core packages, the root update plugin, and (check_updates) newer Mage-OS releases with their upstream base and PHP constraint. '
            . 'Use before upgrading Mage-OS, before adding composer requirements, or when deciding whether a feature (RMA, admin activity log, AI translation...) already exists in Mage-OS.';
    }

    public function properties(): array
    {
        return [
            'check_updates' => ['type' => 'boolean', 'description' => 'Fetch the release list from repo.mage-os.org (network, ~1s). Default false.'],
            'include_replaced' => ['type' => 'boolean', 'description' => 'List every mage-os/* package with the magento/* package and version it replaces. Default false (counts only).'],
        ];
    }

    public function shouldRegister(ToolContext $context): bool
    {
        return $context->project->isMageOs();
    }

    public function handle(array $arguments, ToolContext $context): string|array
    {
        $project = $context->project;
        $lock = $this->lockPackages($project);

        $meta = null;
        foreach (self::METAPACKAGES as $name) {
            if (isset($lock[$name])) {
                $meta = $lock[$name];
                break;
            }
        }
        $distroVersion = $meta !== null ? ltrim((string) $meta['version'], 'v') : $project->mageOsVersion();

        $onlyMageOs = [];
        $replaced = [];
        $coreVersions = [];
        $mixed = [];
        foreach ($lock as $name => $package) {
            if (str_starts_with($name, 'magento/') && preg_match('#^magento/(framework|module-|product-|magento2-base|theme-|language-)#', $name)) {
                $mixed[] = $name . ' ' . ($package['version'] ?? '');
            }
            if (!str_starts_with($name, 'mage-os/')) {
                continue;
            }
            $version = ltrim((string) ($package['version'] ?? ''), 'v');
            $replaces = array_filter(array_keys((array) ($package['replace'] ?? [])), static fn ($r) => str_starts_with((string) $r, 'magento/'));
            if ($replaces !== []) {
                $coreVersions[$version] = ($coreVersions[$version] ?? 0) + 1;
                foreach ($replaces as $r) {
                    $replaced[] = ['package' => $name, 'replaces' => $r, 'upstream_version' => (string) $package['replace'][$r], 'version' => $version];
                }
                continue;
            }
            $type = (string) ($package['type'] ?? '');
            if (!in_array($type, ['magento2-module', 'magento2-theme'], true)) {
                continue;
            }
            $module = $this->moduleNameOfPackage($project, $name);
            $onlyMageOs[] = [
                'package' => $name,
                'version' => $version,
                'module' => $module ?? ($type === 'magento2-theme' ? '(theme)' : null),
                'enabled' => $module !== null ? $project->moduleEnabled($module) : null,
                'description' => mb_substr((string) ($package['description'] ?? ''), 0, 100),
            ];
        }
        arsort($coreVersions);

        $warnings = [];
        if (count($coreVersions) > 1) {
            $warnings[] = 'mage-os/* core packages are on different versions (' . implode(', ', array_map(static fn ($v, $n) => "{$v}: {$n}", array_keys($coreVersions), $coreVersions)) . '); keep them all on the metapackage version.';
        }
        if ($mixed !== []) {
            $warnings[] = 'magento/* core packages are installed next to Mage-OS (' . implode(', ', array_slice($mixed, 0, 5)) . '); remove them and require the mage-os/* equivalent.';
        }
        foreach ((array) ($project->composerJson()['require'] ?? []) as $name => $constraint) {
            if (preg_match('#^magento/(product-|framework$|module-)#', (string) $name)) {
                $warnings[] = "composer.json requires {$name}; on Mage-OS require the mage-os/* package (or nothing - mage-os/* replaces it).";
            }
        }

        $repositories = [];
        foreach ((array) ($project->composerJson()['repositories'] ?? []) as $repo) {
            if (is_array($repo) && isset($repo['url'])) {
                $repositories[] = (string) $repo['url'];
            }
        }
        if (!array_filter($repositories, static fn ($u) => str_contains($u, 'repo.mage-os.org'))) {
            $warnings[] = 'composer.json has no https://repo.mage-os.org/ repository.';
        }

        $result = [
            'distribution' => 'Mage-OS',
            'version' => $distroVersion,
            'metapackage' => $meta['name'] ?? null,
            'magento_version' => is_array($meta) ? ($meta['extra']['magento_version'] ?? null) : $project->magentoVersion(),
            'php' => PHP_VERSION,
            'php_required' => is_array($meta) ? ($meta['require']['php'] ?? null) : null,
            'mage_os_only' => $onlyMageOs,
            'replaced_packages' => count($replaced),
            'core_package_versions' => $coreVersions,
            'repositories' => $repositories,
            'root_update_plugin' => $project->packageVersion('mage-os/composer-root-update-plugin'),
            'upgrade_command' => $context->project->environment()->composerCommand('require-commerce ' . ($meta['name'] ?? 'mage-os/product-community-edition') . ' <version> --no-update'),
            'warnings' => $warnings,
        ];
        if ($this->bool($arguments, 'include_replaced')) {
            $result['replaced'] = $replaced;
        }
        if ($this->bool($arguments, 'check_updates')) {
            $result['available_upgrades'] = $this->upgrades((string) $distroVersion, (string) ($meta['name'] ?? self::METAPACKAGES[0]));
        }
        return $result;
    }

    private function upgrades(string $current, string $metapackage): array|string
    {
        $url = $metapackage === self::METAPACKAGES[0] ? self::REPO_URL : 'https://repo.mage-os.org/p2/' . $metapackage . '.json';
        $context = stream_context_create(['http' => ['timeout' => 6, 'header' => "User-Agent: magento-boost\r\n", 'ignore_errors' => true]]);
        $body = @file_get_contents($url, false, $context);
        $data = is_string($body) ? json_decode($body, true) : null;
        $versions = $data['packages'][$metapackage] ?? null;
        if (!is_array($versions)) {
            return 'Could not read ' . $url . ' (offline or repository unavailable).';
        }
        $newer = [];
        foreach ($versions as $entry) {
            $version = ltrim((string) ($entry['version'] ?? ''), 'v');
            if ($version === '' || !preg_match('/^\d+\.\d+\.\d+$/', $version) || version_compare($version, $current, '<=')) {
                continue;
            }
            $newer[] = [
                'version' => $version,
                'magento_version' => $entry['extra']['magento_version'] ?? null,
                'php' => $entry['require']['php'] ?? null,
                'release_notes' => 'https://github.com/mage-os/mageos-magento2/releases/tag/' . $version,
            ];
        }
        usort($newer, static fn ($a, $b) => version_compare($a['version'], $b['version']));
        return $newer === [] ? 'Already on the newest Mage-OS release.' : $newer;
    }
}
