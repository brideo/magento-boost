<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Mcp\Tools\Core;

use Magento\Framework\Interception\DefinitionInterface;
use Magento\Framework\Interception\PluginList\PluginList as FrameworkPluginList;
use Magento\Framework\ObjectManager\Config\Config as ObjectManagerConfig;
use Magento\Framework\ObjectManager\Config\Reader\Dom as DiReader;
use Magento\Framework\ObjectManagerInterface;
use UpturnStudio\Boost\Mcp\ToolContext;
use UpturnStudio\Boost\Support\ToolException;

/**
 * UpturnStudio_Boost
 *
 * Plugins (interceptors) on a class per area, including those inherited from parent classes
 * and interfaces: name, plugin class, sortOrder, disabled flag, before/around/after methods,
 * the declaring di.xml, and the real execution order for one method (walked with
 * PluginList::getNext() exactly like the generated Interceptor does).
 *
 * Each area gets a fresh PluginList created inside that config scope; the plugin metadata
 * (name, sortOrder, disabled) is read from PluginList::$_inherited after
 * getPluginsListByClass() has populated it.
 *
 * Compiled interceptors (creatuity/magento2-interceptors, shipped with Mage-OS) bake the plugin
 * chain into generated/code/.../Interceptor.php at generation time; the tool compares the
 * plugins baked into that file with the configured ones and flags a stale Interceptor.
 */
class PluginList extends CoreTool
{
    /** @var array<string, FrameworkPluginList> */
    private array $lists = [];

    private const PREFIXES = ['before' => DefinitionInterface::LISTENER_BEFORE, 'around' => DefinitionInterface::LISTENER_AROUND, 'after' => DefinitionInterface::LISTENER_AFTER];

    public function name(): string
    {
        return 'plugin-list';
    }

    public function description(): string
    {
        return 'List the plugins (interceptors) on a Magento class or interface per area: plugin name, class, sortOrder, disabled, '
            . 'which before/around/after methods it implements, the di.xml that declared it, plugins inherited from parents/interfaces '
            . 'and on the resolved preference. With "method", shows the actual execution order of the chain. Also detects a STALE '
            . 'generated Interceptor (plugins added/removed but not regenerated - common on Mage-OS compiled interceptors). Use it '
            . 'before writing a plugin (to pick sortOrder) and when a plugin "does not fire".';
    }

    public function properties(): array
    {
        return [
            'type' => ['type' => 'string', 'description' => 'Class or interface FQCN, e.g. "Magento\\Checkout\\Model\\Cart".'],
            'method' => ['type' => 'string', 'description' => 'Public method name to show the execution chain for, e.g. "addProduct".'],
            'area' => ['type' => 'string', 'enum' => array_merge(self::AREAS, ['all']), 'description' => 'Area to inspect, or "all" (default) to show each area that adds plugins.'],
            'include_preference' => ['type' => 'boolean', 'description' => 'Also inspect the class the type resolves to via preference (default true).'],
        ];
    }

    public function required(): array
    {
        return ['type'];
    }

