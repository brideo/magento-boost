<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Mcp\Tools\Core;

use Magento\Framework\ObjectManager\Config\Config as ObjectManagerConfig;
use Magento\Framework\ObjectManager\Config\Reader\Dom as DiReader;
use Magento\Framework\ObjectManagerInterface;
use UpturnStudio\Boost\Mcp\ToolContext;
use UpturnStudio\Boost\Support\ToolException;

/**
 * UpturnStudio_Boost
 *
 * How the ObjectManager builds a type in an area. The per-area config is merged
 * (app/etc/di.xml "primary" + etc/di.xml "global" + etc/<area>/di.xml) into a PRIVATE
 * ObjectManager\Config\Config instance from the raw ObjectManager\Config\Reader\Dom::read()
 * output, so the shared ObjectManager is never reconfigured (dev:di:info calls
 * ObjectManager::configure(), which cannot be undone). Each preference, argument and virtual
 * type is attributed to the di.xml file that declared it.
 */
class DiInspect extends CoreTool
{
    public function name(): string
    {
        return 'di-inspect';
    }

    public function description(): string
    {
        return 'Show how Magento\'s ObjectManager resolves a class, interface or virtual type in an area: the preference chain '
            . '(interface -> concrete class), virtual type base, constructor parameters with di.xml argument overrides, shared or '
            . 'not, virtual types built on it, the di.xml files that declared each of these (and which ones were overridden), and '
            . 'whether a generated Interceptor/Factory/Proxy exists. Reads di.xml from disk (not the compiled metadata). Use it '
            . 'before adding a preference or argument, or when "my di.xml change does nothing". Use plugin-list for plugins.';
    }

    public function properties(): array
    {
        return [
            'type' => ['type' => 'string', 'description' => 'FQCN, interface or virtual type name, e.g. "Magento\\Catalog\\Api\\ProductRepositoryInterface".'],
            'area' => self::areaProperty(),
            'include_sources' => ['type' => 'boolean', 'description' => 'Attribute preferences/arguments to the declaring di.xml files (default true).'],
        ];
    }

    public function required(): array
    {
        return ['type'];
    }

    public function handle(array $arguments, ToolContext $context): string|array
    {
        $type = self::normalizeClass($this->requireString($arguments, 'type'));
        $area = $this->area($arguments);
        $withSources = $this->bool($arguments, 'include_sources', true);
        $om = $context->magento('global');

        $scopes = $area === 'global' ? ['primary', 'global'] : ['primary', 'global', $area];
        $reader = $om->get(DiReader::class);
        $config = new ObjectManagerConfig();
        foreach ($scopes as $scope) {
            try {
                $config->extend($reader->read($scope));
            } catch (\Throwable $e) {
                throw new ToolException("Could not read {$scope} di.xml: " . $e->getMessage());
            }
        }

        $preferences = $config->getPreferences();
        $virtualTypes = $config->getVirtualTypes();
        $isVirtual = isset($virtualTypes[$type]);

        // Preference chain, hop by hop.
        $chain = [];
        $current = $type;
        $guard = 0;
        while (isset($preferences[$current]) && $guard++ < 20) {
            $chain[] = ['for' => $current, 'type' => $preferences[$current]];
            $current = $preferences[$current];
        }
        $resolved = $current;
        $instanceType = $config->getInstanceType($resolved);

        $file = $this->classFile($instanceType);
        $known = $file !== null || class_exists($instanceType, false) || interface_exists($instanceType, false);
        if (!$known && !$isVirtual && $chain === [] && !$this->declaredAnywhere($om, $scopes, $type)) {
            throw new ToolException("{$type} is not a known class and has no DI configuration in the {$area} area. Check the spelling (class-name case matters).");
        }

        $result = [
            'type' => $type,
            'area' => $area,
            'is_virtual_type' => $isVirtual,
            'virtual_type_base' => $isVirtual ? $config->getInstanceType($type) : null,
            'preference_chain' => $chain,
            'resolved_class' => $instanceType,
            'file' => $this->relative($context, $file),
            'shared' => $config->isShared($type),
            'constructor' => $this->constructor($instanceType, (array) $config->getArguments($isVirtual ? $type : $instanceType), $context),
            'virtual_types_based_on_this' => array_values(array_keys(array_filter(
                $virtualTypes,
                static fn ($base) => $base === $type || $base === $instanceType
            ))),
        ];
        if ($withSources) {
            $result['declarations'] = $this->sources($om, $scopes, $type, $context);
            if ($instanceType !== $type) {
                $result['declarations_for_resolved_class'] = $this->sources($om, $scopes, $instanceType, $context);
            }
        }
        $result['generated'] = $this->generated($context, $instanceType, $file);
        $result['notes'] = $this->notes($context);
        return array_filter($result, static fn ($v) => $v !== null && $v !== []);
    }

    private function constructor(string $class, array $configured, ToolContext $context): array|string
    {
        if (!class_exists($class, false) && $this->classFile($class) === null) {
            return 'class file not found (generated or missing) - constructor not inspected';
        }
        try {
            $ref = new \ReflectionClass($class);
        } catch (\Throwable $e) {
            return 'not inspectable: ' . $e->getMessage();
        }
        if ($ref->isInterface()) {
            return 'interface - no constructor (add a preference)';
        }
        $ctor = $ref->getConstructor();
        if ($ctor === null) {
            return [];
        }
        $params = [];
        foreach ($ctor->getParameters() as $param) {
            $type = $param->getType();
            $typeName = $type instanceof \ReflectionNamedType
                ? ($type->allowsNull() && $type->getName() !== 'mixed' ? '?' : '') . $type->getName()
                : ($type !== null ? (string) $type : 'mixed');
            $signature = $typeName . ' $' . $param->getName() . ($param->isOptional() ? ' (optional)' : '');
            if (array_key_exists($param->getName(), $configured)) {
                $params[] = ['param' => $signature, 'configured' => self::renderArgument($configured[$param->getName()])];
            } else {
                $params[] = $signature;
            }
        }
        return $params;
    }

