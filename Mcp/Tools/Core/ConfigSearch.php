<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Mcp\Tools\Core;

use Magento\Config\Model\Config\Structure\Data as StructureData;
use Magento\Framework\App\State;
use UpturnStudio\Boost\Mcp\ToolContext;
use UpturnStudio\Boost\Support\ToolException;

/**
 * UpturnStudio_Boost
 *
 * Finds Stores > Configuration fields by admin label, path or comment by walking the merged
 * system.xml structure (Magento\Config\Model\Config\Structure, read in the adminhtml config
 * scope with the area code emulated, exactly like config:show does).
 */
class ConfigSearch extends CoreTool
{
    public function name(): string
    {
        return 'config-search';
    }

    public function description(): string
    {
        return 'Search Magento admin configuration fields (Stores > Configuration, from system.xml) by label, path or comment, e.g. '
            . '"minimum order amount" or "base url", and get the config path, breadcrumb (tab > section > group), field type, '
            . 'scopes it can be set at and source model. Use it to find the path to pass to config-get, config:set or ScopeConfigInterface.';
    }

    public function properties(): array
    {
        return [
            'query' => ['type' => 'string', 'description' => 'Words to match (all must match, case-insensitive) against label, path, comment and breadcrumb.'],
            'section' => ['type' => 'string', 'description' => 'Limit to one section id, e.g. "catalog" or "payment".'],
            'limit' => ['type' => 'integer', 'description' => 'Max results (default 25).'],
        ];
    }

    public function required(): array
    {
        return ['query'];
    }

    public function handle(array $arguments, ToolContext $context): string|array
    {
        $words = array_filter(preg_split('/\s+/', strtolower($this->requireString($arguments, 'query'))) ?: []);
        $section = $this->string($arguments, 'section');
        $limit = $this->int($arguments, 'limit', 25, 1, 200);
        $om = $context->magento('global');

        // Raw merged system.xml (Structure\Data): the Structure iterators hide sections the
        // current admin user may not see, and the CLI has no admin session.
        $results = $om->get(State::class)->emulateAreaCode('adminhtml', fn () => $this->inScope($om, 'adminhtml', function () use ($om, $words, $section) {
            $data = (array) $om->create(StructureData::class)->get();
            $found = [];
            foreach ((array) ($data['sections'] ?? []) as $id => $sectionData) {
                if ($section !== null && $id !== $section) {
                    continue;
                }
                $tab = (string) ($data['tabs'][$sectionData['tab'] ?? '']['label'] ?? '');
                $crumb = [$tab, (string) ($sectionData['label'] ?? $id)];
                $this->walk((array) ($sectionData['children'] ?? []), $crumb, $words, $found, (string) ($sectionData['resource'] ?? ''));
            }
            return $found;
        }));
        if ($results === []) {
            throw new ToolException('No configuration field matches "' . implode(' ', $words) . '"' . ($section ? " in section {$section}" : '') . '.');
        }
        usort($results, static fn ($a, $b) => $b['_score'] <=> $a['_score']);
        $total = count($results);
        $results = array_map(static function ($r) {
            unset($r['_score']);
            return $r;
        }, array_slice($results, 0, $limit));
        return ['matched' => $total, 'truncated' => $total > $limit, 'fields' => $results];
    }

    private function walk(array $children, array $crumb, array $words, array &$found, string $resource): void
    {
        foreach ($children as $id => $child) {
            if (!is_array($child)) {
                continue;
            }
            if (($child['_elementType'] ?? '') === 'field') {
                $path = (string) ($child['config_path'] ?? (($child['path'] ?? '') . '/' . ($child['id'] ?? $id)));
                $label = (string) ($child['label'] ?? '');
                $comment = isset($child['comment']) && is_string($child['comment']) ? strip_tags($child['comment']) : '';
                $haystack = strtolower($label . ' ' . $path . ' ' . $comment . ' ' . implode(' ', $crumb));
                $score = 0;
                foreach ($words as $word) {
                    if (!str_contains($haystack, $word)) {
                        continue 2;
                    }
                    $score += str_contains(strtolower($label), $word) ? 3 : (str_contains($path, $word) ? 2 : 1);
                }
                $scopes = array_keys(array_filter([
                    'default' => !empty($child['showInDefault']),
                    'websites' => !empty($child['showInWebsite']),
                    'stores' => !empty($child['showInStore']),
                ]));
                $found[] = array_filter([
                    'path' => $path,
                    'label' => $label,
                    'breadcrumb' => implode(' > ', array_filter($crumb)),
                    'type' => $child['type'] ?? null,
                    'scopes' => implode(',', $scopes),
                    'source_model' => $child['source_model'] ?? null,
                    'backend_model' => $child['backend_model'] ?? null,
                    'acl' => $resource !== '' ? $resource : null,
                    '_score' => $score,
                ], static fn ($v) => $v !== null && $v !== '');
                continue;
            }
            if (isset($child['children']) && is_array($child['children'])) {
                $this->walk($child['children'], array_merge($crumb, [(string) ($child['label'] ?? $id)]), $words, $found, $resource);
            }
        }
    }
}
