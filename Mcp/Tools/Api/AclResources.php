<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Mcp\Tools\Api;

use UpturnStudio\Boost\Mcp\Tool;
use UpturnStudio\Boost\Mcp\ToolContext;

/**
 * UpturnStudio_Boost
 *
 * The merged ACL resource tree from all etc/acl.xml files
 * (Magento\Framework\Acl\AclResource\ProviderInterface::getAclResources()).
 */
class AclResources extends Tool
{
    public function name(): string
    {
        return 'acl-resources';
    }

    public function description(): string
    {
        return 'Show the merged admin ACL resource tree (etc/acl.xml) as an indented outline of "id - title", or search it by id/title. '
            . 'Use to pick a real resource id for webapi.xml routes, admin controllers (ADMIN_RESOURCE), menu.xml and system.xml sections.';
    }

    public function properties(): array
    {
        return [
            'search' => ['type' => 'string', 'description' => 'Case-insensitive substring of id or title; returns matches with their full path.'],
            'root' => ['type' => 'string', 'description' => 'Only show the subtree under this resource id, e.g. "Magento_Sales::sales".'],
            'depth' => ['type' => 'integer', 'description' => 'Levels to show below the root (default 2 without root, 4 with root).'],
            'limit' => ['type' => 'integer', 'description' => 'Maximum lines (default 300).'],
        ];
    }

    public function handle(array $arguments, ToolContext $context): string|array
    {
        $tree = (array) $context->magento()->get(\Magento\Framework\Acl\AclResource\ProviderInterface::class)->getAclResources();
        $limit = $this->int($arguments, 'limit', 300, 1, 5000);
        $search = $this->string($arguments, 'search');

        if ($search !== null) {
            $matches = [];
            $this->walk($tree, [], function (array $node, array $path) use ($search, &$matches) {
                if (stripos((string) $node['id'], $search) !== false || stripos((string) ($node['title'] ?? ''), $search) !== false) {
                    $matches[] = [
                        'id' => $node['id'],
                        'title' => (string) ($node['title'] ?? ''),
                        'path' => implode(' > ', $path),
                        'children' => count((array) ($node['children'] ?? [])),
                    ];
                }
            });
            return ['matched' => count($matches), 'resources' => array_slice($matches, 0, $limit)];
        }

        $rootId = $this->string($arguments, 'root');
        $nodes = $tree;
        if ($rootId !== null) {
            $found = null;
            $this->walk($tree, [], function (array $node) use ($rootId, &$found) {
                if ($found === null && $node['id'] === $rootId) {
                    $found = $node;
                }
            });
            if ($found === null) {
                throw new \UpturnStudio\Boost\Support\ToolException("ACL resource {$rootId} not found. Use search to find it.");
            }
            $nodes = [$found];
        }
        $depth = $this->int($arguments, 'depth', $rootId !== null ? 4 : 2, 0, 20);
        $lines = [];
        $this->outline($nodes, 0, $depth, $lines, $limit);
        return implode("\n", $lines) . (count($lines) >= $limit ? "\n... (truncated, raise limit or use root/search)" : '');
    }

    private function walk(array $nodes, array $path, callable $visit): void
    {
        foreach ($nodes as $node) {
            if (!is_array($node) || !isset($node['id'])) {
                continue;
            }
            $visit($node, $path);
            $this->walk((array) ($node['children'] ?? []), array_merge($path, [$node['id']]), $visit);
        }
    }

    private function outline(array $nodes, int $level, int $depth, array &$lines, int $limit): void
    {
        foreach ($nodes as $node) {
            if (count($lines) >= $limit) {
                return;
            }
            if (!is_array($node) || !isset($node['id'])) {
                continue;
            }
            $children = (array) ($node['children'] ?? []);
            $suffix = ($level >= $depth && $children !== []) ? ' (+' . count($children) . ' children)' : '';
            $lines[] = str_repeat('  ', $level) . $node['id'] . ' - ' . ($node['title'] ?? '') . $suffix;
            if ($level < $depth) {
                $this->outline($children, $level + 1, $depth, $lines, $limit);
            }
        }
    }
}
