<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Mcp\Tools\Frontend;

use Magento\Framework\Component\ComponentRegistrar;
use UpturnStudio\Boost\Mcp\Tool;
use UpturnStudio\Boost\Mcp\ToolContext;

/**
 * UpturnStudio_Boost
 *
 * "Is this extension Hyvä-ready?" For every enabled non-core module with a storefront surface
 * (layout, templates, RequireJS, Knockout), report whether a compat module is registered for it
 * with Hyva\CompatModuleFallback\Model\CompatModuleRegistry (parsed from etc/frontend/di.xml),
 * whether it ships Hyvä support itself (hyva_* layout handles, view/frontend/tailwind), and how
 * much Luma-only JS its templates use. Offered on Hyvä projects, or anywhere with
 * BOOST_HYVA_PLANNING=1 to plan a Luma -> Hyvä migration.
 */
class HyvaCompatCoverage extends Tool
{
    private const LUMA_SIGNALS = '/x-magento-init|data-mage-init|\brequire\s*\(\s*\[|\bdefine\s*\(\s*\[|data-bind\s*=|\$\.widget|jQuery|uiComponent/';
    private const REGISTRY = 'Hyva\\CompatModuleFallback\\Model\\CompatModuleRegistry';

    public function name(): string
    {
        return 'hyva-compat-coverage';
    }

    public function description(): string
    {
        return 'Answer "which installed extensions are not Hyvä-ready?": for each enabled third-party module with storefront layout/templates/RequireJS/Knockout, show whether a Hyvä compatibility module is registered for it (CompatModuleRegistry in etc/frontend/di.xml), whether it ships Hyvä support itself (hyva_* layout handles, tailwind dir), its Luma-only JS usage and a risk level, plus a suggested Hyva_<Vendor><Module> compat module name. Pass "module" for one module in detail.';
    }

    public function properties(): array
    {
        return [
            'module' => ['type' => 'string', 'description' => 'Analyse one module (e.g. Amasty_Faq) and list its files with Luma-only JS.'],
            'include_core' => ['type' => 'boolean', 'description' => 'Include Magento_* / Mage-OS core modules (Hyvä covers core through its theme; default false).'],
            'status' => ['type' => 'string', 'enum' => ['missing', 'covered', 'native', 'layout-only', 'all'], 'description' => 'Filter by status (default all).'],
        ];
    }

    public function shouldRegister(ToolContext $context): bool
    {
        return $context->project->usesHyva() || getenv('BOOST_HYVA_PLANNING') === '1';
    }

