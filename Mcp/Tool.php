<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Mcp;

/**
 * UpturnStudio_Boost
 *
 * Base class for every Boost MCP tool. Tools are constructed with `new` (no constructor
 * arguments) so they can be listed without bootstrapping Magento; anything they need comes
 * from the ToolContext passed to handle(), which bootstraps Magento lazily on first use.
 *
 * Add your own tool from any module: extend this class and list the class name in boost.json
 * under "mcp": {"include": ["Vendor\\Module\\Boost\\MyTool"]}.
 */
abstract class Tool
{
    /** kebab-case tool name, e.g. "database-query" */
    abstract public function name(): string;

    abstract public function description(): string;

    /**
     * JSON Schema for the arguments. Return only the "properties" map and list required keys
     * in required().
     *
     * @return array<string, array>
     */
    public function properties(): array
    {
        return [];
    }

    /** @return string[] */
    public function required(): array
    {
        return [];
    }

    public function readOnly(): bool
    {
        return true;
    }

    public function destructive(): bool
    {
        return false;
    }

    /** Whether the tool is offered at all in this project (e.g. Hyvä tools only on Hyvä). */
    public function shouldRegister(ToolContext $context): bool
    {
        return true;
    }

    /**
     * Run the tool. Return a string (sent as text) or an array (sent as JSON text).
     * Throw \UpturnStudio\Boost\Support\ToolException to return an error to the agent.
     */
    abstract public function handle(array $arguments, ToolContext $context): string|array;

    public function title(): string
    {
        return ucwords(str_replace('-', ' ', $this->name()));
    }

    /** The tools/list entry. */
    public function definition(): array
    {
        $schema = ['type' => 'object', 'properties' => (object) $this->properties()];
        if ($this->required() !== []) {
            $schema['required'] = $this->required();
        }
        $annotations = ['title' => $this->title(), 'readOnlyHint' => $this->readOnly()];
        if (!$this->readOnly()) {
            $annotations['destructiveHint'] = $this->destructive();
        }
        return [
            'name' => $this->name(),
            'title' => $this->title(),
            'description' => $this->description(),
            'inputSchema' => $schema,
            'annotations' => $annotations,
        ];
    }

    // Argument helpers ----------------------------------------------------------------------

    protected function string(array $arguments, string $key, ?string $default = null): ?string
    {
        $value = $arguments[$key] ?? $default;
        if ($value === null) {
            return null;
        }
        if (is_array($value)) {
            return $default;
        }
        $value = trim((string) $value);
        return $value === '' ? $default : $value;
    }

    protected function int(array $arguments, string $key, int $default, int $min = 1, int $max = PHP_INT_MAX): int
    {
        $value = $arguments[$key] ?? $default;
        $value = is_numeric($value) ? (int) $value : $default;
        return max($min, min($max, $value));
    }

    protected function bool(array $arguments, string $key, bool $default = false): bool
    {
        if (!array_key_exists($key, $arguments)) {
            return $default;
        }
        return filter_var($arguments[$key], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $default;
    }

    /** @return string[] */
    protected function stringList(array $arguments, string $key): array
    {
        $value = $arguments[$key] ?? [];
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : [$value];
        }
        return array_values(array_filter(array_map(static fn ($v) => trim((string) $v), (array) $value), static fn ($v) => $v !== ''));
    }

    protected function requireString(array $arguments, string $key): string
    {
        $value = $this->string($arguments, $key);
        if ($value === null) {
            throw new \UpturnStudio\Boost\Support\ToolException("The \"{$key}\" argument is required.");
        }
        return $value;
    }

    protected static function areaProperty(string $default = 'global'): array
    {
        return [
            'type' => 'string',
            'enum' => ['global', 'frontend', 'adminhtml', 'webapi_rest', 'webapi_soap', 'graphql', 'crontab'],
            'description' => "Magento area whose configuration to read. Defaults to \"{$default}\".",
        ];
    }
}
