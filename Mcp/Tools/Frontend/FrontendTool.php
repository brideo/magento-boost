<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Mcp\Tools\Frontend;

use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\View\Design\Theme\ThemeProviderInterface;
use Magento\Framework\View\Design\ThemeInterface;
use Magento\Framework\View\DesignInterface;
use Magento\Store\Model\StoreManagerInterface;
use UpturnStudio\Boost\Mcp\Tool;
use UpturnStudio\Boost\Mcp\ToolContext;
use UpturnStudio\Boost\Support\ToolException;

/**
 * UpturnStudio_Boost
 *
 * Shared helpers for the frontend tools: resolve the theme to inspect (from a "theme" or
 * "store" argument, defaulting to the default store view's theme), apply it as the current
 * design theme in the frontend area, and shorten absolute paths to Magento-root-relative ones.
 */
abstract class FrontendTool extends Tool
{
    protected static function themeProperties(): array
    {
        return [
            'theme' => ['type' => 'string', 'description' => 'Theme code, e.g. "Magento/luma" or "Hyva/default". Defaults to the theme of the store view.'],
            'store' => ['type' => 'string', 'description' => 'Store view code or id whose configured theme to use (default: the default store view).'],
        ];
    }

    /**
     * Bootstraps the frontend area, picks the theme and makes it the current design theme.
     *
     * @return array{0: ObjectManagerInterface, 1: ThemeInterface}
     */
    protected function frontend(array $arguments, ToolContext $context): array
    {
        $om = $context->magento('frontend');
        $storeManager = $om->get(StoreManagerInterface::class);
        $storeArg = $this->string($arguments, 'store');
        try {
            $store = $storeArg !== null ? $storeManager->getStore($storeArg) : $storeManager->getDefaultStoreView();
        } catch (\Throwable) {
            throw new ToolException("Unknown store view \"{$storeArg}\".");
        }
        if ($store !== null) {
            $storeManager->setCurrentStore($store->getId());
        }

        $design = $om->get(DesignInterface::class);
        $provider = $om->get(ThemeProviderInterface::class);
        $themeArg = $this->string($arguments, 'theme');
        if ($themeArg !== null) {
            $fullPath = str_starts_with($themeArg, 'frontend/') ? $themeArg : 'frontend/' . $themeArg;
            $theme = $provider->getThemeByFullPath($fullPath);
            if (!$theme || !$theme->getId()) {
                throw new ToolException("Theme \"{$themeArg}\" is not registered (run frontend-themes to list themes; new themes need setup:upgrade).");
            }
        } else {
            $themeId = $design->getConfigurationDesignTheme('frontend', ['store' => $store]);
            $theme = is_numeric($themeId) ? $provider->getThemeById((int) $themeId) : $provider->getThemeByFullPath('frontend/' . $themeId);
            if (!$theme || !$theme->getId()) {
                throw new ToolException('Could not resolve the store view theme; pass "theme".');
            }
        }
        $design->setDesignTheme($theme, 'frontend');
        return [$om, $theme];
    }

    protected function relative(ToolContext $context, ?string $path): ?string
    {
        if ($path === null || $path === '') {
            return $path;
        }
        $root = rtrim($context->project->root(), '/') . '/';
        $real = realpath($path) ?: $path;
        $realRoot = (realpath($root) ?: $root) . '/';
        foreach ([$realRoot, $root] as $prefix) {
            if (str_starts_with($real, $prefix)) {
                return substr($real, strlen($prefix));
            }
            if (str_starts_with($path, $prefix)) {
                return substr($path, strlen($prefix));
            }
        }
        return $path;
    }

    /**
     * Builds a full page layout (page layout + handles, readers and generators, block objects
     * instantiated but not rendered) the way Result\Page does on a real request.
     *
     * @param string[] $handles
     * @return array{0: \Magento\Framework\View\LayoutInterface, 1: string[]} layout and warnings
     */
    protected function buildLayout(ObjectManagerInterface $om, array $handles): array
    {
        $warnings = [];
        foreach ($handles as $handle) {
            if (!preg_match('/^[A-Za-z0-9_\-]+$/', $handle)) {
                throw new ToolException("Invalid handle \"{$handle}\".");
            }
        }
        /** @var \Magento\Framework\View\Result\Page $page */
        $page = $om->get(\Magento\Framework\View\Result\PageFactory::class)->create(true);
        $layout = $page->getLayout();
        $layout->getUpdate()->addHandle($handles);
        try {
            $layout->publicBuild();
        } catch (\Throwable $e) {
            $warnings[] = 'Layout generation stopped early (' . get_class($e) . ': ' . $e->getMessage() . '); blocks that need a real request (current product, category, quote) may be missing.';
        }
        return [$layout, $warnings];
    }

    /** "default,catalog_product_view" or ["default", ...]; always starts with default. */
    protected function handles(array $arguments): array
    {
        $handles = $this->stringList($arguments, 'handles');
        if (count($handles) === 1 && str_contains($handles[0], ',')) {
            $handles = array_map('trim', explode(',', $handles[0]));
        }
        $single = $this->string($arguments, 'handle');
        if ($single !== null) {
            $handles[] = $single;
        }
        if (!in_array('default', $handles, true)) {
            array_unshift($handles, 'default');
        }
        return array_values(array_unique($handles));
    }

    /** @return string[] theme codes from the theme up to the root parent */
    protected function chain(ThemeInterface $theme): array
    {
        $codes = [];
        $current = $theme;
        $guard = 0;
        while ($current && $guard++ < 20) {
            $codes[] = $current->getCode();
            $current = $current->getParentTheme();
        }
        return $codes;
    }
}
