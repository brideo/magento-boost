<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Support;

/**
 * UpturnStudio_Boost
 *
 * Everything Boost knows about the Magento project, read straight from the files on disk
 * (composer.json/.lock, app/etc/env.php, app/etc/config.php, theme.xml files) so it works
 * without bootstrapping Magento. The Magento equivalent of Laravel Roster.
 */
class Project
{
    public const EDITION_OPEN_SOURCE = 'magento-open-source';
    public const EDITION_MAGE_OS = 'mage-os';
    public const EDITION_ADOBE_COMMERCE = 'adobe-commerce';

    private ?array $env = null;
    private ?array $config = null;
    private ?array $packages = null;
    private ?array $replaced = null;
    private ?array $composerJson = null;
    private ?array $themes = null;
    private ?Environment $environment = null;

    public function __construct(private readonly string $root)
    {
    }

    public function root(): string
    {
        return $this->root;
    }

    public function path(string $relative = ''): string
    {
        return $relative === '' ? $this->root : $this->root . '/' . ltrim($relative, '/');
    }

    public function environment(): Environment
    {
        return $this->environment ??= new Environment($this);
    }

    // ---------------------------------------------------------------------------------------
    // app/etc/env.php and app/etc/config.php
    // ---------------------------------------------------------------------------------------

    /**
     * The raw deployment configuration. Contains secrets: never return it to an agent
     * unfiltered - use Redactor.
     */
    public function env(): array
    {
        if ($this->env === null) {
            $file = $this->path('app/etc/env.php');
            $this->env = is_file($file) ? (array) (static fn () => include $file)() : [];
        }
        return $this->env;
    }

    public function envValue(string $path, mixed $default = null): mixed
    {
        return self::dig($this->env(), $path, $default);
    }

    public function isInstalled(): bool
    {
        return isset($this->env()['install']['date']) || isset($this->env()['db']['connection']['default']);
    }

    public function sharedConfig(): array
    {
        if ($this->config === null) {
            $file = $this->path('app/etc/config.php');
            $this->config = is_file($file) ? (array) (static fn () => include $file)() : [];
        }
        return $this->config;
    }

    /** @return array<string, int> module name => 1 (enabled) / 0 (disabled), in load order */
    public function modules(): array
    {
        return (array) ($this->sharedConfig()['modules'] ?? []);
    }

    public function moduleEnabled(string $module): bool
    {
        return (int) ($this->modules()[$module] ?? 0) === 1;
    }

    /** @return string[] */
    public function enabledModules(): array
    {
        return array_keys(array_filter($this->modules(), static fn ($v) => (int) $v === 1));
    }

    public function mode(): string
    {
        $mode = getenv('MAGE_MODE') ?: $this->envValue('MAGE_MODE', 'default');
        return is_string($mode) && $mode !== '' ? $mode : 'default';
    }

    public function tablePrefix(): string
    {
        return (string) $this->envValue('db/table_prefix', '');
    }

    public function searchEngine(): ?string
    {
        $engine = $this->envValue('system/default/catalog/search/engine');
        if (is_string($engine) && $engine !== '') {
            return $engine;
        }
        return null;
    }

    // ---------------------------------------------------------------------------------------
    // Composer
    // ---------------------------------------------------------------------------------------

    public function composerJson(): array
    {
        if ($this->composerJson === null) {
            $file = $this->path('composer.json');
            $this->composerJson = is_file($file) ? (array) json_decode((string) file_get_contents($file), true) : [];
        }
        return $this->composerJson;
    }

