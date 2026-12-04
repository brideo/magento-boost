<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Mcp\Tools\Core;

use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use UpturnStudio\Boost\Mcp\ToolContext;

/**
 * UpturnStudio_Boost
 *
 * Cache types (enabled / disabled / invalidated) from TypeListInterface, the backend behind
 * each cache frontend (env.php, no credentials) and the full page cache application. Read-only:
 * it tells the agent which types to clean, it never cleans them.
 */
class CacheStatus extends CoreTool
{
    public function name(): string
    {
        return 'cache-status';
    }

    public function description(): string
    {
        return 'Show Magento cache types (enabled, disabled, invalidated "needs refresh"), the cache backends (file/Redis/Valkey per '
            . 'frontend, from env.php without credentials) and the full page cache application (built-in or Varnish). Use it when a '
            . 'change "does not show up", to see which cache types to clean. Read-only.';
    }

    public function handle(array $arguments, ToolContext $context): string|array
    {
        $om = $context->magento('global');
        $enabled = [];
        $disabled = [];
        $labels = [];
        $invalidated = [];
        $error = null;
        try {
            $typeList = $om->get(TypeListInterface::class);
            $invalidated = array_keys((array) $typeList->getInvalidated());
            foreach ((array) $typeList->getTypes() as $id => $type) {
                $labels[$id] = (string) $type->getData('cache_type');
                if ((int) $type->getData('status') === 1) {
                    $enabled[] = $id;
                } else {
                    $disabled[] = $id;
                }
            }
        } catch (\Throwable $e) {
            // Cache backend down (e.g. Redis): fall back to the flags in env.php.
            $error = 'Cache backend unreachable, showing app/etc/env.php cache_types only: ' . $e->getMessage();
            foreach ((array) $context->project->envValue('cache_types', []) as $id => $flag) {
                if ((int) $flag === 1) {
                    $enabled[] = (string) $id;
                } else {
                    $disabled[] = (string) $id;
                }
            }
        }

        $frontends = [];
        foreach ((array) $context->project->envValue('cache/frontend', []) as $name => $frontend) {
            $backend = (string) ($frontend['backend'] ?? 'file');
            $short = match (true) {
                str_contains($backend, 'Redis') || $backend === 'redis' => 'redis',
                str_contains($backend, 'Remote_Synchronized') => 'remote synchronized (l2 cache)',
                default => $backend === '' ? 'file' : $backend,
            };
            $options = (array) ($frontend['backend_options'] ?? []);
            $frontends[$name] = array_filter([
                'backend' => $short,
                'server' => isset($options['server']) ? $options['server'] . (isset($options['port']) ? ':' . $options['port'] : '') : null,
                'database' => $options['database'] ?? null,
                'id_prefix' => $frontend['id_prefix'] ?? null,
            ], static fn ($v) => $v !== null && $v !== '');
        }
        if (!isset($frontends['default'])) {
            $frontends['default'] = ['backend' => 'file (var/cache)'];
        }
        if (!isset($frontends['page_cache'])) {
            $frontends['page_cache'] = ['backend' => 'file (var/page_cache)'];
        }

        $fpc = null;
        try {
            $app = (string) $om->get(ScopeConfigInterface::class)->getValue('system/full_page_cache/caching_application');
            $fpc = $app === '2' ? 'varnish' : 'built-in';
        } catch (\Throwable) {
        }
        $env = $context->project->environment();
        $result = [
            'error' => $error,
            'enabled' => $enabled,
            'disabled' => array_map(static fn ($id) => $id . ' (' . ($labels[$id] ?? '') . ')', $disabled),
            'invalidated' => $invalidated,
            'frontends' => $frontends,
            'full_page_cache' => $fpc,
            'varnish_purge_hosts' => $fpc === 'varnish' ? ($context->project->envValue('http_cache_hosts') ?? 'not set: full_page cache cleans cannot purge Varnish') : null,
        ];
        if ($invalidated !== []) {
            $result['fix'] = $env->magentoCommand('cache:clean ' . implode(' ', $invalidated));
        }
        if ($disabled !== []) {
            $result['note'] = 'Disabled cache types hide cache bugs in development but make it slow; production must have all enabled.';
        }
        $result['hint'] = 'Clean specific types (' . $env->magentoCommand('cache:clean config layout') . '), not cache:flush: flush wipes the whole storage, which may be shared.';
        return array_filter($result, static fn ($v) => $v !== null && $v !== []);
    }
}