    /** Compact rendering of Mapper\Dom argument arrays. */
    private static function renderArgument(mixed $argument, int $depth = 0): mixed
    {
        if (!is_array($argument)) {
            return $argument;
        }
        if (isset($argument['instance']) && count($argument) <= 2) {
            return ['object' => $argument['instance']] + (isset($argument['shared']) ? ['shared' => $argument['shared']] : []);
        }
        if (array_key_exists('argument', $argument)) {
            return ['init_parameter' => $argument['argument']];
        }
        if ($depth >= 2) {
            return '[array of ' . count($argument) . ' items]';
        }
        $out = [];
        foreach (array_slice($argument, 0, 40, true) as $key => $value) {
            $out[$key] = self::renderArgument($value, $depth + 1);
        }
        if (count($argument) > 40) {
            $out['...'] = (count($argument) - 40) . ' more';
        }
        return $out;
    }

    private function declaredAnywhere(ObjectManagerInterface $om, array $scopes, string $type): bool
    {
        foreach ($scopes as $scope) {
            foreach ($this->configFiles($om, 'di.xml', $scope) as $content) {
                if (str_contains($content, $type)) {
                    return true;
                }
            }
        }
        return false;
    }

    /** Which di.xml files touch this type, in merge order (later wins). */
    private function sources(ObjectManagerInterface $om, array $scopes, string $type, ToolContext $context): array
    {
        $lit = self::literal($type);
        $preferences = [];
        $arguments = [];
        $typeNodes = [];
        $virtual = [];
        foreach ($scopes as $scope) {
            foreach ($this->configFiles($om, 'di.xml', $scope) as $path => $content) {
                if (!str_contains($content, $type) || ($xpath = $this->xpath($content)) === null) {
                    continue;
                }
                $where = ['file' => $this->relative($context, $path), 'module' => $this->moduleForPath($path), 'scope' => $scope];
                foreach ($xpath->query("//preference[@for={$lit}]") as $node) {
                    $preferences[] = $where + ['type' => $node->getAttribute('type')];
                }
                foreach ($xpath->query("//type[@name={$lit}] | //virtualType[@name={$lit}]") as $node) {
                    $attrs = [];
                    foreach (['type', 'shared'] as $attr) {
                        if ($node->hasAttribute($attr)) {
                            $attrs[$attr] = $node->getAttribute($attr);
                        }
                    }
                    if ($node->nodeName === 'virtualType') {
                        $virtual[] = $where + $attrs;
                    } elseif ($attrs !== []) {
                        $typeNodes[] = $where + $attrs;
                    }
                    foreach ($xpath->query('arguments/argument', $node) as $arg) {
                        $arguments[$arg->getAttribute('name')][] = $where + ['xsi:type' => $arg->getAttributeNS('http://www.w3.org/2001/XMLSchema-instance', 'type')];
                    }
                }
            }
        }
        $argumentSummary = [];
        foreach ($arguments as $name => $list) {
            $winner = end($list);
            $argumentSummary[$name] = ['winner' => $winner['file'], 'xsi:type' => $winner['xsi:type']]
                + (count($list) > 1 ? ['also_declared_in' => array_column(array_slice($list, 0, -1), 'file')] : []);
        }
        $preferenceSummary = $preferences;
        if (count($preferences) > 1) {
            foreach ($preferenceSummary as $i => $row) {
                $preferenceSummary[$i]['wins'] = $i === count($preferences) - 1;
            }
        }
        return array_filter([
            'preferences' => $preferenceSummary,
            'virtual_type' => $virtual,
            'type_attributes' => $typeNodes,
            'arguments' => $argumentSummary,
        ]);
    }

    private function generated(ToolContext $context, string $class, ?string $sourceFile): ?array
    {
        $interceptor = $this->generatedFile($context, $class . '\\Interceptor');
        $out = [];
        if (is_file($interceptor)) {
            $out['interceptor'] = $this->relative($context, $interceptor);
            if ($sourceFile !== null && filemtime($sourceFile) > filemtime($interceptor)) {
                $out['interceptor_older_than_source'] = true;
            }
        }
        foreach (['Factory', '\\Proxy'] as $suffix) {
            $file = $this->generatedFile($context, $class . $suffix);
            if (is_file($file)) {
                $out[ltrim(strtolower($suffix), '\\')] = $this->relative($context, $file);
            }
        }
        return $out ?: null;
    }

    private function notes(ToolContext $context): array
    {
        $notes = [];
        if (is_file($context->project->path('generated/metadata/global.php'))) {
            $notes[] = 'generated/metadata/global.php exists: the app runs on COMPILED DI, so di.xml edits shown here take effect only after setup:di:compile.';
        }
        if ($context->project->hasPackage('creatuity/magento2-interceptors')) {
            $notes[] = 'Compiled interceptors (creatuity/magento2-interceptors): constructor or plugin changes need the generated Interceptor deleted/regenerated.';
        }
        return $notes;
    }
}