    /**
     * @return array<string, array{name: string, version: string, direct: bool, dev: bool, path: ?string, type: string}>
     */
    public function packages(): array
    {
        if ($this->packages !== null) {
            return $this->packages;
        }
        $this->packages = [];
        $this->replaced = [];
        $lockFile = $this->path('composer.lock');
        if (!is_file($lockFile)) {
            return $this->packages;
        }
        $lock = (array) json_decode((string) file_get_contents($lockFile), true);
        $json = $this->composerJson();
        $direct = array_merge(array_keys((array) ($json['require'] ?? [])), array_keys((array) ($json['require-dev'] ?? [])));
        $direct = array_change_key_case(array_flip($direct));
        $vendorDir = $this->vendorDir();

        foreach (['packages' => false, 'packages-dev' => true] as $key => $isDev) {
            foreach ((array) ($lock[$key] ?? []) as $package) {
                $name = strtolower((string) ($package['name'] ?? ''));
                if ($name === '') {
                    continue;
                }
                $path = $vendorDir . '/' . $name;
                $this->packages[$name] = [
                    'name' => $name,
                    'version' => ltrim((string) ($package['version'] ?? ''), 'v'),
                    'direct' => isset($direct[$name]),
                    'dev' => $isDev,
                    'path' => is_dir($path) ? $path : null,
                    'type' => (string) ($package['type'] ?? 'library'),
                    'extra' => (array) ($package['extra'] ?? []),
                ];
                foreach ((array) ($package['replace'] ?? []) as $replacedName => $replacedVersion) {
                    $this->replaced[strtolower((string) $replacedName)] = [
                        'by' => $name,
                        'version' => (string) $replacedVersion,
                    ];
                }
            }
        }
        return $this->packages;
    }

    public function vendorDir(): string
    {
        $vendor = 'vendor';
        $file = $this->path('app/etc/vendor_path.php');
        if (is_file($file)) {
            $vendor = (string) (static fn () => include $file)();
        }
        return str_starts_with($vendor, '/') ? $vendor : $this->path($vendor);
    }

    /** True if the package is installed, or replaced by an installed package (Mage-OS replaces magento/*). */
    public function hasPackage(string $name): bool
    {
        $name = strtolower($name);
        if (str_ends_with($name, '/*')) {
            $prefix = substr($name, 0, -1);
            foreach (array_keys($this->packages()) as $installed) {
                if (str_starts_with($installed, $prefix)) {
                    return true;
                }
            }
            return false;
        }
        $this->packages();
        return isset($this->packages[$name]) || isset($this->replaced[$name]);
    }

    public function package(string $name): ?array
    {
        return $this->packages()[strtolower($name)] ?? null;
    }

    public function packageVersion(string $name): ?string
    {
        $name = strtolower($name);
        $package = $this->package($name);
        if ($package !== null) {
            return $package['version'];
        }
        $this->packages();
        return $this->replaced[$name]['version'] ?? null;
    }

    public function isDirectDependency(string $name): bool
    {
        return (bool) ($this->package($name)['direct'] ?? false);
    }

    // ---------------------------------------------------------------------------------------
    // Edition and version
    // ---------------------------------------------------------------------------------------

    public function edition(): string
    {
        if ($this->hasPackage('magento/product-enterprise-edition')
            || $this->hasPackage('magento/magento-cloud-metapackage')
            || $this->hasPackage('magento/module-staging')
            || $this->package('magento/magento2-ee-base') !== null
        ) {
            return self::EDITION_ADOBE_COMMERCE;
        }
        if ($this->package('mage-os/product-community-edition') !== null
            || $this->package('mage-os/product-minimal-edition') !== null
            || $this->package('mage-os/framework') !== null
        ) {
            return self::EDITION_MAGE_OS;
        }
        return self::EDITION_OPEN_SOURCE;
    }

    public function editionLabel(): string
    {
        return match ($this->edition()) {
            self::EDITION_ADOBE_COMMERCE => $this->isCloud() ? 'Adobe Commerce Cloud' : 'Adobe Commerce',
            self::EDITION_MAGE_OS => 'Mage-OS',
            default => 'Magento Open Source',
        };
    }

    public function isAdobeCommerce(): bool
    {
        return $this->edition() === self::EDITION_ADOBE_COMMERCE;
    }

