<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Mcp\Tools\Api;

use UpturnStudio\Boost\Mcp\Tool;
use UpturnStudio\Boost\Mcp\ToolContext;
use UpturnStudio\Boost\Support\ToolException;

/**
 * UpturnStudio_Boost
 *
 * Merged extension_attributes.xml (Magento\Framework\Api\ExtensionAttribute\Config) plus the
 * declaring files, generated accessor names and whether the *Extension classes are generated.
 */
class ExtensionAttributes extends Tool
{
    public function name(): string
    {
        return 'extension-attributes';
    }

    public function description(): string
    {
        return 'List extension attributes declared in the merged extension_attributes.xml for a data interface (code, type, ACL resourceRefs, join, declaring module, generated getter/setter) '
            . 'or list which interfaces have extension attributes. Use before adding extension attributes or reading $entity->getExtensionAttributes().';
    }

    public function properties(): array
    {
        return [
            'interface' => ['type' => 'string', 'description' => 'Data interface, e.g. "Magento\\Sales\\Api\\Data\\OrderInterface". Omit to list interfaces.'],
            'search' => ['type' => 'string', 'description' => 'Substring filter on interface names (without interface) or attribute codes (with interface).'],
            'limit' => ['type' => 'integer', 'description' => 'Maximum entries (default 200).'],
        ];
    }

    public function handle(array $arguments, ToolContext $context): string|array
    {
        $om = $context->magento();
        /** @var \Magento\Framework\Api\ExtensionAttribute\Config $config */
        $config = $om->get(\Magento\Framework\Api\ExtensionAttribute\Config::class);
        $all = (array) $config->get();
        $search = $this->string($arguments, 'search');
        $limit = $this->int($arguments, 'limit', 200, 1, 5000);
        $interface = $this->string($arguments, 'interface');

        if ($interface === null) {
            $list = [];
            foreach ($all as $name => $attributes) {
                if ($search !== null && stripos((string) $name, $search) === false) {
                    continue;
                }
                $list[] = $name . ' (' . count((array) $attributes) . ')';
            }
            sort($list);
            return ['interfaces' => count($list), 'list' => array_slice($list, 0, $limit), 'format' => 'Interface (attribute count)'];
        }

        $interface = ltrim($interface, '\\');
        if (!isset($all[$interface])) {
            $near = array_values(array_filter(array_keys($all), static fn ($n) => stripos((string) $n, (string) substr($interface, (int) strrpos($interface, '\\') + 1)) !== false));
            throw new ToolException("No extension attributes declared for {$interface}." . ($near ? ' Similar: ' . implode(', ', array_slice($near, 0, 5)) : ''));
        }

        $sources = $this->declarations($om, $interface, $context);
        $attributes = [];
        foreach ((array) $all[$interface] as $code => $definition) {
            if ($search !== null && stripos((string) $code, $search) === false) {
                continue;
            }
            $studly = str_replace(' ', '', ucwords(str_replace('_', ' ', (string) $code)));
            $entry = [
                'code' => $code,
                'type' => $definition['type'] ?? null,
                'accessors' => 'get' . $studly . '() / set' . $studly . '()',
            ];
            if (!empty($definition['resourceRefs'])) {
                $entry['acl'] = $definition['resourceRefs'];
            }
            if (!empty($definition['join'])) {
                $entry['join'] = $definition['join'];
            }
            if (isset($sources[$code])) {
                $entry['declared_in'] = $sources[$code];
            }
            $attributes[] = $entry;
        }

        $extensionInterface = preg_replace('/Interface$/', 'ExtensionInterface', $interface);
        $generated = $context->project->path('generated/code/' . str_replace('\\', '/', (string) $extensionInterface) . '.php');

        return [
            'interface' => $interface,
            'extension_interface' => $extensionInterface,
            'generated' => is_file($generated),
            'attributes' => array_slice($attributes, 0, $limit),
            'note' => 'Extension attributes are not loaded/saved automatically: populate them in repository plugins (afterGet/afterGetList/afterSave) unless a <join> is declared.',
        ];
    }

    /** @return array<string, string> attribute code => declaring file */
    private function declarations(\Magento\Framework\ObjectManagerInterface $om, string $interface, ToolContext $context): array
    {
        $root = rtrim($context->project->root(), '/') . '/';
        $map = [];
        $files = $om->get(\Magento\Framework\Module\Dir\Reader::class)->getConfigurationFiles('extension_attributes.xml');
        foreach ($files as $path => $content) {
            $previous = libxml_use_internal_errors(true);
            $xml = simplexml_load_string((string) $content);
            libxml_use_internal_errors($previous);
            if ($xml === false) {
                continue;
            }
            foreach ($xml->extension_attributes as $node) {
                if (ltrim((string) $node['for'], '\\') !== $interface) {
                    continue;
                }
                foreach ($node->attribute as $attribute) {
                    $map[(string) $attribute['code']] = str_starts_with((string) $path, $root) ? substr((string) $path, strlen($root)) : (string) $path;
                }
            }
        }
        return $map;
    }
}