    public function handle(array $arguments, ToolContext $context): string|array
    {
        $type = self::normalizeClass($this->requireString($arguments, 'type'));
        $method = $this->string($arguments, 'method');
        $area = $this->area($arguments, 'all', true);
        $om = $context->magento('global');

        if (!class_exists($type) && !interface_exists($type)) {
            throw new ToolException("Class or interface {$type} not found (check the case of the name).");
        }
        $areas = $area === 'all' ? self::AREAS : [$area];
        $concrete = $this->bool($arguments, 'include_preference', true) ? $this->resolve($om, $type, $area === 'all' ? 'global' : $area) : $type;

        $targets = array_values(array_unique([$type, $concrete]));
        $result = ['type' => $type];
        if ($concrete !== $type) {
            $result['resolved_preference'] = $concrete;
        }
        $declared = $this->declaringFiles($om, $areas, $context);

        $byArea = [];
        $activeNames = [];
        $globalPlugins = [];
        foreach ($areas as $areaCode) {
            $onType = [];
            foreach ($targets as $target) {
                $plugins = $this->pluginsFor($om, $areaCode, $target);
                foreach ($plugins as $name => $plugin) {
                    if (!($plugin['disabled'] ?? false)) {
                        $activeNames[$target][$name] = $this->pluginMethods($plugin['instance']);
                    }
                }
                $same = static fn (array $a, ?array $b): bool => $b !== null && ($a['instance'] ?? null) === ($b['instance'] ?? null)
                    && ($a['sortOrder'] ?? 0) === ($b['sortOrder'] ?? 0) && (bool) ($a['disabled'] ?? false) === (bool) ($b['disabled'] ?? false);
                if ($target === $type) {
                    $onType = $plugins;
                } else {
                    // Plugins inherited unchanged from the requested interface are already listed.
                    $plugins = array_filter($plugins, static fn ($p, $name) => !$same($p, $onType[$name] ?? null), ARRAY_FILTER_USE_BOTH);
                }
                if ($areaCode === 'global') {
                    $globalPlugins[$target] = $plugins;
                } elseif ($area === 'all') {
                    // Only show what the area adds or changes on top of global.
                    $plugins = array_filter($plugins, static fn ($p, $name) => !$same($p, $globalPlugins[$target][$name] ?? null), ARRAY_FILTER_USE_BOTH);
                }
                $rows = [];
                foreach ($plugins as $name => $plugin) {
                    $methods = $this->pluginMethods($plugin['instance']);
                    if ($method !== null && !$this->touches($methods, $method)) {
                        continue;
                    }
                    $rows[] = array_filter([
                        'name' => $name,
                        'class' => $plugin['instance'],
                        'sortOrder' => $plugin['sortOrder'] ?? 0,
                        'disabled' => ($plugin['disabled'] ?? false) ?: null,
                        'methods' => $method !== null ? $this->only($methods, $method) : $methods,
                        'declared_in' => $this->declaredIn($declared, $name, $plugin['instance'], $target, $areaCode),
                    ], static fn ($v) => $v !== null && $v !== []);
                }
                if ($rows !== []) {
                    $byArea[$areaCode][$target === $type ? 'plugins' : 'plugins_on_preference'] = $rows;
                }
                if ($method !== null && $target === $concrete) {
                    $chain = $this->chain($om, $areaCode, $concrete, $method);
                    if ($chain !== null && ($areaCode === 'global' || $area !== 'all' || $chain !== ($byArea['global']['chain'] ?? null))) {
                        $byArea[$areaCode]['chain'] = $chain;
                    }
                }
            }
        }
        $result['areas'] = $byArea ?: 'No plugins' . ($method !== null ? " touching {$method}()" : '') . ' in ' . implode(', ', $areas) . '.';
        if ($area === 'all') {
            $result['note'] = 'Non-global areas list only plugins they add on top of global; area config merges global + area.';
        }
        if ($method !== null) {
            $warning = $this->interceptable($concrete, $method);
            if ($warning !== null) {
                $result['warning'] = $warning;
            }
        }
        if ($area !== 'all') {
            // The compiled Interceptor bakes in every area's plugins: collect them for the stale check.
            foreach (array_diff(self::AREAS, [$area]) as $other) {
                foreach ($this->pluginsFor($om, $other, $concrete) as $name => $plugin) {
                    if (!($plugin['disabled'] ?? false)) {
                        $activeNames[$concrete][$name] = $this->pluginMethods($plugin['instance']);
                    }
                }
            }
        }
        $result['interceptor'] = $this->interceptorState($context, $concrete, $activeNames[$concrete] ?? []);
        return $result;
    }

    /** @return array<string, array{instance: string, sortOrder?: int, disabled?: bool}> */
    private function pluginsFor(ObjectManagerInterface $om, string $area, string $type): array
    {
        return $this->inScope($om, $area, function () use ($om, $type, $area): array {
            $list = $this->listFor($om, $area);
            try {
                if ($list instanceof \Magento\Developer\Model\Di\PluginList) {
                    $list->getPluginsListByClass($type);
                } else {
                    $list->getNext($type, '__boost_probe__');
                }
            } catch (\InvalidArgumentException $e) {
                throw new ToolException('Plugin configuration error: ' . $e->getMessage());
            }
            $property = new \ReflectionProperty(FrameworkPluginList::class, '_inherited');
            $property->setAccessible(true);
            $inherited = (array) $property->getValue($list);
            return (array) ($inherited[$type] ?? []);
        });
    }

