<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Mcp\Tools\Frontend;

use Magento\Framework\Interception\DefinitionInterface;
use Magento\Framework\Interception\PluginListInterface;
use Magento\Framework\ObjectManager\ConfigInterface as ObjectManagerConfig;
use Magento\Framework\View\Element\Block\ArgumentInterface;
use Magento\Framework\View\Element\Template\File\Resolver as TemplateResolver;
use UpturnStudio\Boost\Mcp\ToolContext;

/**
 * UpturnStudio_Boost
 *
 * One layout block explained: effective class (after DI preferences) and plugins, template and
 * the file it resolves to, ViewModel / data arguments, parent, alias, children, cacheability,
 * block-cache settings and the layout instructions that touch it.
 */
class LayoutBlock extends FrontendTool
{
    public function name(): string
    {
        return 'layout-block';
    }

    public function description(): string
    {
        return 'Explain one layout block by name for given handles in a theme: PHP class (after DI preferences) and plugins on it, template id and the actual .phtml file it resolves to, ViewModels and other arguments, parent/alias/children, cacheable flag and block cache lifetime, and the layout XML instructions that declare or modify it. Use it to find what renders a part of the page and what to override. Find the files that touch it with layout-handle-files.';
    }

    public function properties(): array
    {
        return [
            'name' => ['type' => 'string', 'description' => 'Block name in layout, e.g. product.info.addtocart.'],
            'handles' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Handles of the page, e.g. ["catalog_product_view"] ("default" is always added).'],
        ] + self::themeProperties();
    }

    public function required(): array
    {
        return ['name'];
    }

    public function handle(array $arguments, ToolContext $context): string|array
    {
        $name = $this->requireString($arguments, 'name');
        $handles = $this->handles($arguments);
        [$om, $theme] = $this->frontend($arguments, $context);
        [$layout, $warnings] = $this->buildLayout($om, $handles);
        $update = $layout->getUpdate();

        $instructions = [];
        $quoted = str_contains($name, "'") ? null : "'{$name}'";
        if ($quoted !== null) {
            foreach ($update->asSimplexml()->xpath("//*[@name={$quoted} or @element={$quoted}]") ?: [] as $node) {
                $attrs = [];
                foreach ($node->attributes() as $key => $value) {
                    $attrs[] = $key . '="' . $value . '"';
                }
                $instructions[] = '<' . $node->getName() . ' ' . implode(' ', $attrs) . (count($node->children()) ? '>…' : '/>');
            }
        }

        $result = ['name' => $name, 'theme' => $theme->getCode(), 'handles' => $update->getHandles()];
        if (!$layout->hasElement($name)) {
            $result['found'] = false;
            $result['instructions'] = $instructions;
            $result['hint'] = $instructions === []
                ? 'No instruction for this name in these handles; pass the page handles (handles) or search with layout-handle-files.'
                : 'Declared but not in the final structure: removed, display="false", or its parent container is missing/empty.';
            if ($warnings !== []) {
                $result['warnings'] = $warnings;
            }
            return $result;
        }

        $result['found'] = true;
        $result['type'] = $layout->isContainer($name) ? 'container' : ($layout->isUiComponent($name) ? 'ui_component' : 'block');
        $result['parent'] = $layout->getParentName($name) ?: null;
        $result['alias'] = $layout->getElementAlias($name) ?: null;
        $result['children'] = $layout->getChildNames($name);

        $block = $layout->isBlock($name) ? $layout->getBlock($name) : null;
        if ($block) {
            $class = preg_replace('/\\\\Interceptor$/', '', get_class($block));
            $result['class'] = $class;
            $declared = null;
            foreach ($update->asSimplexml()->xpath("//block[@name={$quoted}]") ?: [] as $node) {
                $declared = (string) ($node['class'] ?? '') ?: $declared;
            }
            if ($declared && ltrim($declared, '\\') !== $class) {
                $result['declared_class'] = ltrim($declared, '\\');
                $result['preference'] = $om->get(ObjectManagerConfig::class)->getPreference(ltrim($declared, '\\'));
            }
            $result['plugins'] = $this->plugins($om, $class);

            if (method_exists($block, 'getTemplate') && $block->getTemplate()) {
                $template = (string) $block->getTemplate();
                $result['template'] = $template;
                try {
                    $file = $om->get(TemplateResolver::class)->getTemplateFileName($template, ['module' => $block->getModuleName()]);
                    $result['template_file'] = $file ? $this->relative($context, $file) : null;
                } catch (\Throwable $e) {
                    $result['template_file'] = 'unresolved: ' . $e->getMessage();
                }
            }
            $data = [];
            foreach ((array) $block->getData() as $key => $value) {
                if (in_array($key, ['type', 'module_name', 'template'], true)) {
                    continue;
                }
                if (is_object($value)) {
                    $data[$key] = ($value instanceof ArgumentInterface ? 'ViewModel ' : 'object ') . preg_replace('/\\\\(Interceptor|Proxy)$/', '', get_class($value));
                } elseif (is_scalar($value) || $value === null) {
                    $data[$key] = is_string($value) && strlen($value) > 200 ? substr($value, 0, 200) . '…' : $value;
                } else {
                    $json = (string) json_encode($value);
                    $data[$key] = strlen($json) > 300 ? 'array(' . count($value) . ') ' . substr($json, 0, 300) . '…' : $value;
                }
            }
            if ($data !== []) {
                $result['arguments'] = $data;
            }
            try {
                $lifetime = $block->getCacheLifetime();
                $result['block_cache'] = $lifetime === null || $lifetime === false ? 'not cached' : ['lifetime' => $lifetime];
            } catch (\Throwable) {
                // some blocks need request context
            }
        }
        $uncacheable = $quoted !== null && $update->asSimplexml()->xpath("//block[@name={$quoted}][@cacheable='false']");
        $result['cacheable'] = !$uncacheable;
        if ($uncacheable) {
            $warnings[] = 'cacheable="false": every page that loads these handles bypasses the full page cache.';
        }
        $result['instructions'] = $instructions;
        if ($warnings !== []) {
            $result['warnings'] = $warnings;
        }
        return $result;
    }