    public function isMageOs(): bool
    {
        return $this->edition() === self::EDITION_MAGE_OS;
    }

    public function isCloud(): bool
    {
        return $this->hasPackage('magento/ece-tools')
            || $this->hasPackage('magento/magento-cloud-metapackage')
            || is_file($this->path('.magento.app.yaml'))
            || is_file($this->path('.magento.env.yaml'))
            || getenv('MAGENTO_CLOUD_ENVIRONMENT') !== false
            || is_dir($this->path('.magento'))
            || getenv('MAGENTO_CLOUD_PROJECT') !== false;
    }

    public function hasB2B(): bool
    {
        return $this->hasPackage('magento/extension-b2b') || $this->moduleEnabled('Magento_Company');
    }

    /** The Magento 2.4.x release this codebase corresponds to (Mage-OS maps to its upstream). */
    public function magentoVersion(): ?string
    {
        foreach (['magento/product-enterprise-edition', 'magento/product-community-edition'] as $product) {
            $package = $this->package($product);
            if ($package !== null) {
                return $package['version'];
            }
        }
        $mageOs = $this->package('mage-os/product-community-edition') ?? $this->package('mage-os/product-minimal-edition');
        if ($mageOs !== null && is_string($mageOs['extra']['magento_version'] ?? null)) {
            return $mageOs['extra']['magento_version'];
        }
        // magento/framework 103.0.x -> 2.4.x is not a fixed mapping; fall back to the base package.
        foreach (['magento/magento2-base', 'magento/magento2-ee-base'] as $base) {
            $version = $this->packageVersion($base);
            if ($version !== null && str_starts_with($version, '2.')) {
                return $version;
            }
        }
        return null;
    }

    public function mageOsVersion(): ?string
    {
        return $this->package('mage-os/product-community-edition')['version']
            ?? $this->package('mage-os/product-minimal-edition')['version']
            ?? $this->package('mage-os/framework')['version']
            ?? null;
    }

    /** Compare the Magento 2.4.x version: magentoVersionIs('>=', '2.4.7'). */
    public function magentoVersionIs(string $operator, string $version): bool
    {
        $current = $this->magentoVersion();
        if ($current === null) {
            return false;
        }
        $current = preg_replace('/-p(\d+)$/', '.$1', $current) ?? $current;
        $version = preg_replace('/-p(\d+)$/', '.$1', $version) ?? $version;
        return version_compare($current, $version, $operator);
    }

    // ---------------------------------------------------------------------------------------
    // Frontend
    // ---------------------------------------------------------------------------------------

    /**
     * Themes declared in app/design (and composer-installed themes registered by vendor
     * registration.php files), with their parent chain - from theme.xml, no database needed.
     *
     * @return array<string, array{code: string, area: string, path: string, parent: ?string, chain: string[], family: string}>
     */
    public function themes(): array
    {
        if ($this->themes !== null) {
            return $this->themes;
        }
        $found = [];
        foreach (glob($this->path('app/design/*/*/*/theme.xml')) ?: [] as $file) {
            $dir = dirname($file);
            $parts = explode('/', substr($dir, strlen($this->path('app/design/'))));
            $found[$parts[0] . '/' . $parts[1] . '/' . $parts[2]] = $dir;
        }
        // Composer themes: registration.php in packages of type magento2-theme.
        foreach ($this->packages() as $package) {
            if ($package['type'] !== 'magento2-theme' || $package['path'] === null) {
                continue;
            }
            $registration = $package['path'] . '/registration.php';
            if (is_file($registration) && preg_match("/'((?:frontend|adminhtml)\/[^']+)'/", (string) file_get_contents($registration), $m)) {
                $found[$m[1]] = $package['path'];
            }
        }
        $themes = [];
        foreach ($found as $key => $dir) {
            [$area, $vendor, $name] = explode('/', $key) + [null, null, null];
            $parent = null;
            $xml = @file_get_contents($dir . '/theme.xml');
            if ($xml !== false && preg_match('#<parent>\s*([^<\s]+)\s*</parent>#', $xml, $m)) {
                $parent = $m[1];
            }
            $themes[$key] = ['code' => $vendor . '/' . $name, 'area' => (string) $area, 'path' => $dir, 'parent' => $parent];
        }
        foreach ($themes as $key => &$theme) {
            $chain = [];
            $current = $theme;
            $guard = 0;
            while ($current !== null && $guard++ < 20) {
                $chain[] = $current['code'];
                $parentKey = $current['parent'] !== null ? $theme['area'] . '/' . $current['parent'] : null;
                $current = $parentKey !== null ? ($themes[$parentKey] ?? ['code' => $current['parent'], 'parent' => null]) : null;
            }
            $theme['chain'] = $chain;
            $theme['family'] = self::themeFamily($chain);
        }
        unset($theme);
        return $this->themes = $themes;
    }