    /** @return array{before?: string[], around?: string[], after?: string[]} */
    private function pluginMethods(string $pluginClass): array
    {
        $methods = [];
        try {
            foreach ((new \ReflectionClass($pluginClass))->getMethods(\ReflectionMethod::IS_PUBLIC) as $m) {
                foreach (array_keys(self::PREFIXES) as $prefix) {
                    if (str_starts_with($m->getName(), $prefix) && strlen($m->getName()) > strlen($prefix) && ctype_upper($m->getName()[strlen($prefix)])) {
                        $methods[$prefix][] = lcfirst(substr($m->getName(), strlen($prefix)));
                    }
                }
            }
        } catch (\Throwable $e) {
            return ['error' => ['plugin class not loadable: ' . $e->getMessage()]];
        }
        return $methods;
    }

    private function touches(array $methods, string $method): bool
    {
        foreach ($methods as $list) {
            if (in_array($method, $list, true)) {
                return true;
            }
        }
        return false;
    }

    private function only(array $methods, string $method): array
    {
        $out = [];
        foreach ($methods as $kind => $list) {
            if (in_array($method, $list, true)) {
                $out[] = $kind;
            }
        }
        return $out;
    }

    /** Execution order for one method, as the Interceptor runs it. */
    private function chain(ObjectManagerInterface $om, string $area, string $type, string $method): ?array
    {
        return $this->inScope($om, $area, function () use ($om, $type, $method, $area): ?array {
            $list = $this->listFor($om, $area);
            $steps = [];
            $walk = function (string $code, int $depth) use (&$walk, &$steps, $list, $type, $method): void {
                $next = (array) $list->getNext($type, $method, $code);
                $pad = str_repeat('  ', $depth);
                foreach ((array) ($next[DefinitionInterface::LISTENER_BEFORE] ?? []) as $name) {
                    $steps[] = $pad . 'before ' . $name;
                }
                if (isset($next[DefinitionInterface::LISTENER_AROUND])) {
                    $around = (string) $next[DefinitionInterface::LISTENER_AROUND];
                    $steps[] = $pad . 'around ' . $around . ' {';
                    $walk($around, $depth + 1);
                    $steps[] = $pad . '}';
                } else {
                    $steps[] = $pad . '<original ' . $method . '()>';
                }
                foreach ((array) ($next[DefinitionInterface::LISTENER_AFTER] ?? []) as $name) {
                    $steps[] = $pad . 'after ' . $name;
                }
            };
            try {
                $walk('__self', 0);
            } catch (\Throwable $e) {
                return ['error: ' . $e->getMessage()];
            }
            return count($steps) === 1 ? null : $steps;
        });
    }

    private function interceptable(string $class, string $method): ?string
    {
        try {
            $ref = new \ReflectionClass($class);
            if ($ref->isFinal()) {
                return "{$class} is final: it cannot be intercepted.";
            }
            if (!$ref->hasMethod($method)) {
                return "{$class} has no method {$method}().";
            }
            $m = $ref->getMethod($method);
            if (!$m->isPublic() || $m->isStatic() || $m->isFinal() || $m->isConstructor()) {
                return "{$method}() is not a public, non-static, non-final method: plugins never run on it.";
            }
        } catch (\Throwable) {
            return null;
        }
        return null;
    }

    /** Preference for a type in an area, read from disk into a private config. */
    private function resolve(ObjectManagerInterface $om, string $type, string $area): string
    {
        try {
            $reader = $om->get(DiReader::class);
            $config = new ObjectManagerConfig();
            foreach ($area === 'global' ? ['primary', 'global'] : ['primary', 'global', $area] as $scope) {
                $config->extend($reader->read($scope));
            }
            return $config->getInstanceType($config->getPreference($type));
        } catch (\Throwable) {
            return $type;
        }
    }

    /** One PluginList per area (created inside that scope), shared by the listing and the chain walk. */
    private function listFor(ObjectManagerInterface $om, string $area): FrameworkPluginList
    {
        if (!isset($this->lists[$area])) {
            $class = class_exists(\Magento\Developer\Model\Di\PluginList::class) ? \Magento\Developer\Model\Di\PluginList::class : FrameworkPluginList::class;
            $this->lists[$area] = $om->create($class);
        }
        return $this->lists[$area];
    }