    public function handle(array $arguments, ToolContext $context): string|array
    {
        $project = $context->project;
        $context->magento(); // registers app/code modules with ComponentRegistrar
        $registrar = new ComponentRegistrar();
        $root = rtrim(realpath($project->root()) ?: $project->root(), '/') . '/';
        $one = $this->string($arguments, 'module');
        $includeCore = $this->bool($arguments, 'include_core', false);
        $statusFilter = $this->string($arguments, 'status', 'all');

        $enabled = $project->enabledModules();
        $paths = [];
        foreach ($enabled as $module) {
            $path = $registrar->getPath(ComponentRegistrar::MODULE, $module);
            if ($path !== null) {
                $paths[$module] = realpath($path) ?: $path;
            }
        }

        // original module => compat modules registered for it
        $compat = [];
        foreach ($paths as $module => $path) {
            $di = $path . '/etc/frontend/di.xml';
            if (!is_file($di) || !str_contains((string) file_get_contents($di), 'CompatModuleRegistry')) {
                continue;
            }
            $xml = @simplexml_load_file($di);
            if ($xml === false) {
                continue;
            }
            foreach ($xml->xpath('//type[@name="' . self::REGISTRY . '"]//argument[@name="compatModules"]/item') ?: [] as $item) {
                $original = $compatName = null;
                foreach ($item->item as $field) {
                    if ((string) $field['name'] === 'original_module') {
                        $original = trim((string) $field);
                    } elseif ((string) $field['name'] === 'compat_module') {
                        $compatName = trim((string) $field);
                    }
                }
                if ($original && $compatName) {
                    $compat[$original][] = $compatName . ($project->moduleEnabled($compatName) ? '' : ' (disabled)');
                }
            }
        }

        $tailwindRegistered = [];
        $hyvaThemesJson = $project->path('app/etc/hyva-themes.json');
        if (is_file($hyvaThemesJson)) {
            $json = (array) json_decode((string) file_get_contents($hyvaThemesJson), true);
            foreach ((array) ($json['extensions'] ?? $json) as $entry) {
                if (is_array($entry) && isset($entry['src'])) {
                    $tailwindRegistered[] = trim((string) $entry['src'], '/');
                }
            }
        }

        $rows = [];
        $summary = ['with_frontend' => 0, 'covered' => 0, 'native' => 0, 'layout-only' => 0, 'missing' => 0];
        foreach ($paths as $module => $path) {
            if ($one !== null && strcasecmp($module, $one) !== 0) {
                continue;
            }
            $isCore = str_starts_with($module, 'Magento_') || str_starts_with($module, 'MageOS_') || str_starts_with($module, 'Hyva_')
                || str_starts_with($module, 'PayPal_Braintree') || str_starts_with($module, 'UpturnStudio_Boost');
            if ($isCore && !$includeCore && $one === null) {
                continue;
            }
            $scan = $this->scan($path, $one !== null);
            if ($scan['layout'] + $scan['templates'] + $scan['js'] + $scan['knockout'] === 0 && !$scan['requirejs']) {
                if ($one !== null) {
                    return ['module' => $module, 'status' => 'no-frontend', 'path' => $this->rel($root, $path)];
                }
                continue;
            }
            $summary['with_frontend']++;
            if (isset($compat[$module])) {
                $status = 'covered';
            } elseif ($scan['hyva_native']) {
                $status = 'native';
            } elseif ($scan['templates'] === 0 && $scan['js'] === 0 && !$scan['requirejs']) {
                $status = 'layout-only';
            } else {
                $status = 'missing';
            }
            $summary[$status]++;
            if ($statusFilter !== 'all' && $statusFilter !== $status) {
                continue;
            }
            $risk = match (true) {
                $status !== 'missing' => 'none',
                $scan['knockout'] > 0 || $scan['luma_signals'] > 5 => 'high',
                $scan['luma_signals'] > 0 || $scan['js'] > 0 => 'medium',
                default => 'low',
            };
            [$vendor, $name] = explode('_', $module, 2) + [1 => ''];
            $relPath = $this->rel($root, $path);
            $row = array_filter([
                'module' => $module,
                'status' => $status,
                'risk' => $risk,
                'path' => $relPath,
                'frontend' => array_intersect_key($scan, array_flip(['layout', 'templates', 'requirejs', 'js', 'knockout', 'luma_signals'])),
                'compat_modules' => $compat[$module] ?? null,
                'suggested_compat_module' => $status === 'missing' && !$isCore ? 'Hyva_' . $vendor . $name : null,
                'note' => $isCore ? 'Core module: the Hyvä theme / hyva-themes core compat packages cover it; check the Hyvä default theme templates.' : null,
                'tailwind_registered' => $status === 'covered' || $status === 'native' ? $this->registered($tailwindRegistered, $relPath) : null,
                'files_with_luma_js' => $scan['files'] ?? null,
            ], static fn ($v) => $v !== null);
            $rows[] = $row;
        }

        $order = ['high' => 0, 'medium' => 1, 'low' => 2, 'none' => 3];
        usort($rows, static fn ($a, $b) => [$order[$a['risk']], $a['module']] <=> [$order[$b['risk']], $b['module']]);

        if ($one !== null && $rows === []) {
            return "Module {$one} is not enabled or not found.";
        }
        $result = ['hyva_installed' => $project->usesHyva(), 'summary' => $summary, 'modules' => $rows];
        if (!$project->usesHyva()) {
            $result['note'] = 'Hyvä is not installed: this is a migration planning view.';
        }
        if (!is_file($hyvaThemesJson) && $project->usesHyva()) {
            $result['note'] = 'app/etc/hyva-themes.json missing: run hyva:config:generate so module Tailwind sources are included in theme builds.';
        }
        return $result;
    }

    /** @return array<string, mixed> */
    private function scan(string $path, bool $listFiles): array
    {
        $out = ['layout' => 0, 'templates' => 0, 'requirejs' => false, 'js' => 0, 'knockout' => 0, 'luma_signals' => 0, 'hyva_native' => false];
        $files = [];
        foreach (['view/frontend', 'view/base'] as $area) {
            $dir = $path . '/' . $area;
            if (!is_dir($dir)) {
                continue;
            }
            if (is_file($dir . '/requirejs-config.js')) {
                $out['requirejs'] = true;
            }
            if (is_dir($dir . '/tailwind')) {
                $out['hyva_native'] = true;
            }
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                $relative = substr($file->getPathname(), strlen($dir) + 1);
                $ext = $file->getExtension();
                if (str_starts_with($relative, 'layout/') && $ext === 'xml') {
                    $out['layout']++;
                    if (str_starts_with($file->getFilename(), 'hyva_')) {
                        $out['hyva_native'] = true;
                    }
                } elseif (str_starts_with($relative, 'templates/') && $ext === 'phtml') {
                    $out['templates']++;
                    $hits = preg_match_all(self::LUMA_SIGNALS, (string) file_get_contents($file->getPathname()));
                    if ($hits) {
                        $out['luma_signals'] += $hits;
                        $files[] = $area . '/' . $relative . " ({$hits})";
                    }
                } elseif (str_starts_with($relative, 'web/template/') && $ext === 'html') {
                    $out['knockout']++;
                } elseif (str_starts_with($relative, 'web/') && $ext === 'js') {
                    $out['js']++;
                }
            }
        }
        if ($listFiles) {
            $out['files'] = array_slice($files, 0, 100);
        }
        return $out;
    }

    private function registered(array $sources, string $relPath): bool
    {
        foreach ($sources as $src) {
            if (str_starts_with($relPath, $src) || str_starts_with($src, $relPath)) {
                return true;
            }
        }
        return false;
    }

    private function rel(string $root, string $path): string
    {
        return str_starts_with($path, $root) ? substr($path, strlen($root)) : $path;
    }
}
