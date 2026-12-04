<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Mcp\Tools\Core;

use Magento\Framework\Event\Config\Data as EventConfigData;
use UpturnStudio\Boost\Mcp\ToolContext;
use UpturnStudio\Boost\Support\ToolException;

/**
 * UpturnStudio_Boost
 *
 * Observers for an event (exact name or glob) per area, from the merged events.xml config
 * (Magento\Framework\Event\Config\Data read inside each area's config scope), with the
 * events.xml file that declared each observer and - optionally - where the event is
 * dispatched in PHP code.
 */
class EventObservers extends CoreTool
{
    public function name(): string
    {
        return 'event-observers';
    }

    public function description(): string
    {
        return 'Find Magento events and their observers per area: observer name, class, disabled/shared flags and the events.xml that '
            . 'declared it. "event" is an exact name or a glob ("sales_order_*", "*checkout*"). Set find_dispatchers to locate the '
            . '->dispatch(\'event\') call in code. Use it before adding an observer, to check whether an event exists, or to find what '
            . 'runs when something is saved. Model events are dynamic: {_eventPrefix}_save_after, e.g. catalog_product_save_after.';
    }

    public function properties(): array
    {
        return [
            'event' => ['type' => 'string', 'description' => 'Event name or glob, e.g. "checkout_cart_add_product_complete" or "customer_*".'],
            'area' => ['type' => 'string', 'enum' => array_merge(self::AREAS, ['all']), 'description' => 'Area, or "all" (default).'],
            'find_dispatchers' => ['type' => 'boolean', 'description' => 'Grep PHP code for where an exact event name is dispatched (default false, slower).'],
            'limit' => ['type' => 'integer', 'description' => 'Max events returned (default 50).'],
        ];
    }

    public function required(): array
    {
        return ['event'];
    }

    public function handle(array $arguments, ToolContext $context): string|array
    {
        $pattern = strtolower($this->requireString($arguments, 'event'));
        $area = $this->area($arguments, 'all', true);
        $limit = $this->int($arguments, 'limit', 50, 1, 500);
        $om = $context->magento('global');
        $areas = $area === 'all' ? self::AREAS : [$area];
        $exact = !str_contains($pattern, '*') && !str_contains($pattern, '?');

        $declarations = $this->declarations($om, $areas, $context);
        $events = [];
        $globalSeen = [];
        foreach ($areas as $areaCode) {
            // Fresh instance per area: Config\Data\Scoped merges every loaded scope into one array.
            $data = $om->create(EventConfigData::class);
            $all = (array) $this->inScope($om, $areaCode, static fn () => $data->get());
            foreach ($all as $event => $observers) {
                $event = (string) $event;
                if ($exact ? $event !== $pattern : !fnmatch($pattern, $event)) {
                    continue;
                }
                foreach ((array) $observers as $name => $observer) {
                    if ($areaCode !== 'global' && $area === 'all' && isset($globalSeen[$event][$name])
                        && $globalSeen[$event][$name] === $observer) {
                        continue; // inherited unchanged from global
                    }
                    if ($areaCode === 'global') {
                        $globalSeen[$event][$name] = $observer;
                    }
                    $events[$event][$areaCode][] = array_filter([
                        'name' => (string) $name,
                        'class' => $observer['instance'] ?? null,
                        'method' => isset($observer['method']) && $observer['method'] !== 'execute' ? $observer['method'] : null,
                        'disabled' => !empty($observer['disabled']) ?: null,
                        'shared' => array_key_exists('shared', $observer) && !$observer['shared'] ? false : null,
                        'declared_in' => $this->declaredIn($declarations, $event, (string) $name, $areaCode),
                    ], static fn ($v) => $v !== null);
                }
            }
        }
        ksort($events);
        $total = count($events);
        if ($total === 0) {
            $hint = $exact ? ' No observer listens to it in ' . implode(', ', $areas) . ' - it may still be dispatched (set find_dispatchers), or use a glob.' : '';
            $result = ['event' => $pattern, 'events' => [], 'message' => 'No matching events with observers.' . $hint];
        } else {
            $result = [
                'event' => $pattern,
                'matched_events' => $total,
                'truncated' => $total > $limit,
                'events' => array_slice($events, 0, $limit, true),
            ];
            if ($area === 'all') {
                $result['note'] = 'Non-global areas list only observers they add or change; at runtime an area runs global + its own observers.';
            }
        }
        if ($this->bool($arguments, 'find_dispatchers')) {
            if (!$exact) {
                throw new ToolException('find_dispatchers needs an exact event name.');
            }
            $result['dispatched_in'] = $this->dispatchers($pattern, $context);
        }
        return $result;
    }

    /** @return array<string, array<string, array<string, string[]>>> event => observer => scope => files */
    private function declarations($om, array $areas, ToolContext $context): array
    {
        $map = [];
        foreach (array_unique(array_merge(['global'], $areas)) as $scope) {
            foreach ($this->configFiles($om, 'events.xml', $scope) as $path => $content) {
                if (($xpath = $this->xpath($content)) === null) {
                    continue;
                }
                foreach ($xpath->query('//event/observer[@name]') as $node) {
                    $event = strtolower($node->parentNode->getAttribute('name'));
                    $map[$event][$node->getAttribute('name')][$scope][] = (string) $this->relative($context, $path);
                }
            }
        }
        return $map;
    }

    private function declaredIn(array $map, string $event, string $observer, string $area): string|array|null
    {
        $byScope = $map[$event][$observer] ?? [];
        $files = array_merge($byScope['global'] ?? [], $area !== 'global' ? ($byScope[$area] ?? []) : []);
        $files = array_values(array_unique($files));
        return $files === [] ? null : (count($files) === 1 ? $files[0] : $files);
    }

    private function dispatchers(string $event, ToolContext $context): array
    {
        $dirs = array_filter([
            $context->project->path('app/code'),
            $context->project->vendorDir() . '/magento',
            $context->project->vendorDir() . '/mage-os',
        ], 'is_dir');
        $dirs = array_map(static fn ($d) => realpath($d) ?: $d, $dirs);
        $needle = "'" . $event . "'";
        $hits = [];
        $command = 'grep -rnF --include=*.php ' . escapeshellarg($needle) . ' ' . implode(' ', array_map('escapeshellarg', $dirs)) . ' 2>/dev/null | grep -v -e "/Test/" -e "/dev/tests/" | head -n 20';
        $output = (string) shell_exec($command);
        foreach (array_filter(explode("\n", $output)) as $line) {
            if (preg_match('/^(.+?):(\d+):(.*)$/', $line, $m)) {
                $hits[] = $this->relative($context, $m[1]) . ':' . $m[2] . '  ' . trim(substr($m[3], 0, 160));
            }
        }
        return $hits !== [] ? $hits : ['No literal dispatch found. Dynamic names: AbstractModel uses {$_eventPrefix}_save_before/after, '
            . 'load_after, delete_after; controllers fire controller_action_predispatch_{full_action_name}; layout fires '
            . 'layout_load_before / layout_generate_blocks_after.'];
    }
}
