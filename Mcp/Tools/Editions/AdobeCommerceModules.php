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
 * Adobe Commerce-only modules grouped by origin, worked out from composer.lock: packages
 * required by magento/product-enterprise-edition but not by magento/product-community-edition
 * ("ee"), by magento/extension-b2b ("b2b"), by the SaaS service metapackages ("saas") and the
 * out-of-process packages ("out-of-process"). Also scans app/code di.xml for preferences and
 * plugins that target those modules' classes.
 *
 * Verify on a real Adobe Commerce install: the metapackage names below
 * (magento/extension-b2b, magento/live-search, magento/catalog-service,
 * magento/product-recommendations, magento/payment-services, magento/services-connector,
 * magento/saas-export, magento/commerce-backend-sdk) and that EE modules are required directly
 * by product-enterprise-edition rather than via an intermediate metapackage (the tool follows
 * one level of nested metapackages to cover that case).
 */
class AdobeCommerceModules extends EditionTool
{
    private const GROUPS = [
        'b2b' => ['magento/extension-b2b'],
        'saas' => ['magento/services-connector', 'magento/services-id', 'magento/saas-export', 'magento/live-search', 'magento/catalog-service', 'magento/product-recommendations', 'magento/payment-services', 'magento/module-data-exporter'],
        'out-of-process' => ['magento/commerce-eventing', 'magento/commerce-webhooks', 'magento/commerce-backend-sdk', 'magento/out-of-process-extensibility'],
    ];

    public function name(): string
    {
        return 'adobe-commerce-modules';
    }

    public function description(): string
    {
        return 'List the Adobe Commerce-only modules in this project (EE features such as Staging, Customer Segments, Reward Points, Gift Cards, RMA; B2B; SaaS services; I/O Events/webhooks), grouped, with package version and enabled state, '
            . 'plus app/code preferences/plugins that target them. Use before building a feature (it may already exist in an Adobe module) and before customising Adobe code (extend via plugins, never edit or replace core Adobe modules).';
    }

    public function properties(): array
    {
        return [
            'group' => ['type' => 'string', 'enum' => ['all', 'ee', 'b2b', 'saas', 'out-of-process'], 'description' => 'Which group to list (default all).'],
            'disabled' => ['type' => 'boolean', 'description' => 'Also list installed but disabled modules (default true).'],
        ];
    }

    public function shouldRegister(ToolContext $context): bool
    {
        return $context->project->isAdobeCommerce();
    }

    public function handle(array $arguments, ToolContext $context): string|array
    {
        $project = $context->project;
        $lock = $this->lockPackages($project);
        $groupFilter = $this->string($arguments, 'group', 'all');
        $withDisabled = $this->bool($arguments, 'disabled', true);

        $ce = $this->requiredBy($lock, ['magento/product-community-edition']);
        $sets = ['ee' => array_diff($this->requiredBy($lock, ['magento/product-enterprise-edition']), $ce)];
        foreach (self::GROUPS as $group => $roots) {
            $sets[$group] = $this->requiredBy($lock, $roots);
            foreach ($roots as $root) {
                if (isset($lock[$root])) {
                    $sets[$group][] = $root;
                }
            }
        }
        // A module in B2B/SaaS is not also reported as EE.
        $sets['ee'] = array_diff($sets['ee'], $sets['b2b'], $sets['saas'], $sets['out-of-process']);

        $groups = [];
        $adobeModules = [];
        foreach ($sets as $group => $packages) {
            if ($groupFilter !== 'all' && $groupFilter !== $group) {
                continue;
            }
            $list = [];
            foreach (array_unique($packages) as $package) {
                $type = (string) ($lock[$package]['type'] ?? '');
                if ($type !== 'magento2-module') {
                    continue;
                }
                $module = $this->moduleNameOfPackage($project, $package);
                $enabled = $module !== null && $project->moduleEnabled($module);
                if ($module !== null) {
                    $adobeModules[$module] = true;
                }
                if (!$enabled && !$withDisabled) {
                    continue;
                }
                $list[] = ['module' => $module, 'package' => $package, 'version' => ltrim((string) ($lock[$package]['version'] ?? ''), 'v'), 'enabled' => $enabled];
            }
            usort($list, static fn ($a, $b) => strcmp((string) $a['module'], (string) $b['module']));
            $groups[$group] = ['count' => count($list), 'enabled' => count(array_filter($list, static fn ($m) => $m['enabled'])), 'modules' => $list];
        }

        return [
            'edition' => $project->editionLabel(),
            'magento_version' => $project->magentoVersion(),
            'groups' => $groups,
            'customisations' => $this->customisations($project, array_keys($adobeModules)),
            'note' => 'Extend Adobe modules through plugins, observers, extension attributes and their Api/ interfaces. Never edit vendor/magento or copy Adobe modules into app/code.',
        ];
    }

    /** Direct requirements of the given packages, following nested metapackages one level. @return string[] */
    private function requiredBy(array $lock, array $roots): array
    {
        $found = [];
        foreach ($roots as $root) {
            foreach (array_keys((array) ($lock[$root]['require'] ?? [])) as $dependency) {
                $dependency = strtolower((string) $dependency);
                $found[$dependency] = true;
                if (($lock[$dependency]['type'] ?? '') === 'metapackage') {
                    foreach (array_keys((array) ($lock[$dependency]['require'] ?? [])) as $nested) {
                        $found[strtolower((string) $nested)] = true;
                    }
                }
            }
        }
        return array_keys($found);
    }

    /** app/code di.xml preferences/plugins whose target class lives in an Adobe-only module. */
    private function customisations(\UpturnStudio\Boost\Support\Project $project, array $modules): array
    {
        if ($modules === []) {
            return [];
        }
        $namespaces = [];
        foreach ($modules as $module) {
            $namespaces[] = str_replace('_', '\\', $module) . '\\';
        }
        $found = [];
        foreach (glob($project->path('app/code/*/*/etc/{,*/}di.xml'), GLOB_BRACE) ?: [] as $file) {
            $xml = (string) file_get_contents($file);
            preg_match_all('/<preference\s+for="\\\\?([^"]+)"\s+type="([^"]+)"/', $xml, $prefs, PREG_SET_ORDER);
            preg_match_all('/<type\s+name="\\\\?([^"]+)"\s*>\s*(?:<!--.*?-->\s*)*<plugin\b/s', $xml, $plugins, PREG_SET_ORDER);
            foreach ([['preference', $prefs], ['plugin', $plugins]] as [$kind, $matches]) {
                foreach ($matches as $m) {
                    foreach ($namespaces as $ns) {
                        if (str_starts_with($m[1], $ns)) {
                            $found[] = ['file' => substr($file, strlen($project->root()) + 1), 'type' => $kind, 'target' => $m[1]];
                            break;
                        }
                    }
                }
            }
        }
        return array_slice($found, 0, 50);
    }
}
