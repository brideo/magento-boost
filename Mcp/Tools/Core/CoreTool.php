<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Mcp\Tools\Core;

use Magento\Framework\Component\ComponentRegistrar;
use Magento\Framework\Config\ScopeInterface;
use Magento\Framework\ObjectManagerInterface;
use UpturnStudio\Boost\Mcp\Tool;
use UpturnStudio\Boost\Mcp\ToolContext;
use UpturnStudio\Boost\Support\ToolException;

/**
 * UpturnStudio_Boost
 *
 * Shared helpers for the core backend introspection tools:
 *  - read area-scoped XML config WITHOUT loading the area: switch the config scope
 *    (Magento\Framework\Config\ScopeInterface) and restore it afterwards, the same pattern as
 *    Magento\Config\Console\Command\EmulatedAdminhtmlAreaProcessor. State::emulateAreaCode()
 *    alone does not change the config scope, and loading an area would mutate the shared
 *    ObjectManager for the rest of the process.
 *  - attribute config to the XML file and module that declared it.
 *  - shorten absolute paths to Magento-root-relative ones.
 */
abstract class CoreTool extends Tool
{
    public const AREAS = ['global', 'frontend', 'adminhtml', 'webapi_rest', 'webapi_soap', 'graphql', 'crontab'];

    /** @var array<string, string>|null module dir => module name, longest first */
    private ?array $moduleDirs = null;

    /** Run $callback with the config scope set to $area, restoring the previous scope. */
    protected function inScope(ObjectManagerInterface $om, string $area, callable $callback): mixed
    {
        $scope = $om->get(ScopeInterface::class);
        $previous = $scope->getCurrentScope();
        $scope->setCurrentScope($area);
        try {
            return $callback();
        } finally {
            $scope->setCurrentScope($previous);
        }
    }

    protected function area(array $arguments, string $default = 'global', bool $allowAll = false): string
    {
        $area = $this->string($arguments, 'area', $default) ?? $default;
        $valid = $allowAll ? array_merge(self::AREAS, ['all']) : self::AREAS;
        if (!in_array($area, $valid, true)) {
            throw new ToolException('Unknown area "' . $area . '". Use one of: ' . implode(', ', $valid) . '.');
        }
        return $area;
    }

    /**
     * Config files of enabled modules for a scope, keyed by absolute path.
     * "global" = <module>/etc/<file>, an area = <module>/etc/<area>/<file>.
     *
     * @return array<string, string> path => contents
     */
    protected function configFiles(ObjectManagerInterface $om, string $filename, string $scope): array
    {
        $resolver = $om->get(\Magento\Framework\Config\FileResolverInterface::class);
        $files = [];
        foreach ($resolver->get($filename, $scope) as $path => $content) {
            $files[(string) $path] = (string) $content;
        }
        return $files;
    }

    /** Module name owning a file path, or null (app/etc, lib, ...). */
    protected function moduleForPath(string $path): ?string
    {
        if ($this->moduleDirs === null) {
            $this->moduleDirs = [];
            foreach ((new ComponentRegistrar())->getPaths(ComponentRegistrar::MODULE) as $name => $dir) {
                $this->moduleDirs[rtrim((string) $dir, '/') . '/'] = (string) $name;
            }
            uksort($this->moduleDirs, static fn ($a, $b) => strlen($b) <=> strlen($a));
        }
        foreach ($this->moduleDirs as $dir => $name) {
            if (str_starts_with($path, $dir)) {
                return $name;
            }
        }
        return null;
    }

    protected function relative(ToolContext $context, ?string $path): ?string
    {
        if ($path === null || $path === '') {
            return $path;
        }
        $root = rtrim($context->project->root(), '/') . '/';
        if (str_starts_with($path, $root)) {
            return substr($path, strlen($root));
        }
        $real = realpath($path);
        if ($real !== false && str_starts_with($real, $root)) {
            return substr($real, strlen($root));
        }
        return $path;
    }

    protected function xpath(string $xml): ?\DOMXPath
    {
        if (trim($xml) === '') {
            return null;
        }
        $dom = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $ok = $dom->loadXML($xml);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        return $ok ? new \DOMXPath($dom) : null;
    }

    /** XPath string literal for arbitrary input. */
    protected static function literal(string $value): string
    {
        if (!str_contains($value, "'")) {
            return "'" . $value . "'";
        }
        if (!str_contains($value, '"')) {
            return '"' . $value . '"';
        }
        return "concat('" . str_replace("'", "',\"'\",'", $value) . "')";
    }

    /** Simple glob/substring matcher: "sales_order_*" globs, anything else is a case-insensitive substring. */
    protected static function matches(string $subject, ?string $pattern): bool
    {
        if ($pattern === null || $pattern === '') {
            return true;
        }
        if (str_contains($pattern, '*') || str_contains($pattern, '?')) {
            return fnmatch($pattern, $subject, FNM_CASEFOLD);
        }
        return stripos($subject, $pattern) !== false;
    }

    protected static function normalizeClass(string $class): string
    {
        return ltrim(trim($class), '\\');
    }

    /**
     * DI config for an area merged from disk (app/etc/di.xml + etc/di.xml + etc/<area>/di.xml)
     * into a private ObjectManager\Config\Config - never reconfigures the shared ObjectManager.
     */
    protected function mergedDiConfig(ObjectManagerInterface $om, string $area): \Magento\Framework\ObjectManager\Config\Config
    {
        $reader = $om->get(\Magento\Framework\ObjectManager\Config\Reader\Dom::class);
        $config = new \Magento\Framework\ObjectManager\Config\Config();
        foreach ($area === 'global' ? ['primary', 'global'] : ['primary', 'global', $area] as $scope) {
            $config->extend($reader->read($scope));
        }
        return $config;
    }

    /** Locate a class file through Composer without triggering Magento code generation. */
    protected function classFile(string $class): ?string
    {
        if (class_exists(\Composer\Autoload\ClassLoader::class, false)) {
            foreach (\Composer\Autoload\ClassLoader::getRegisteredLoaders() as $loader) {
                $file = $loader->findFile($class);
                if (is_string($file) && is_file($file)) {
                    return realpath($file) ?: $file;
                }
            }
        }
        return null;
    }

    /** Path of a generated class (Factory, Proxy, Interceptor, ...) under generated/code. */
    protected function generatedFile(ToolContext $context, string $class): string
    {
        return $context->project->path('generated/code/' . str_replace('\\', '/', self::normalizeClass($class)) . '.php');
    }
}
