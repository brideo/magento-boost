<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Mcp\Tools\Frontend;

use UpturnStudio\Boost\Mcp\Tool;
use UpturnStudio\Boost\Mcp\ToolContext;
use UpturnStudio\Boost\Support\ToolException;

/**
 * UpturnStudio_Boost
 *
 * How to build a theme's CSS/JS: for Hyvä the web/tailwind package (Tailwind major, config
 * files, npm scripts, Node requirement, node_modules, staleness of web/css/styles.css,
 * app/etc/hyva-themes.json); for Luma/Blank the LESS entry points, grunt setup and static
 * content state. Returns the exact commands for this environment; never runs them.
 * Filesystem only, no bootstrap.
 */
class FrontendBuildInfo extends Tool
{
    public function name(): string
    {
        return 'frontend-build-info';
    }

    public function description(): string
    {
        return 'Show how to build the CSS/JS of frontend themes and the exact commands for this environment (not run): Hyvä - web/tailwind dir, Tailwind major version, config files (hyva.config.json / tailwind.config.js), npm scripts, required Node, whether node_modules exists and web/css/styles.css is stale versus templates; Luma - LESS overrides, grunt setup, pub/static deploy state. Use after changing templates/classes/LESS, when styles do not show up, or before running npm/static-content commands.';
    }

    public function properties(): array
    {
        return [
            'theme' => ['type' => 'string', 'description' => 'Theme code (e.g. Acme/default). Default: every app/design frontend theme, or the core/vendor themes when there are none.'],
        ];
    }

    public function handle(array $arguments, ToolContext $context): string|array
    {
        $project = $context->project;
        $env = $project->environment();
        $root = rtrim(realpath($project->root()) ?: $project->root(), '/') . '/';
        $themeArg = $this->string($arguments, 'theme');

        $themes = array_filter($project->themes(), static fn ($t) => $t['area'] === 'frontend');
        if ($themeArg !== null) {
            $themes = array_filter($themes, static fn ($t) => strcasecmp($t['code'], $themeArg) === 0);
            if ($themes === []) {
                throw new ToolException("Frontend theme {$themeArg} not found on disk. Use frontend-themes to list themes.");
            }
        } else {
            $local = array_filter($themes, fn ($t) => str_starts_with($this->rel($root, $t['path']), 'app/design/'));
            $themes = $local !== [] ? $local : $themes;
        }

        $out = [];
        foreach ($themes as $theme) {
            $dir = realpath($theme['path']) ?: $theme['path'];
            $rel = $this->rel($root, $dir);
            $info = ['theme' => $theme['code'], 'family' => $theme['family'], 'path' => $rel, 'parent_chain' => array_slice($theme['chain'], 1)];
            if (str_starts_with($rel, 'vendor/')) {
                $info['note'] = 'Vendor theme: do not build or edit in place; create a child theme.';
            }
            $tailwind = $dir . '/web/tailwind';
            if (is_file($tailwind . '/package.json')) {
                $info['tailwind'] = $this->tailwind($tailwind, $dir, $rel);
                $info['commands'] = [
                    $env->magentoCommand('hyva:config:generate') . '   # after installing/enabling modules with Tailwind sources',
                    "cd {$rel}/web/tailwind && npm ci",
                    'npm run build   # production CSS -> ../css/styles.css',
                    'npm run watch   # rebuild while developing',
                    $env->magentoCommand('cache:clean full_page block_html'),
                ];
            } elseif (is_dir($dir . '/web/css/source') || in_array($theme['family'], ['luma', 'breeze'], true)) {
                $info['less'] = $this->less($dir, $theme['code'], $project);
                $locale = 'en_US';
                $info['commands'] = [
                    "rm -rf pub/static/frontend/{$theme['code']} var/view_preprocessed/pub/static/frontend/{$theme['code']}   # stale static files",
                    $env->magentoCommand("setup:static-content:deploy -f {$locale} --theme {$theme['code']}") . '   # production / when symlinks are not used',
                    $env->magentoCommand("dev:source-theme:deploy --theme {$theme['code']} --locale {$locale} css/styles-m css/styles-l") . ' && npx grunt watch   # client-side LESS workflow',
                    $env->magentoCommand('cache:clean full_page block_html layout'),
                ];
            }
            $static = $project->path('pub/static/frontend/' . $theme['code']);
            $info['static_content'] = is_dir($static) ? ['deployed_locales' => array_values(array_diff(scandir($static) ?: [], ['.', '..']))] : 'not deployed';
            $out[] = $info;
        }

        $versionFile = $project->path('pub/static/deployed_version.txt');
        return [
            'mode' => $project->mode(),
            'static_signing_version' => is_file($versionFile) ? trim((string) file_get_contents($versionFile)) : null,
            'note' => $project->mode() === 'developer'
                ? 'Developer mode materialises static files on demand (symlinks); delete stale copies under pub/static and var/view_preprocessed after changing JS/LESS/requirejs-config.'
                : 'Production/default mode serves pre-deployed static files: run setup:static-content:deploy after frontend changes (ask the user first).',
            'themes' => $out,
        ];
    }

