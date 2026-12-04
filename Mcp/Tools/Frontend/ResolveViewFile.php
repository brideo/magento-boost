<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Mcp\Tools\Frontend;

use Magento\Framework\View\Asset\Repository as AssetRepository;
use Magento\Framework\View\Design\Fallback\RulePool;
use Magento\Framework\View\Design\FileResolution\Fallback\File as FileFallback;
use Magento\Framework\View\Design\FileResolution\Fallback\LocaleFile;
use Magento\Framework\View\Design\FileResolution\Fallback\StaticFile;
use Magento\Framework\View\Design\FileResolution\Fallback\TemplateFile;
use UpturnStudio\Boost\Mcp\ToolContext;
use UpturnStudio\Boost\Support\ToolException;

/**
 * UpturnStudio_Boost
 *
 * Which physical file a view file id resolves to for a theme, using Magento's own fallback
 * (Fallback\TemplateFile / StaticFile / File, the same classes the renderer uses - including
 * Hyvä compat module fallback, which plugs into the frontend area), plus the ordered search path
 * from RulePool::getRule()->getPatternDirs() with which candidates exist.
 */
class ResolveViewFile extends FrontendTool
{
    public function name(): string
    {
        return 'resolve-view-file';
    }

    public function description(): string
    {
        return 'Resolve a view file id such as "Magento_Catalog::product/view/addtocart.phtml" (template), "Magento_Checkout::js/view/minicart.js" or "css/styles.css" (static) to the file Magento actually uses for a theme, with the full fallback search path (theme -> parent themes -> [Hyvä compat modules] -> module view/frontend -> view/base) and which candidates exist. Use before overriding a template or asset so you copy the file that currently wins, and to debug "my override is ignored".';
    }

    public function properties(): array
    {
        return [
            'file' => ['type' => 'string', 'description' => 'Module_Name::path/in/module or a theme-relative path.'],
            'type' => ['type' => 'string', 'enum' => ['template', 'static', 'file', 'locale'], 'description' => 'Fallback type. Default: template for .phtml, otherwise static.'],
            'locale' => ['type' => 'string', 'description' => 'Locale for static files (default en_US).'],
        ] + self::themeProperties();
    }

    public function required(): array
    {
        return ['file'];
    }

    public function handle(array $arguments, ToolContext $context): string|array
    {
        $fileId = $this->requireString($arguments, 'file');
        [$module, $file] = str_contains($fileId, '::') ? AssetRepository::extractModule($fileId) : [null, $fileId];
        if ($module === '') {
            $module = null;
        }
        $type = $this->string($arguments, 'type') ?? (str_ends_with($file, '.phtml') ? 'template' : 'static');
        $locale = $this->string($arguments, 'locale', 'en_US');

        [$om, $theme] = $this->frontend($arguments, $context);
        $area = 'frontend';
        try {
            $resolved = match ($type) {
                'template' => $om->get(TemplateFile::class)->getFile($area, $theme, $file, $module),
                'static' => $om->get(StaticFile::class)->getFile($area, $theme, $locale, $file, $module),
                'locale' => $om->get(LocaleFile::class)->getFile($area, $theme, $locale, $file),
                'file' => $om->get(FileFallback::class)->getFile($area, $theme, $file, $module),
                default => throw new ToolException("Unknown type {$type}."),
            };
        } catch (\InvalidArgumentException $e) {
            throw new ToolException($e->getMessage());
        }

        $ruleType = match ($type) {
            'template' => RulePool::TYPE_TEMPLATE_FILE,
            'static' => RulePool::TYPE_STATIC_FILE,
            'locale' => RulePool::TYPE_LOCALE_FILE,
            default => RulePool::TYPE_FILE,
        };
        $params = ['area' => $area, 'theme' => $theme, 'locale' => $locale];
        if ($module !== null) {
            $params['module_name'] = $module;
        }
        $searchPath = [];
        try {
            foreach ($om->get(RulePool::class)->getRule($ruleType)->getPatternDirs($params) as $dir) {
                $candidate = rtrim($dir, '/') . '/' . $file;
                $searchPath[] = [
                    'dir' => $this->relative($context, $dir),
                    'kind' => $this->kind($context, (string) $this->relative($context, $dir), $module),
                    'exists' => is_file($candidate),
                ];
            }
        } catch (\Throwable $e) {
            $searchPath = ['unavailable: ' . $e->getMessage()];
        }

        $resolvedRelative = $resolved ? $this->relative($context, (string) $resolved) : null;
        $result = [
            'file' => $fileId,
            'type' => $type,
            'theme' => $theme->getCode(),
            'theme_chain' => $this->chain($theme),
            'resolved' => $resolvedRelative,
            'search_path' => $searchPath,
        ];
        if ($resolved === false || $resolved === null) {
            $result['warnings'] = ['Not found in any fallback location.'];
        }
        if ($type === 'template' && $module !== null) {
            $result['override_in_child_theme'] = 'app/design/frontend/<Vendor>/<theme>/' . $module . '/templates/' . $file;
        }
        if ($type === 'static') {
            $deployed = 'pub/static/frontend/' . $theme->getCode() . '/' . $locale . '/' . ($module !== null ? $module . '/' : '') . $file;
            $abs = $context->project->path($deployed);
            $result['deployed'] = file_exists($abs) || is_link($abs)
                ? ['path' => $deployed, 'symlink' => is_link($abs), 'stale' => !is_link($abs) && $resolved && filemtime($abs) < filemtime((string) $resolved)]
                : null;
        }
        return $result;
    }

    private ?array $themeDirs = null;

    private function kind(ToolContext $context, string $dir, ?string $module): string
    {
        if ($this->themeDirs === null) {
            $this->themeDirs = [];
            foreach ($context->project->themes() as $theme) {
                $this->themeDirs[] = (string) $this->relative($context, $theme['path']) . '/';
            }
        }
        foreach ($this->themeDirs as $themeDir) {
            if (str_starts_with($dir . '/', $themeDir)) {
                return 'theme';
            }
        }
        if (str_contains($dir, 'lib/web')) {
            return 'library';
        }
        $base = str_contains($dir, '/view/base') ? '-base' : '';
        if ($module !== null) {
            $moduleDir = \Magento\Framework\Component\ComponentRegistrar::class;
            $path = (new $moduleDir())->getPath(\Magento\Framework\Component\ComponentRegistrar::MODULE, $module);
            $path = $path !== null ? (string) $this->relative($context, $path) . '/' : null;
            if ($path !== null && !str_starts_with($dir . '/', $path)) {
                return 'compat-module' . $base;
            }
        }
        return 'module' . $base;
    }
}
