<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Mcp\Tools\Frontend;

use Magento\Framework\View\Layout\File\Collector\Aggregated;
use UpturnStudio\Boost\Mcp\ToolContext;

/**
 * UpturnStudio_Boost
 *
 * Every layout XML file that contributes to a handle for a theme, in merge order, from the same
 * collector Layout\Merge uses (Layout\File\Collector\Aggregated: module base files, then each
 * theme in the inheritance chain, with layout/override files replacing earlier ones), following
 * <update handle="..."/> includes. Each file gets a one-line summary of what it does.
 */
class LayoutHandleFiles extends FrontendTool
{
    public function name(): string
    {
        return 'layout-handle-files';
    }

    public function description(): string
    {
        return 'List every layout XML file that contributes to a layout handle (e.g. "catalog_product_view", "default", "hyva_default") for a theme, in merge order (modules sorted by sequence, then each theme in the parent chain, overrides applied), following <update handle> includes, with a summary of each file\'s operations (blocks declared, references, removes, moves, cacheable="false"). Use it to find where a block is declared, moved or removed, and which file name/location to use for your change.';
    }

    public function properties(): array
    {
        return [
            'handle' => ['type' => 'string', 'description' => 'Layout handle = file name without .xml, e.g. catalog_product_view.'],
            'recursive' => ['type' => 'boolean', 'description' => 'Follow <update handle="..."/> includes (default true).'],
            'block' => ['type' => 'string', 'description' => 'Only list files that mention this block/container name.'],
        ] + self::themeProperties();
    }

    public function required(): array
    {
        return ['handle'];
    }

    public function handle(array $arguments, ToolContext $context): string|array
    {
        $handle = $this->requireString($arguments, 'handle');
        if (!preg_match('/^[A-Za-z0-9_\-]+$/', $handle)) {
            throw new \UpturnStudio\Boost\Support\ToolException('Invalid handle name.');
        }
        $block = $this->string($arguments, 'block');
        $recursive = $this->bool($arguments, 'recursive', true);
        [$om, $theme] = $this->frontend($arguments, $context);

        $collector = $om->get(Aggregated::class);
        $pageLayouts = null;
        try {
            $pageLayouts = $om->get('pageLayoutFileCollectorAggregated');
        } catch (\Throwable) {
            // not available
        }

        $queue = [$handle];
        $seen = [];
        $files = [];
        $order = 0;
        while ($queue !== []) {
            $current = array_shift($queue);
            if (isset($seen[$current])) {
                continue;
            }
            $seen[$current] = true;
            $found = $collector->getFiles($theme, $current . '.xml');
            if ($pageLayouts !== null) {
                $found = array_merge($found, $pageLayouts->getFiles($theme, $current . '.xml'));
            }
            foreach ($found as $file) {
                $ops = $this->summarise((string) $file->getFilename());
                foreach ($ops['updates'] ?? [] as $include) {
                    if ($recursive && !isset($seen[$include])) {
                        $queue[] = $include;
                    }
                }
                $order++;
                if ($block !== null && !in_array($block, $ops['names'], true)) {
                    continue;
                }
                unset($ops['names']);
                $fileTheme = $file->getTheme();
                $files[] = array_filter([
                    'order' => $order,
                    'handle' => $current,
                    'path' => $this->relative($context, (string) $file->getFilename()),
                    'module' => $file->getModule() ?: null,
                    'theme' => $fileTheme ? $fileTheme->getCode() : null,
                    'ops' => array_filter($ops),
                ], static fn ($v) => $v !== null && $v !== []);
            }
        }

        $result = [
            'handle' => $handle,
            'theme' => $theme->getCode(),
            'theme_chain' => $this->chain($theme),
            'included_handles' => array_values(array_diff(array_keys($seen), [$handle])),
            'files' => $files,
        ];
        if ($files === []) {
            $result['hint'] = $block !== null
                ? "No file for this handle mentions {$block}."
                : 'No layout file declares this handle for the theme. Creating ' . $handle . '.xml in your module/theme is how you add it.';
        }
        if (!str_starts_with($handle, 'hyva_') && $context->project->usesHyva()) {
            $result['note'] = "On Hyvä store views hyva_{$handle} is also loaded after this handle.";
        }
        return $result;
    }

    /** @return array<string, mixed> */
    private function summarise(string $path): array
    {
        $xml = @simplexml_load_file($path);
        if ($xml === false) {
            return ['names' => [], 'error' => 'invalid XML'];
        }
        $names = [];
        $collect = static function (string $xpath, string $attr = 'name') use ($xml, &$names): array {
            $out = [];
            foreach ($xml->xpath($xpath) ?: [] as $node) {
                $value = (string) $node[$attr];
                if ($value !== '') {
                    $out[] = $value;
                    $names[] = $value;
                }
            }
            return array_values(array_unique($out));
        };
        $ops = [
            'blocks' => $collect('//block'),
            'containers' => $collect('//container'),
            'references' => $collect('//referenceBlock[not(@remove="true")] | //referenceContainer[not(@remove="true")]'),
            'removes' => array_merge($collect('//*[@remove="true"]'), $collect('//body/remove')),
            'moves' => [],
            'updates' => [],
            'uncacheable' => $collect('//block[@cacheable="false"]'),
            'templates' => [],
        ];
        foreach ($xml->xpath('//move') ?: [] as $move) {
            $ops['moves'][] = (string) $move['element'] . ' -> ' . (string) $move['destination'];
            $names[] = (string) $move['element'];
        }
        foreach ($xml->xpath('//update') ?: [] as $update) {
            $ops['updates'][] = (string) $update['handle'];
        }
        foreach ($xml->xpath('//*[@template]') ?: [] as $node) {
            $ops['templates'][] = (string) $node['template'];
        }
        if ($ops['blocks'] !== [] && count($ops['blocks']) > 25) {
            $ops['blocks'] = array_merge(array_slice($ops['blocks'], 0, 25), ['... ' . (count($ops['blocks']) - 25) . ' more']);
        }
        if (count($ops['templates']) > 15) {
            $ops['templates'] = array_merge(array_slice($ops['templates'], 0, 15), ['... ' . (count($ops['templates']) - 15) . ' more']);
        }
        $ops['names'] = array_values(array_unique($names));
        return $ops;
    }
}