    private function tailwind(string $tailwind, string $themeDir, string $rel): array
    {
        $package = (array) json_decode((string) file_get_contents($tailwind . '/package.json'), true);
        $deps = array_merge((array) ($package['devDependencies'] ?? []), (array) ($package['dependencies'] ?? []));
        $range = (string) ($deps['tailwindcss'] ?? '');
        $major = preg_match('/(\d+)/', $range, $m) ? (int) $m[1] : null;
        $installed = $tailwind . '/node_modules/tailwindcss/package.json';
        if (is_file($installed)) {
            $version = (string) (json_decode((string) file_get_contents($installed), true)['version'] ?? '');
            $major = preg_match('/^(\d+)/', $version, $m) ? (int) $m[1] : $major;
        }
        $configs = array_values(array_filter(
            ['hyva.config.json', 'tailwind.config.js', 'tailwind.config.cjs', 'postcss.config.js', 'postcss.config.cjs', 'tailwind-source.css', 'browser-sync.config.cjs'],
            static fn ($f) => is_file($tailwind . '/' . $f)
        ));
        if ($major === null) {
            $major = in_array('hyva.config.json', $configs, true) ? 4 : (in_array('tailwind.config.js', $configs, true) ? 3 : null);
        }
        $css = $themeDir . '/web/css/styles.css';
        $newestSource = 0;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($themeDir, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (str_contains($file->getPathname(), '/node_modules/')) {
                continue;
            }
            if (in_array($file->getExtension(), ['phtml', 'xml'], true) || ($file->getExtension() === 'css' && str_contains($file->getPathname(), '/web/tailwind/'))) {
                $newestSource = max($newestSource, $file->getMTime());
            }
        }
        $result = [
            'major' => $major,
            'dir' => $rel . '/web/tailwind',
            'config_files' => $configs,
            'scripts' => array_keys((array) ($package['scripts'] ?? [])),
            'node_required' => $package['engines']['node'] ?? null,
            'node_modules' => is_dir($tailwind . '/node_modules'),
            'css_output' => $rel . '/web/css/styles.css',
            'css_exists' => is_file($css),
            'css_stale' => is_file($css) ? filemtime($css) < $newestSource : null,
        ];
        if ($major === 4) {
            $result['v4_notes'] = 'CSS-first config in tailwind-source.css (@source/@theme) + hyva.config.json include/exclude/tokens; use @variant md {} not @screen md.';
        }
        return $result;
    }

    private function less(string $dir, string $code, \UpturnStudio\Boost\Support\Project $project): array
    {
        $source = $dir . '/web/css/source';
        $files = is_dir($source) ? array_values(array_map('basename', glob($source . '/_*.less') ?: [])) : [];
        $moduleOverrides = count(glob($dir . '/*_*/web/css/source/*.less') ?: []);
        $gruntThemes = $project->path('dev/tools/grunt/configs/local-themes.js');
        $gruntRegistered = false;
        foreach ([$gruntThemes, $project->path('dev/tools/grunt/configs/themes.js')] as $file) {
            if (is_file($file) && str_contains((string) file_get_contents($file), "'{$code}'")) {
                $gruntRegistered = true;
            }
        }
        return [
            'theme_less_files' => count($files),
            'entry_overrides' => array_values(array_intersect(['_extend.less', '_theme.less', '_variables.less', '_extends.less'], $files)),
            'module_less_overrides' => $moduleOverrides,
            'grunt' => [
                'gruntfile' => is_file($project->path('Gruntfile.js')) ? 'Gruntfile.js' : (is_file($project->path('Gruntfile.js.sample')) ? 'only Gruntfile.js.sample (copy it and package.json.sample to use grunt)' : null),
                'theme_registered' => $gruntRegistered,
            ],
        ];
    }

    private function rel(string $root, string $path): string
    {
        return str_starts_with($path, $root) ? substr($path, strlen($root)) : $path;
    }
}