    public static function themeFamily(array $chain): string
    {
        foreach ($chain as $code) {
            $lower = strtolower((string) $code);
            if (str_starts_with($lower, 'hyva/')) {
                return 'hyva';
            }
            if (str_starts_with($lower, 'swissup/breeze')) {
                return 'breeze';
            }
        }
        foreach ($chain as $code) {
            if (in_array($code, ['Magento/luma', 'Magento/blank'], true)) {
                return 'luma';
            }
            if ($code === 'Magento/backend') {
                return 'admin';
            }
        }
        return 'custom';
    }

    public function usesHyva(): bool
    {
        if ($this->hasPackage('hyva-themes/magento2-theme-module') || $this->hasPackage('hyva-themes/magento2-default-theme')) {
            return true;
        }
        foreach ($this->themes() as $theme) {
            if ($theme['area'] === 'frontend' && $theme['family'] === 'hyva') {
                return true;
            }
        }
        return false;
    }

    public function usesBreeze(): bool
    {
        if ($this->hasPackage('swissup/module-breeze') || $this->hasPackage('swissup/breeze-blank')) {
            return true;
        }
        foreach ($this->themes() as $theme) {
            if ($theme['area'] === 'frontend' && $theme['family'] === 'breeze') {
                return true;
            }
        }
        return false;
    }

    /**
     * Luma counts when a custom frontend theme descends from Luma/Blank, or when there is no
     * Hyvä/Breeze at all (the core ships Luma and it is then the storefront).
     */
    public function usesLuma(): bool
    {
        foreach ($this->themes() as $key => $theme) {
            if ($theme['area'] === 'frontend' && $theme['family'] === 'luma' && !str_starts_with($theme['code'], 'Magento/')) {
                return true;
            }
        }
        if ($this->hasPackage('hyva-themes/magento2-luma-checkout')) {
            return true;
        }
        return !$this->usesHyva() && !$this->usesBreeze();
    }

    public function hyvaVersion(): ?string
    {
        return $this->packageVersion('hyva-themes/magento2-theme-module')
            ?? $this->packageVersion('hyva-themes/magento2-default-theme');
    }

    public function usesHyvaCheckout(): bool
    {
        return $this->hasPackage('hyva-themes/magento2-hyva-checkout');
    }

    // ---------------------------------------------------------------------------------------
    // Tooling
    // ---------------------------------------------------------------------------------------

    public function hasBinary(string $name): bool
    {
        return is_file($this->vendorDir() . '/bin/' . $name);
    }

    public function usesN98(): bool
    {
        return $this->hasPackage('n98/magerun2-dist') || $this->hasPackage('n98/magerun2')
            || $this->hasBinary('n98-magerun2');
    }

    // ---------------------------------------------------------------------------------------

    public static function dig(array $data, string $path, mixed $default = null): mixed
    {
        $current = $data;
        foreach (explode('/', trim($path, '/')) as $segment) {
            if (!is_array($current) || !array_key_exists($segment, $current)) {
                return $default;
            }
            $current = $current[$segment];
        }
        return $current;
    }
}
