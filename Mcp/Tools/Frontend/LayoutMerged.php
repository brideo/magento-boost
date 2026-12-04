<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Mcp\Tools\Frontend;

use Magento\Framework\View\LayoutInterface;
use UpturnStudio\Boost\Mcp\ToolContext;

/**
 * UpturnStudio_Boost
 *
 * The final layout for a set of handles in a theme: either the generated element tree
 * (containers/blocks after every reference, move and remove was applied - built like
 * Result\Page does it) or the merged layout update XML (Layout\Merge::load + asSimplexml),
 * optionally narrowed to one element.
 */
class LayoutMerged extends FrontendTool
{
    private const MAX_NODES = 400;

    public function name(): string
    {
        return 'layout-merged';
    }

    public function description(): string
    {
        return 'Show the final merged layout for handles in a theme (always includes "default"; page layout such as 1column is applied). format "tree" (default): the generated element tree of containers and blocks with class/template, after all references, moves and removes. format "xml": the merged layout update XML, or with "element" only the instructions that touch that element. Narrow with "element" to keep output small. Use it to check where a block ends up, why it is missing, and whether the page is cacheable.';
    }

    public function properties(): array
    {
        return [
            'handles' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Layout handles, e.g. ["catalog_product_view"]. "default" is always added.'],
            'element' => ['type' => 'string', 'description' => 'Only this element (block/container name) and its children (tree) or the instructions that reference it (xml).'],
            'format' => ['type' => 'string', 'enum' => ['tree', 'xml'], 'description' => 'tree (default) or xml.'],
            'depth' => ['type' => 'integer', 'description' => 'Max tree depth (default 6).'],
        ] + self::themeProperties();
    }

    public function handle(array $arguments, ToolContext $context): string|array
    {
        $handles = $this->handles($arguments);
        $element = $this->string($arguments, 'element');
        $format = $this->string($arguments, 'format', 'tree');
        $depth = $this->int($arguments, 'depth', 6, 1, 30);
        [$om, $theme] = $this->frontend($arguments, $context);
        [$layout, $warnings] = $this->buildLayout($om, $handles);
        $update = $layout->getUpdate();

        $result = [
            'theme' => $theme->getCode(),
            'handles' => $update->getHandles(),
            'page_layout' => $update->getPageLayout() ?: null,
        ];

        if ($format === 'xml') {
            $xml = $update->asSimplexml();
            if ($element !== null) {
                $quoted = $this->xpathLiteral($element);
                $nodes = $xml->xpath("//*[@name={$quoted} or @element={$quoted} or @destination={$quoted}]") ?: [];
                $fragments = [];
                foreach ($nodes as $node) {
                    $fragments[] = trim((string) $node->asXML());
                }
                $result['instructions'] = $fragments === [] ? 'No layout instruction references ' . $element : $fragments;
            } else {
                $string = (string) $xml->asXML();
                $result['xml'] = strlen($string) > 60000 ? substr($string, 0, 60000) . "\n<!-- truncated, pass element to narrow -->" : $string;
            }
        } else {
            $start = $element ?? 'root';
            if (!$layout->hasElement($start)) {
                $result['tree'] = null;
                $warnings[] = "Element {$start} is not in the generated structure (removed, never declared for these handles, or its parent was removed).";
            } else {
                $count = 0;
                $result['tree'] = $this->node($layout, $start, $depth, $count);
                if ($count >= self::MAX_NODES) {
                    $warnings[] = 'Tree truncated at ' . self::MAX_NODES . ' nodes; pass element or a smaller depth.';
                }
            }
        }

        try {
            $result['cacheable'] = $layout->isCacheable();
            if (!$result['cacheable']) {
                $names = [];
                foreach ($update->asSimplexml()->xpath('//block[@cacheable="false"]') ?: [] as $node) {
                    $names[] = (string) $node['name'];
                }
                $result['uncacheable_blocks'] = array_values(array_unique($names));
            }
        } catch (\Throwable) {
            // ignore
        }
        if ($warnings !== []) {
            $result['warnings'] = $warnings;
        }
        return $result;
    }

    private function node(LayoutInterface $layout, string $name, int $depth, int &$count): array|string
    {
        $count++;
        $node = ['name' => $name];
        if ($layout->isContainer($name)) {
            $node['type'] = 'container';
            $tag = $layout->getElementProperty($name, 'htmlTag');
            $class = $layout->getElementProperty($name, 'htmlClass');
            if ($tag) {
                $node['html'] = $tag . ($class ? '.' . str_replace(' ', '.', (string) $class) : '');
            }
        } elseif ($layout->isUiComponent($name)) {
            $node['type'] = 'ui_component';
        } elseif ($layout->isBlock($name)) {
            $node['type'] = 'block';
            $block = $layout->getBlock($name);
            if ($block) {
                $node['class'] = preg_replace('/\\\\Interceptor$/', '', get_class($block));
                if (method_exists($block, 'getTemplate') && $block->getTemplate()) {
                    $node['template'] = $block->getTemplate();
                }
            }
        }
        $alias = $layout->getElementAlias($name);
        if ($alias && $alias !== $name) {
            $node['alias'] = $alias;
        }
        $children = $layout->getChildNames($name);
        if ($children !== []) {
            if ($depth <= 1 || $count >= self::MAX_NODES) {
                $node['children'] = count($children) . ' children (increase depth or pass element)';
            } else {
                foreach ($children as $child) {
                    if ($count >= self::MAX_NODES) {
                        break;
                    }
                    $node['children'][] = $this->node($layout, $child, $depth - 1, $count);
                }
            }
        }
        return $node;
    }

    private function xpathLiteral(string $value): string
    {
        if (!str_contains($value, "'")) {
            return "'{$value}'";
        }
        return 'concat(\'' . str_replace("'", "', \"'\", '", $value) . '\')';
    }
}
