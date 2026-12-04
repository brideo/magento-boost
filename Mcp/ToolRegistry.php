<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Mcp;

/**
 * UpturnStudio_Boost
 *
 * Finds every Tool subclass under Mcp/Tools (recursively), plus the classes listed in
 * boost.json "mcp.include", minus the tool names in "mcp.exclude" and tools whose
 * shouldRegister() says no. Like Laravel Boost, the list is the allow-list: execute-tool
 * refuses anything not in it.
 */
class ToolRegistry
{
    /** @var array<string, Tool>|null keyed by tool name */
    private ?array $tools = null;

    public function __construct(private readonly ToolContext $context)
    {
    }

    /** @return array<string, Tool> */
    public function all(): array
    {
        if ($this->tools !== null) {
            return $this->tools;
        }
        $classes = $this->builtInClasses();
        foreach ((array) $this->context->config->get('mcp.include', []) as $class) {
            if (is_string($class) && class_exists($class)) {
                $classes[] = ltrim($class, '\\');
            }
        }
        $exclude = array_map('strval', (array) $this->context->config->get('mcp.exclude', []));
        $envExclude = getenv('BOOST_EXCLUDE_TOOLS');
        if (is_string($envExclude) && $envExclude !== '') {
            $exclude = array_merge($exclude, array_map('trim', explode(',', $envExclude)));
        }

        $tools = [];
        foreach (array_unique($classes) as $class) {
            if (!is_subclass_of($class, Tool::class) || (new \ReflectionClass($class))->isAbstract()) {
                continue;
            }
            /** @var Tool $tool */
            $tool = new $class();
            if (in_array($tool->name(), $exclude, true) || in_array($class, $exclude, true)) {
                continue;
            }
            try {
                if (!$tool->shouldRegister($this->context)) {
                    continue;
                }
            } catch (\Throwable) {
                continue;
            }
            $tools[$tool->name()] = $tool;
        }
        ksort($tools);
        return $this->tools = $tools;
    }

    public function get(string $name): ?Tool
    {
        return $this->all()[$name] ?? null;
    }

    /** @return string[] */
    private function builtInClasses(): array
    {
        $base = __DIR__ . '/Tools';
        $classes = [];
        if (!is_dir($base)) {
            return $classes;
        }
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $relative = substr($file->getPathname(), strlen($base) + 1, -4);
            $classes[] = __NAMESPACE__ . '\\Tools\\' . str_replace('/', '\\', $relative);
        }
        sort($classes);
        return $classes;
    }
}