    /** @return string[] "before|around|after: Plugin\Class (code)" for the class's public methods */
    private function plugins(\Magento\Framework\ObjectManagerInterface $om, string $class): array
    {
        $out = [];
        try {
            $pluginList = $om->get(PluginListInterface::class);
            $reflection = new \ReflectionClass($class);
            foreach ($reflection->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
                $methodName = $method->getName();
                if ($method->isStatic() || str_starts_with($methodName, '__')) {
                    continue;
                }
                $next = $pluginList->getNext($class, $methodName);
                $codes = $this->pluginCodes($pluginList, $class, $methodName, $next);
                foreach ($codes as $line) {
                    $out[] = $line;
                }
            }
        } catch (\Throwable $e) {
            return ['unavailable: ' . $e->getMessage()];
        }
        return array_values(array_unique($out));
    }

    private function pluginCodes(PluginListInterface $pluginList, string $class, string $method, mixed $next, int $guard = 0): array
    {
        if (!is_array($next) || $guard > 20) {
            return [];
        }
        $lines = [];
        $types = [
            DefinitionInterface::LISTENER_BEFORE => 'before',
            DefinitionInterface::LISTENER_AROUND => 'around',
            DefinitionInterface::LISTENER_AFTER => 'after',
        ];
        foreach ($types as $type => $label) {
            if (!isset($next[$type])) {
                continue;
            }
            foreach ((array) $next[$type] as $code) {
                $plugin = $pluginList->getPlugin($class, $code);
                $lines[] = "{$label} {$method}(): " . ($plugin ? preg_replace('/\\\\(Interceptor|Proxy)$/', '', get_class($plugin)) : '?') . " ({$code})";
                if ($type === DefinitionInterface::LISTENER_AROUND) {
                    $lines = array_merge($lines, $this->pluginCodes($pluginList, $class, $method, $pluginList->getNext($class, $method, $code), $guard + 1));
                }
            }
        }
        return $lines;
    }
}