    /** @return array<string, list<array{file: string, scope: string, on: string, type: string}>> plugin name => declarations */
    private function declaringFiles(ObjectManagerInterface $om, array $areas, ToolContext $context): array
    {
        $map = [];
        foreach (array_unique(array_merge(['global'], $areas)) as $scope) {
            foreach ($this->configFiles($om, 'di.xml', $scope) as $path => $content) {
                if (!str_contains($content, '<plugin') || ($xpath = $this->xpath($content)) === null) {
                    continue;
                }
                foreach ($xpath->query('//type/plugin[@name]') as $node) {
                    $map[$node->getAttribute('name')][] = [
                        'file' => (string) $this->relative($context, $path),
                        'scope' => $scope,
                        'on' => self::normalizeClass($node->parentNode->getAttribute('name')),
                        'type' => self::normalizeClass($node->getAttribute('type')),
                    ];
                }
            }
        }
        return $map;
    }

    /** The di.xml file(s) that declared/changed this plugin for this target in this area. */
    private function declaredIn(array $declared, string $name, string $instance, string $target, string $area): string|array|null
    {
        $files = [];
        foreach ($declared[$name] ?? [] as $row) {
            if ($row['scope'] !== 'global' && $row['scope'] !== $area) {
                continue;
            }
            if ($row['type'] !== '' && $row['type'] !== $instance) {
                continue;
            }
            if ($row['on'] !== $target && !is_a($target, $row['on'], true)) {
                continue;
            }
            $files[] = $row['file'] . ($row['on'] !== $target ? ' (on ' . $row['on'] . ')' : '');
        }
        $files = array_values(array_unique($files));
        return $files === [] ? null : (count($files) === 1 ? $files[0] : $files);
    }

    /** @param array<string, array> $active plugin name => methods (all areas, enabled only) */
    private function interceptorState(ToolContext $context, string $class, array $active): array
    {
        $file = $this->generatedFile($context, $class . '\\Interceptor');
        $state = ['path' => $this->relative($context, $file), 'exists' => is_file($file)];
        $compiled = $context->project->hasPackage('creatuity/magento2-interceptors');
        $state['compiled_interceptors'] = $compiled;

        // Plugins that can actually apply: they implement a method the class really has.
        $relevant = [];
        foreach ($active as $name => $methods) {
            foreach ($methods as $list) {
                foreach ($list as $m) {
                    if (method_exists($class, $m)) {
                        $relevant[$name] = true;
                        break 2;
                    }
                }
            }
        }
        if (!$state['exists']) {
            if ($relevant !== []) {
                $state['note'] = 'Not generated yet: Magento generates it on first use in developer mode (setup:di:compile in production).';
            }
            return $state;
        }
        if (!$compiled) {
            $state['note'] = 'Runtime interceptor: reads the plugin list on each call, so a config cache clean is enough after plugin changes.';
            return $state;
        }
        $code = (string) file_get_contents($file);
        preg_match_all('/private \$____plugin_([A-Za-z0-9_]+)/', $code, $m);
        $baked = array_values(array_unique($m[1]));
        $expected = array_map(static fn ($n) => (string) preg_replace('/[^A-Za-z0-9_]/', '_', (string) $n), array_keys($relevant));
        $stripSuffix = static fn ($n) => (string) preg_replace('/\d+$/', '', $n);
        $missing = array_values(array_filter($expected, static fn ($n) => !in_array($n, $baked, true) && !in_array($n, array_map($stripSuffix, $baked), true)));
        $extra = array_values(array_filter($baked, static fn ($n) => !in_array($n, $expected, true) && !in_array($stripSuffix($n), $expected, true)));
        $state['baked_plugins'] = $baked;
        $state['stale'] = $missing !== [] || $extra !== [];
        if ($state['stale']) {
            $state['missing_from_interceptor'] = $missing;
            $state['removed_but_still_baked'] = $extra;
            $state['fix'] = 'Delete ' . $state['path'] . ' (it is regenerated on next use in developer mode) and clean the config + compiled_plugins caches; in production run setup:di:compile.';
        }
        return $state;
    }
}
